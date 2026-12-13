<?php
namespace Tests\Feature;
use App\Models\PpbAnalyst;
use App\Services\Ppb\Line\{LineBindingAdmin,LineBindings,LinePendingContacts,LinePolicy,LineWebhook};
use Illuminate\Support\Facades\{DB,Schema,Crypt,Http};
use Tests\Support\DisposableMysql57;
use Tests\TestCase;

class LineBindingAdminMysql57Test extends TestCase
{
    public function test_real_mysql57_gated_unique_index_binary_binding_history_and_soft_retirement():void
    {
        $server=new DisposableMysql57;
        try{
            $pdo=$server->pdo();config(['app.key'=>'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                'database.connections.mysql'=>['driver'=>'mysql','database'=>'mysql','username'=>'root','password'=>'','unix_socket'=>$server->socket(),'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>'','strict'=>true],
                'ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.production_provider_id'=>'200','ppb_line.production_channel_id'=>'201','ppb_line.channel_secret'=>'synthetic','ppb_line.messaging_channel_id'=>'202','ppb_line.production_messaging_channel_id'=>'202','ppb_line.webhook_destination'=>'U'.str_repeat('c',32),'ppb_line.admin_production_bind_enabled'=>true,'ppb_line.production_analyst_ids'=>[7,8]]);
            DB::purge('mysql');DB::setDefaultConnection('mysql');DB::connection()->setPdo($pdo);Http::preventStrayRequests();
            // Verified disposable tmpfs/socket container; existing mysql schema only, no new database.
            DB::statement('CREATE TABLE ppb_analysts (id BIGINT UNSIGNED PRIMARY KEY,name VARCHAR(100),display_name VARCHAR(100),status VARCHAR(16),line_id VARCHAR(255),line_name VARCHAR(255),created_at DATETIME,updated_at DATETIME) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            DB::statement('CREATE TABLE ppb_auth_audits (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,account_id BIGINT,event VARCHAR(100),ip VARCHAR(45),user_agent VARCHAR(255),created_at DATETIME) ENGINE=InnoDB');
            foreach([7,8] as $id)DB::table('ppb_analysts')->insert(['id'=>$id,'name'=>'Synthetic','status'=>'active']);
            $unique=require database_path('migrations/2026_12_16_000029_add_unique_line_id_to_ppb_analysts.php');
            foreach(['','U'.str_repeat('a',32)] as $bad){DB::table('ppb_analysts')->update(['line_id'=>$bad]);$before=DB::table('ppb_analysts')->get()->toJson();try{$unique->up();self::fail();}catch(\RuntimeException $e){self::assertSame('ANALYST_LINE_ID_DUPLICATES_PRESENT',$e->getMessage());}self::assertSame($before,DB::table('ppb_analysts')->get()->toJson());}
            DB::table('ppb_analysts')->update(['line_id'=>null]);$unique->up();self::assertTrue(Schema::hasIndex('ppb_analysts','ppb_analysts_line_id_uq'));self::assertSame(2,DB::table('ppb_analysts')->whereNull('line_id')->count());
            $user='U'.str_repeat('d',32);DB::table('ppb_analysts')->where('id',7)->update(['line_id'=>$user]);
            try{DB::table('ppb_analysts')->where('id',8)->update(['line_id'=>$user]);self::fail();}catch(\Illuminate\Database\QueryException $e){self::assertSame(1062,(int)$e->errorInfo[1]);}
            DB::table('ppb_analysts')->update(['line_id'=>null]);
            (require database_path('migrations/2026_12_05_000020_create_ppb_line_bindings.php'))->up();
            (require database_path('migrations/2026_12_09_000022_create_ppb_line_webhook_records.php'))->up();
            (require database_path('migrations/2026_12_16_000030_add_line_binding_lifecycle_and_history.php'))->up();
            $hash=app(LinePolicy::class)->userHash($user);
            DB::table('ppb_line_pending_contacts')->insert(['id'=>1,'realm_hash'=>app(LineWebhook::class)->realm(),'user_hash'=>$hash,'line_user_id_encrypted'=>Crypt::encryptString($user),'line_display_name_encrypted'=>Crypt::encryptString('Synthetic contact'),'status'=>'pending','created_at'=>now(),'updated_at'=>now()]);
            $pending=app(LinePendingContacts::class);$admin=app(LineBindingAdmin::class);$row=DB::table('ppb_line_pending_contacts')->first();
            $pending->bindProduction(1,7,$pending->version($row),null,71);self::assertSame('bound',app(LineBindings::class)->lookup($user)['state']);self::assertSame('Synthetic contact',PpbAnalyst::find(7)->line_name);
            $admin->change(7,$admin->revision(PpbAnalyst::findOrFail(7)),71);self::assertSame('unbound',app(LineBindings::class)->lookup($user)['state']);self::assertSame('pending',DB::table('ppb_line_pending_contacts')->value('status'));
            $row=DB::table('ppb_line_pending_contacts')->first();$pending->bindProduction(1,8,$pending->version($row),null,71);self::assertSame(8,app(LineBindings::class)->lookup($user)['analyst']->id);self::assertSame(3,DB::table('ppb_line_binding_history')->count());
            // Active uniqueness remains strict while historical test rows survive unbind/rebind.
            config(['ppb_line.mode'=>'test','ppb_line.provider_id'=>'100','ppb_line.channel_id'=>'101','ppb_line.messaging_channel_id'=>'102','ppb_line.test_analyst_ids'=>[7,8]]);
            $bindings=app(LineBindings::class);$bindings->bindTest(7,$user);$old=DB::table('ppb_line_bindings')->first();DB::table('ppb_line_bindings')->where('id',$old->id)->update(['revocation_key'=>$old->id,'revoked_at'=>now()]);$bindings->bindTest(8,$user);self::assertSame(2,DB::table('ppb_line_bindings')->count());self::assertSame(8,$bindings->lookup($user)['analyst']->id);
            try{$bindings->bindTest(7,$user);self::fail();}catch(\Illuminate\Database\QueryException $e){self::assertSame(1062,(int)$e->errorInfo[1]);}
            // Two real sessions: prove an active-identity uniqueness wait, then a fixed 1062 loser.
            $raceHash=str_repeat('e',64);DB::beginTransaction();DB::table('ppb_line_bindings')->insert(['provider_id'=>'300','channel_id'=>'301','user_hash'=>$raceHash,'analyst_id'=>7]);
            $input=new \Symfony\Component\Process\InputStream;$worker=new \Symfony\Component\Process\Process(['php',base_path('tests/Support/line-binding-unique-worker.php'),$server->socket()]);$worker->setInput($input);$worker->setTimeout(15);$worker->start();$input->write(json_encode(['hash'=>$raceHash])."\n");
            try{
                self::assertTrue($worker->waitUntil(fn($type,$out)=>str_contains($out,'attempting')));
                $observer=$server->pdo();$deadline=microtime(true)+5;$waiting=false;
                do{$waiting=(int)$observer->query('SELECT COUNT(*) FROM information_schema.innodb_lock_waits')->fetchColumn()>0;if(!$waiting)usleep(10000);}while(!$waiting&&microtime(true)<$deadline);
                self::assertTrue($waiting,'Unique-key contention must be observed before releasing the first transaction');DB::commit();$worker->wait();self::assertSame(0,$worker->getExitCode());self::assertStringContainsString('conflict:1062',$worker->getOutput());
                self::assertSame(1,DB::table('ppb_line_bindings')->where('provider_id','300')->count());
            }finally{if(DB::connection()->transactionLevel())DB::rollBack();$input->close();if($worker->isRunning())$worker->stop(0);}
            try{$unique->down();self::fail();}catch(\LogicException $e){self::assertSame('ANALYST_LINE_ID_UNIQUE_ROLLBACK_REQUIRES_REVIEW',$e->getMessage());}
            self::assertSame(4,(int)DB::selectOne('SELECT COUNT(*) n FROM information_schema.SCHEMATA')->n);Http::assertNothingSent();
        }finally{DB::purge('mysql');$server->destroy();self::assertFalse($server->exists());}
    }
}
