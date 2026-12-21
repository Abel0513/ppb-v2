<?php
namespace Tests\Feature;
use App\Services\Ppb\Line\LinePolicy;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\{DB,Http,Schema,Cache};
use Tests\Support\DisposableMysql57;
use Tests\TestCase;

class LineWebhookMysql57Test extends TestCase
{
    public function test_signed_pending_contacts_and_receipts_are_unique_without_touching_formal_bindings(): void
    {
        $server=new DisposableMysql57;
        try {
            $pdo=$server->pdo();config(['database.connections.dm_mysql'=>['driver'=>'mysql','database'=>'mysql','username'=>'root','password'=>'','unix_socket'=>$server->socket(),'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>'','strict'=>true]]);
            DB::purge('dm_mysql');DB::setDefaultConnection('dm_mysql');DB::connection()->setPdo($pdo);
            foreach([
                'ppb_analysts (id BIGINT PRIMARY KEY,name VARCHAR(100),display_name VARCHAR(100),status VARCHAR(16),line_id VARCHAR(255),line_name VARCHAR(255),created_at DATETIME NULL,updated_at DATETIME NULL)',
                'ppb_line_bindings (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,revocation_key BIGINT UNSIGNED NOT NULL DEFAULT 0,revoked_at DATETIME NULL,provider_id VARCHAR(32),channel_id VARCHAR(32),user_hash CHAR(64),analyst_id BIGINT,created_at DATETIME NULL,updated_at DATETIME NULL,UNIQUE(provider_id,channel_id,user_hash),UNIQUE(provider_id,channel_id,analyst_id))',
                'ppb_line_pending_contacts (id BIGINT AUTO_INCREMENT PRIMARY KEY,realm_hash CHAR(64) COLLATE utf8mb4_bin,user_hash CHAR(64) COLLATE utf8mb4_bin,line_user_id_encrypted TEXT NOT NULL,line_display_name_encrypted TEXT NULL,status VARCHAR(16),created_at DATETIME,updated_at DATETIME,UNIQUE(realm_hash,user_hash))',
                'ppb_line_binding_history (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,analyst_id BIGINT,actor_id BIGINT,action VARCHAR(24),mode VARCHAR(16),realm_hash CHAR(64),old_user_hash CHAR(64) NULL,new_user_hash CHAR(64) NULL,created_at DATETIME)',
                'ppb_line_webhook_receipts (id BIGINT AUTO_INCREMENT PRIMARY KEY,realm_hash CHAR(64) COLLATE utf8mb4_bin,event_hash CHAR(64) COLLATE utf8mb4_bin,status VARCHAR(16),result_code VARCHAR(40),created_at DATETIME,updated_at DATETIME,UNIQUE(realm_hash,event_hash))',
            ] as $table)DB::statement('CREATE TEMPORARY TABLE '.$table.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            Schema::partialMock()->shouldReceive('hasTable')->andReturnUsing(fn($t)=>in_array($t,['ppb_line_pending_contacts','ppb_line_webhook_receipts','ppb_line_bindings','ppb_line_binding_history'],true));
            Schema::shouldReceive('hasColumn')->andReturnUsing(fn($t,$c)=>$t==='ppb_line_bindings'&&$c==='revocation_key');
            config(['app.url'=>'https://v2.csdatw.xyz','app.key'=>'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=','cache.default'=>'array',
                'ppb_line'=>['enabled'=>true,'webhook_enabled'=>true,'messaging_send_enabled'=>true,'mode'=>'test','provider_id'=>'100','channel_id'=>'101','channel_secret'=>'synthetic',
                'production_provider_id'=>'200','production_channel_id'=>'201','test_analyst_ids'=>[7],'messaging_channel_id'=>'102','production_messaging_channel_id'=>'202',
                'messaging_api_token'=>'synthetic','messaging_channel_secret'=>'synthetic-message-secret','webhook_destination'=>'U'.str_repeat('c',32)]]);Cache::flush();Http::preventStrayRequests();
            DB::table('ppb_analysts')->insert(['id'=>7,'name'=>'Synthetic','status'=>'active','line_id'=>'FORMAL_UNCHANGED','line_name'=>'Formal']);$formal=DB::table('ppb_analysts')->get()->toJson();
            $event=['type'=>'message','webhookEventId'=>'synthetic-1','replyToken'=>'synthetic','source'=>['type'=>'user','userId'=>'U'.str_repeat('a',32)],'message'=>['type'=>'text','text'=>str_repeat('文',200)]];
            $send=function($event,$valid=true){$body=json_encode(['destination'=>config('ppb_line.webhook_destination'),'events'=>[$event]]);$sig=$valid?base64_encode(hash_hmac('sha256',$body,config('ppb_line.messaging_channel_secret'),true)):'wrong';return $this->call('POST','https://v2.csdatw.xyz/api/line/webhook',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_X_LINE_SIGNATURE'=>$sig],$body);};
            Http::swap((new Factory)->preventStrayRequests()->fake(['https://api.line.me/v2/bot/message/reply'=>Http::response([]),'https://api.line.me/v2/bot/profile/*'=>Http::response(['userId'=>$event['source']['userId'],'displayName'=>'Synthetic LINE name'])]));
            $send($event,false)->assertForbidden();self::assertSame(0,DB::table('ppb_line_pending_contacts')->count());
            $send($event)->assertOk();$send($event)->assertOk();self::assertSame(1,DB::table('ppb_line_webhook_receipts')->count());self::assertSame(1,DB::table('ppb_line_pending_contacts')->count());
            DB::table('ppb_line_bindings')->insert(['provider_id'=>'100','channel_id'=>'101','user_hash'=>app(LinePolicy::class)->userHash($event['source']['userId']),'analyst_id'=>7]);
            $contact=DB::table('ppb_line_pending_contacts')->first();self::assertSame($event['source']['userId'],Crypt::decryptString($contact->line_user_id_encrypted));self::assertSame('Synthetic LINE name',Crypt::decryptString($contact->line_display_name_encrypted));
            $event['message']['text']='tiny';$event['webhookEventId']='synthetic-2';$send($event)->assertOk();self::assertSame('TEXT_TOO_SHORT',DB::table('ppb_line_webhook_receipts')->orderByDesc('id')->value('result_code'));
            self::assertSame($formal,DB::table('ppb_analysts')->get()->toJson());self::assertSame(1,DB::table('ppb_line_pending_contacts')->count());self::assertSame('resolved',DB::table('ppb_line_pending_contacts')->value('status'));Http::assertSentCount(3);Http::assertSent(fn($r)=>$r->method()==='GET');
            // Admin preparation binds existing analysts only, with real transactional MySQL.
            DB::statement('CREATE TEMPORARY TABLE ppb_auth_audits (id BIGINT AUTO_INCREMENT PRIMARY KEY,account_id BIGINT,event VARCHAR(48),ip VARCHAR(45),user_agent VARCHAR(255),created_at DATETIME) ENGINE=InnoDB');
            config(['ppb_line.enabled'=>false,'ppb_line.webhook_enabled'=>false,'ppb_line.test_analyst_ids'=>[7,8,9],'ppb_line.temporary_names'=>['Placeholder']]);
            foreach([8,9] as $id)DB::table('ppb_analysts')->insert(['id'=>$id,'name'=>'Placeholder','status'=>'active','line_id'=>null]);
            $service=app(\App\Services\Ppb\Line\LinePendingContacts::class);$realm=app(\App\Services\Ppb\Line\LineWebhook::class)->realm();
            foreach([[2,'e'],[3,'f']] as [$id,$char])DB::table('ppb_line_pending_contacts')->insert(['id'=>$id,'realm_hash'=>$realm,'user_hash'=>app(LinePolicy::class)->userHash('U'.str_repeat($char,32)),
                'status'=>'pending','line_user_id_encrypted'=>Crypt::encryptString('U'.str_repeat($char,32)),'line_display_name_encrypted'=>Crypt::encryptString('Pending contact'),'created_at'=>now(),'updated_at'=>now()]);
            self::assertSame(2,$service->listing()['contacts']->total());
            $row=DB::table('ppb_line_pending_contacts')->where('id',2)->first();$service->bind(2,8,$service->version($row),'Verified analyst',71);
            self::assertSame('resolved',DB::table('ppb_line_pending_contacts')->where('id',2)->value('status'));self::assertSame('Verified analyst',DB::table('ppb_analysts')->where('id',8)->value('name'));
            self::assertNull(DB::table('ppb_analysts')->where('id',8)->value('line_id'));self::assertSame(8,(int)app(\App\Services\Ppb\Line\LineBindings::class)->resolve('U'.str_repeat('e',32))->id);
            $row=DB::table('ppb_line_pending_contacts')->where('id',3)->first();
            try{$service->bind(3,8,$service->version($row),null,71);self::fail('Cannot reassign an existing test binding');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){self::assertSame(409,$e->getStatusCode());}
            DB::statement('DROP TEMPORARY TABLE ppb_auth_audits');
            try{$service->bind(3,9,$service->version($row),'Verified nine',71);self::fail('Audit failure must roll back');}catch(\RuntimeException $e){self::assertSame('LINE_PENDING_WRITE_FAILED',$e->getMessage());self::assertNull($e->getPrevious());}
            self::assertSame('Placeholder',DB::table('ppb_analysts')->where('id',9)->value('name'));self::assertSame('pending',DB::table('ppb_line_pending_contacts')->where('id',3)->value('status'));
            self::assertFalse(DB::table('ppb_line_bindings')->where('analyst_id',9)->exists());self::assertSame(3,DB::table('ppb_analysts')->count());Http::assertSentCount(3);

        }finally{DB::disconnect('dm_mysql');DB::purge('dm_mysql');$server->destroy();self::assertFalse(is_dir($server->directory));}
    }
}
