<?php

namespace Tests\Feature;

use App\Models\PpbAccount;
use App\Models\PpbPermission;
use App\Models\PpbRole;
use Database\Seeders\PpbSecuritySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminLandingTest extends TestCase
{
    private const HOST = 'https://admin.example.test';
    private PpbAccount $account;
    private PpbRole $manager;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => self::HOST, 'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null,
            'ppb_line.enabled' => false]);
        DB::purge('sqlite');
        (require database_path('migrations/2026_11_03_000001_create_ppb_security_tables.php'))->up();
        Schema::table('ppb_accounts', fn ($table) => $table->string('username', 64)->unique());
        (new PpbSecuritySeeder)->run();
        $this->account = PpbAccount::create(['name'=>'Fixture', 'username'=>'fixture', 'password'=>'test-password',
            'email'=>'fixture@example.test', 'is_active'=>true]);
        $this->manager = PpbRole::where('code', 'manager')->firstOrFail();
        $this->account->roles()->attach($this->manager);
    }

    public static function destinations(): array
    {
        return [
            [['schedules.view', 'evaluations.view'], '/admin/games'],
            [['evaluations.view'], '/admin/rating/index'],
            [['schedules.manage'], '/admin/manuscripts'],
            [['roles.manage', 'accounts.view', 'evaluations.manage'], '/admin'],
        ];
    }

    #[DataProvider('destinations')]
    public function test_login_and_dashboard_pick_an_accessible_page(array $permissions, string $path): void
    {
        $this->manager->permissions()->attach(PpbPermission::whereIn('code', $permissions)->pluck('id'));
        $this->withSession(['url.intended'=>self::HOST.'/admin/accounts'])
            ->post(self::HOST.'/admin/login', ['username'=>'fixture', 'password'=>'test-password'])
            ->assertRedirect(self::HOST.$path);
        $this->get(self::HOST.'/admin/login')->assertRedirect(self::HOST.$path);
        $home = $this->get(self::HOST.'/admin');
        if ($path === '/admin') {
            $home->assertOk()->assertSee('尚無可使用的後台頁面');
            $this->get(self::HOST.'/admin/accounts')->assertForbidden();
        } else {
            $home->assertRedirect(self::HOST.$path);
        }
    }

    public function test_without_backend_access_a_configured_workbench_is_preferred(): void
    {
        config(['ppb_line'=>['enabled'=>true, 'mode'=>'test', 'provider_id'=>'100', 'channel_id'=>'101',
            'channel_secret'=>'fixture', 'production_provider_id'=>'200', 'production_channel_id'=>'201',
            'liff_id'=>'101-fixture', 'test_analyst_ids'=>[7]]]);
        $this->actingAs($this->account, 'ppb')->get(self::HOST.'/admin')->assertRedirect(self::HOST.'/liff/analyst');
    }

    public function test_role_editor_preserves_hidden_permissions_without_offering_them(): void
    {
        $this->account->roles()->attach(PpbRole::where('code', 'owner')->firstOrFail());
        $url = self::HOST.'/admin/roles/'.$this->manager->id;
        $page = $this->actingAs($this->account, 'ppb')->get($url.'/edit')->assertOk();
        $page->assertDontSee('PERMISSION SETTINGS');
        foreach (['accounts'=>'帳號與角色', 'schedules'=>'排班管理', 'evaluations'=>'分析師評鑑'] as $code=>$title) {
            $page->assertSee('<h2 class="group-title">'.$title.'</h2>', false)
                ->assertDontSee('<h2 class="group-title">'.$code.'</h2>', false);
        }
        $used = ['accounts.view','accounts.manage','roles.manage','schedules.view','schedules.manage','evaluations.view','evaluations.manage'];
        $all = PpbPermission::all();
        self::assertCount(9, $all->whereNotIn('code', $used));
        foreach ($all as $permission) {
            $input = 'name="permissions[]" type="checkbox" value="'.$permission->id.'"';
            in_array($permission->code, $used, true) ? $page->assertSee($input, false) : $page->assertDontSee($input, false);
        }
        $this->put($url, ['permissions'=>[$all->firstWhere('code','picks.view')->id]])->assertSessionHasErrors('permissions.0');
        $token = $page->viewData('revisionToken');
        $page->assertSee('name="revision_token" value="'.$token.'"', false);
        DB::table('ppb_roles')->where('id', $this->manager->id)->update(['updated_at'=>now()->addSecond()]);
        $this->put($url, ['revision_token'=>$token,'permissions'=>[$all->firstWhere('code','evaluations.view')->id]])->assertRedirect(self::HOST.'/admin/roles');
        $this->put($url,['revision_token'=>$token])->assertConflict();
        $this->put($url,[])->assertConflict();
        self::assertEqualsCanonicalizing(['dashboard.view','evaluations.view'], $this->manager->permissions()->pluck('code')->all());
        $this->get(self::HOST.'/admin/roles')->assertOk()->assertViewHas('roles',
            fn ($roles) => $roles->firstWhere('code', 'manager')->permissions_count === 1);
    }

    public function test_account_revision_protects_role_only_changes(): void
    {
        $this->account->roles()->attach(PpbRole::where('code','owner')->firstOrFail());
        $other = PpbAccount::create(['name'=>'測試', 'username'=>'other', 'email'=>'other@example.test',
            'password'=>'test-password','is_active'=>true]);
        $other->roles()->attach($this->manager);
        $url = self::HOST.'/admin/accounts/'.$other->id;
        $page = $this->actingAs($this->account,'ppb')->get($url.'/edit')->assertOk();
        $token = $page->viewData('revisionToken');
        $page->assertSee('name="revision_token" value="'.$token.'"', false);
        $data = ['name'=>'測試','username'=>'other','is_active'=>1,'roles'=>[PpbRole::where('code','analyst')->value('id')]];
        $this->put($url,$data)->assertConflict();
        DB::table('ppb_accounts')->where('id', $other->id)->update(['name'=>'更正姓名', 'updated_at'=>now()->addSecond()]);
        $this->put($url,$data+['revision_token'=>$token])->assertRedirect(self::HOST.'/admin/accounts');
        $this->putJson($url,['name'=>'過期修改','roles'=>[$this->manager->id],'revision_token'=>$token]+$data)
            ->assertConflict()->assertJsonPath('message','資料已變更或表單已過期，請重新整理後再修改。');
        self::assertSame('更正姓名',$other->fresh()->name);
        self::assertSame(['analyst'],$other->roles()->pluck('code')->all());
    }
}
