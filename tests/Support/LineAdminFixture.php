<?php
namespace Tests\Support;
use App\Models\PpbAccount;
use App\Services\Ppb\Line\{LinePolicy,LineWebhook,LinePendingContacts};
use Illuminate\Support\Facades\{DB,Schema,Crypt,Cache};
use Illuminate\Database\Schema\Blueprint;
use Mockery;
trait LineAdminFixture {
    use LineBusinessFixture;
    protected function database(): void
    {
        $this->businessDatabase();Cache::flush();config(['ppb_line.enabled'=>false,'ppb_line.webhook_enabled'=>false,'ppb_line.messaging_channel_id'=>'102',
            'ppb_line.production_messaging_channel_id'=>'202','ppb_line.webhook_destination'=>'U'.str_repeat('c',32),'ppb_line.messaging_channel_secret'=>'synthetic']);
        Schema::table('ppb_games', fn (Blueprint $t) => $t->unsignedBigInteger('reviewer_analyst_id')->nullable());
        Schema::table('ppb_analysts',function(Blueprint $t){foreach(['rating_level','analyst_level'] as $f)$t->integer($f)->nullable();foreach(['color','background'] as $f)$t->string($f)->nullable();$t->timestamps();});
        Schema::table('ppb_line_bindings',fn(Blueprint $t)=>$t->timestamps());
        DB::statement('CREATE TABLE ppb_auth_audits (id INTEGER PRIMARY KEY,account_id INT,event TEXT,ip TEXT,user_agent TEXT,created_at DATETIME)');
        DB::statement('CREATE TABLE ppb_line_pending_contacts (id INTEGER PRIMARY KEY,realm_hash TEXT,user_hash TEXT,line_user_id_encrypted TEXT NOT NULL,line_display_name_encrypted TEXT,status TEXT,created_at DATETIME,updated_at DATETIME)');
        DB::statement('CREATE UNIQUE INDEX ppb_line_pending_realm_user_uq ON ppb_line_pending_contacts(realm_hash,user_hash)');
        DB::statement('CREATE TABLE ppb_line_webhook_receipts (id INTEGER PRIMARY KEY,realm_hash TEXT,event_hash TEXT,status TEXT,result_code TEXT,created_at DATETIME,updated_at DATETIME,UNIQUE(realm_hash,event_hash))');
        DB::statement('CREATE UNIQUE INDEX ppb_line_realm_user_uq ON ppb_line_bindings(provider_id,channel_id,user_hash)');
        DB::statement('CREATE UNIQUE INDEX ppb_line_realm_analyst_uq ON ppb_line_bindings(provider_id,channel_id,analyst_id)');
        (require database_path('migrations/2026_12_16_000030_add_line_binding_lifecycle_and_history.php'))->up();
        DB::table('ppb_line_bindings')->where('analyst_id',7)->delete();
        DB::table('ppb_analysts')->update(['line_id'=>null]);
    }
    protected function staff(bool $private=true,bool $manage=true,bool $active=true,bool $owner=true): void
    {
        $u=Mockery::mock(PpbAccount::class)->makePartial();$u->forceFill(['id'=>71,'name'=>'Synthetic staff','username'=>'synthetic','is_active'=>$active]);
        $u->shouldReceive('hasPpbPermission')->andReturnUsing(fn($p)=>$p==='schedules.view'||($p==='schedules.manage'&&$manage)||($p==='accounts.manage'&&$private));
        $roles=Mockery::mock(\Illuminate\Database\Eloquent\Relations\BelongsToMany::class);$roles->shouldReceive('where')->andReturnSelf();$roles->shouldReceive('exists')->andReturn($owner);$u->shouldReceive('roles')->andReturn($roles);$this->actingAs($u,'ppb');
    }
    protected function contact(int $id=1,string $char='d',?string $name='Synthetic LINE contact',string $status='pending'): object
    {
        $user='U'.substr(str_repeat($char,32),0,32);
        DB::table('ppb_line_pending_contacts')->insert(['id'=>$id,'realm_hash'=>app(LineWebhook::class)->realm(),'user_hash'=>app(LinePolicy::class)->userHash($user),
            'line_user_id_encrypted'=>Crypt::encryptString($user),'line_display_name_encrypted'=>$name!==null?Crypt::encryptString($name):null,'status'=>$status,'created_at'=>now(),'updated_at'=>now()]);
        return DB::table('ppb_line_pending_contacts')->where('id',$id)->first();
    }
    protected function bind(object $row,array $extra=[])
    {
        return $this->postJson(self::URL.'/contacts/'.$row->id.'/bind',$extra+['analyst_id'=>7,'revision_token'=>app(LinePendingContacts::class)->version($row)]);
    }
}
