<?php
namespace Tests\Feature;

use App\Console\Commands\PpbLineBindTest;
use App\Models\PpbAnalyst;
use App\Services\Ppb\Line\{LineBindingAdmin,LineBindings,LinePolicy,LineWebhook};
use Illuminate\Support\Facades\{DB,Schema,Http,Log};
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class LineAdminReviewFixTest extends TestCase
{
    use LineAdminFixture;
    private const HOST='https://v2.csdatw.xyz';
    private function masterTables():void
    {
        DB::statement('CREATE TABLE ppb_accounts (id INTEGER PRIMARY KEY,name TEXT,username TEXT,email TEXT,is_active INT)');
        DB::statement('CREATE TABLE ppb_roles (id INTEGER PRIMARY KEY,code TEXT)');
        DB::statement('CREATE TABLE ppb_account_roles (account_id INT,role_id INT)');
    }
    private function production():void
    {
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.messaging_channel_id'=>'202','ppb_line.production_analyst_ids'=>[7,8],'ppb_line.admin_production_bind_enabled'=>true]);
        DB::table('ppb_analysts')->update(['line_id'=>null]);
        (require database_path('migrations/2026_12_16_000029_add_unique_line_id_to_ppb_analysts.php'))->up();
    }
    private function logCapture():\Monolog\Handler\TestHandler
    {
        $handler=new \Monolog\Handler\TestHandler;Log::swap(new \Illuminate\Log\Logger(new \Monolog\Logger('synthetic',[$handler])));return $handler;
    }
    public static function manualFailures():array
    {
        return array_map(fn($case)=>[$case],['test','flag','index','history','format','duplicate','inactive','allowlist','nonowner']);
    }
    #[DataProvider('manualFailures')]
    public function test_r1_failed_manual_binding_redirects_preserves_other_input_and_never_echoes_identity(string $case):void
    {
        $this->database();$this->masterTables();$this->staff();$this->production();$handler=$this->logCapture();$user='U'.str_repeat('d',32);
        $code=match($case){'test','flag'=>'LINE_PROD_BIND_DISABLED','index'=>'LINE_UNIQUE_INDEX_REQUIRED','history'=>'LINE_BINDING_HISTORY_REQUIRED','format'=>'LINE_PROD_BINDING_DENIED','duplicate'=>'LINE_PENDING_BIND_CONFLICT','inactive','allowlist'=>'LINE_PENDING_TARGET_DENIED','nonowner'=>'LINE_OWNER_REQUIRED'};
        match($case){
            'test'=>config(['ppb_line.mode'=>'test','ppb_line.provider_id'=>'100','ppb_line.channel_id'=>'101','ppb_line.messaging_channel_id'=>'102']),
            'flag'=>config(['ppb_line.admin_production_bind_enabled'=>false]),
            'index'=>DB::statement('DROP INDEX ppb_analysts_line_id_uq'),
            'history'=>Schema::drop('ppb_line_binding_history'),
            'format'=>$user='invalid-'.$user,
            'duplicate'=>DB::table('ppb_analysts')->where('id',8)->update(['line_id'=>$user]),
            'inactive'=>DB::table('ppb_analysts')->where('id',7)->update(['status'=>'inactive']),
            'allowlist'=>config(['ppb_line.production_analyst_ids'=>[8]]),
            'nonowner'=>$this->staff(true,true,true,false),
        };
        $before=DB::table('ppb_analysts')->orderBy('id')->get()->toJson();$writes=[];
        DB::listen(function($q)use(&$writes){if(preg_match('/^\s*(insert|update|delete)/i',$q->sql))$writes[]=$q->sql;});
        $url=self::HOST.'/admin/analysts/7/edit';
        $response=$this->from($url)->put(self::HOST.'/admin/analysts/7',['name'=>'Unsaved edited name','display_name'=>'Unsaved display','status'=>'active','user_type'=>0,'rating_level'=>2,'line_id'=>$user]);
        $response->assertStatus(302)->assertRedirect($url)->assertSessionHasErrors(['line_id'=>LineBindingAdmin::MANUAL_ERRORS[$code]]);
        self::assertSame($before,DB::table('ppb_analysts')->orderBy('id')->get()->toJson());self::assertSame([],$writes,'Preflight must reject before any transactional write');
        self::assertSame('Unsaved edited name',session('_old_input.name'));self::assertSame(2,session('_old_input.rating_level'));self::assertNull(session('_old_input.line_id'));
        self::assertStringNotContainsString($user,$response->getContent());self::assertStringNotContainsString($user,serialize(session()->all()));self::assertStringNotContainsString($user,json_encode($handler->getRecords()));
        $page=$this->withCookie(config('session.cookie'),session()->getId())->get($url)->assertOk()->assertSee('Unsaved edited name')->assertSee('Unsaved display')->assertDontSee($user)->assertSee(LineBindingAdmin::MANUAL_ERRORS[$code]);
        if($case==='nonowner')$page->assertDontSee('name="line_id"',false)->assertSee('僅 owner 可修改');
        if(in_array($case,['test','flag','index','history'],true)){self::assertMatchesRegularExpression('/<input[^>]+name="line_id"[^>]+disabled/',$page->getContent());}
        Http::assertNothingSent();
    }
    public function test_r1_store_preflight_and_transactional_conflict_return_to_form_without_partial_saves():void
    {
        $this->database();$this->masterTables();$this->staff();$this->production();$user='U'.str_repeat('d',32);$handler=$this->logCapture();
        DB::table('ppb_analysts')->where('id',8)->update(['line_id'=>$user]);$before=DB::table('ppb_analysts')->get()->toJson();
        $create=self::HOST.'/admin/analysts/create';
        $this->from($create)->post(self::HOST.'/admin/analysts',['name'=>'Unsaved new','status'=>'active','user_type'=>0,'line_id'=>$user])->assertRedirect($create)->assertSessionHasErrors(['line_id'=>LineBindingAdmin::MANUAL_ERRORS['LINE_PENDING_BIND_CONFLICT']]);
        self::assertSame($before,DB::table('ppb_analysts')->get()->toJson());self::assertSame('Unsaved new',session('_old_input.name'));self::assertNull(session('_old_input.line_id'));
        DB::table('ppb_analysts')->where('id',8)->update(['line_id'=>null]);DB::table('ppb_analysts')->where('id',7)->update(['line_id'=>'U'.str_repeat('a',32)]);
        $before=DB::table('ppb_analysts')->get()->toJson();$conflicted=false;
        // Preflight passed; a write-time fixed conflict must still roll back release + pending + profile edits.
        DB::connection()->beforeExecuting(function($sql,$bindings)use($user,&$conflicted){if(str_starts_with($sql,'update "ppb_analysts"')&&in_array($user,$bindings,true)){$conflicted=true;abort(409,'LINE_PENDING_BIND_CONFLICT');}});
        $edit=self::HOST.'/admin/analysts/7/edit';$res=$this->from($edit)->put(self::HOST.'/admin/analysts/7',['name'=>'Unsaved race','status'=>'active','user_type'=>0,'line_id'=>$user]);
        $res->assertRedirect($edit)->assertSessionHasErrors(['line_id'=>LineBindingAdmin::MANUAL_ERRORS['LINE_PENDING_BIND_CONFLICT']]);self::assertTrue($conflicted);
        self::assertSame($before,DB::table('ppb_analysts')->get()->toJson());self::assertSame(0,DB::table('ppb_line_pending_contacts')->count());self::assertSame(0,DB::table('ppb_line_binding_history')->count());
        self::assertSame('Unsaved race',session('_old_input.name'));self::assertStringNotContainsString($user,serialize(session()->all()));self::assertStringNotContainsString($user,$res->getContent());self::assertStringNotContainsString($user,json_encode($handler->getRecords()));Http::assertNothingSent();
    }
    private function command(string $user):CommandTester
    {
        $command=new PpbLineBindTest;$command->setLaravel($this->app);$tester=new CommandTester($command);$tester->setInputs([$user,'yes']);$tester->execute(['analyst'=>'7'],['interactive'=>true,'decorated'=>false]);return $tester;
    }
    public function test_r2_cli_bind_records_history_and_audit_atomically_without_plain_identity():void
    {
        $this->database();config(['ppb_line.enabled'=>true]);$user='U'.str_repeat('d',32);$formal=DB::table('ppb_analysts')->get()->toJson();$tester=$this->command($user);
        self::assertSame(0,$tester->getStatusCode());self::assertStringContainsString('LINE_TEST_BINDING_CREATED',$tester->getDisplay());
        $row=DB::table('ppb_line_binding_history')->sole();self::assertSame(0,$row->actor_id);self::assertSame('cli_bind',$row->action);self::assertSame('test',$row->mode);self::assertSame(7,$row->analyst_id);self::assertSame(app(LineWebhook::class)->realm(),$row->realm_hash);self::assertNull($row->old_user_hash);self::assertSame(app(LinePolicy::class)->userHash($user),$row->new_user_hash);
        self::assertSame('line-admin:cli_bind#7',DB::table('ppb_auth_audits')->sole()->event);self::assertNull(DB::table('ppb_auth_audits')->sole()->account_id);
        self::assertSame($formal,DB::table('ppb_analysts')->get()->toJson());self::assertSame(7,app(LineBindings::class)->resolve($user)->id);
        foreach(['ppb_line_bindings','ppb_line_binding_history','ppb_auth_audits'] as $table)self::assertStringNotContainsString($user,DB::table($table)->get()->toJson());self::assertStringNotContainsString($user,$tester->getDisplay());Http::assertNothingSent();
    }
    public function test_r2_cli_audit_failure_rolls_back_binding_and_history():void
    {
        $this->database();config(['ppb_line.enabled'=>true]);$before=DB::table('ppb_line_bindings')->get()->toJson();
        DB::connection()->beforeExecuting(function($sql){if(str_starts_with($sql,'insert into "ppb_auth_audits"'))throw new \RuntimeException('Synthetic audit unavailable');});
        $user='U'.str_repeat('d',32);$tester=$this->command($user);self::assertSame(1,$tester->getStatusCode());self::assertStringContainsString('LINE_TEST_BINDING_DENIED',$tester->getDisplay());self::assertStringNotContainsString($user,$tester->getDisplay());self::assertSame($before,DB::table('ppb_line_bindings')->get()->toJson());self::assertSame(0,DB::table('ppb_line_binding_history')->count());Http::assertNothingSent();
    }
    public function test_r2_cli_without_000030_retains_existing_insert_only_behavior():void
    {
        $this->lineDatabase();Schema::table('ppb_line_bindings',fn(\Illuminate\Database\Schema\Blueprint $t)=>$t->timestamps());DB::table('ppb_line_bindings')->where('analyst_id',7)->delete();$user='U'.str_repeat('d',32);$before=DB::table('ppb_analysts')->get()->toJson();$tester=$this->command($user);
        self::assertSame(0,$tester->getStatusCode());self::assertSame(7,app(LineBindings::class)->resolve($user)->id);self::assertFalse(Schema::hasTable('ppb_line_binding_history'));self::assertFalse(Schema::hasTable('ppb_auth_audits'));self::assertSame($before,DB::table('ppb_analysts')->get()->toJson());self::assertStringNotContainsString($user,$tester->getDisplay());Http::assertNothingSent();
    }
    public function test_s1_hash_only_unbind_does_not_create_empty_pending_and_still_keeps_history():void
    {
        $this->database();$this->staff();$before=DB::table('ppb_line_bindings')->count();
        $this->post(self::HOST.'/admin/line-analysts/8/unbind',['revision_token'=>app(LineBindingAdmin::class)->revision(PpbAnalyst::findOrFail(8)),'confirm'=>'1'])->assertRedirect(self::HOST.'/admin/line-analysts')->assertSessionHas('status','已解除。此 LINE 沒有可還原的資料，分析師重新私訊官方帳號後會出現在待綁定清單。');
        self::assertSame(0,DB::table('ppb_line_pending_contacts')->count());self::assertSame($before,DB::table('ppb_line_bindings')->count());self::assertNotNull(DB::table('ppb_line_bindings')->where('analyst_id',8)->value('revoked_at'));self::assertSame('unbind',DB::table('ppb_line_binding_history')->sole()->action);self::assertSame('unbound',app(LineBindings::class)->lookup('U'.str_repeat('b',32))['state']);Http::assertNothingSent();
    }
}
