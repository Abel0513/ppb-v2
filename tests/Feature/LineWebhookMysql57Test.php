<?php
namespace Tests\Feature;
use App\Services\Ppb\Line\LinePolicy;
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
                'ppb_analysts (id BIGINT PRIMARY KEY,name VARCHAR(100),display_name VARCHAR(100),status VARCHAR(16),line_id VARCHAR(255),line_name VARCHAR(255))',
                'ppb_line_bindings (provider_id VARCHAR(32),channel_id VARCHAR(32),user_hash CHAR(64),analyst_id BIGINT)',
                'ppb_line_pending_contacts (id BIGINT AUTO_INCREMENT PRIMARY KEY,realm_hash CHAR(64) COLLATE utf8mb4_bin,user_hash CHAR(64) COLLATE utf8mb4_bin,status VARCHAR(16),created_at DATETIME,updated_at DATETIME,UNIQUE(realm_hash,user_hash))',
                'ppb_line_webhook_receipts (id BIGINT AUTO_INCREMENT PRIMARY KEY,realm_hash CHAR(64) COLLATE utf8mb4_bin,event_hash CHAR(64) COLLATE utf8mb4_bin,status VARCHAR(16),result_code VARCHAR(40),created_at DATETIME,updated_at DATETIME,UNIQUE(realm_hash,event_hash))',
            ] as $table)DB::statement('CREATE TEMPORARY TABLE '.$table.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            Schema::partialMock()->shouldReceive('hasTable')->andReturnUsing(fn($t)=>in_array($t,['ppb_line_pending_contacts','ppb_line_webhook_receipts'],true));
            config(['app.url'=>'https://v2.csdatw.xyz','app.key'=>'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=','cache.default'=>'array',
                'ppb_line'=>['enabled'=>true,'webhook_enabled'=>true,'mode'=>'test','provider_id'=>'100','channel_id'=>'101','channel_secret'=>'synthetic',
                'production_provider_id'=>'200','production_channel_id'=>'201','test_analyst_ids'=>[7],'messaging_channel_id'=>'102','production_messaging_channel_id'=>'202',
                'messaging_channel_secret'=>'synthetic-message-secret','webhook_destination'=>'U'.str_repeat('c',32)]]);Cache::flush();Http::preventStrayRequests();
            DB::table('ppb_analysts')->insert(['id'=>7,'name'=>'Synthetic','status'=>'active','line_id'=>'FORMAL_UNCHANGED','line_name'=>'Formal']);$formal=DB::table('ppb_analysts')->get()->toJson();
            $event=['type'=>'message','webhookEventId'=>'synthetic-1','replyToken'=>'synthetic','source'=>['type'=>'user','userId'=>'U'.str_repeat('a',32)],'message'=>['type'=>'text','text'=>str_repeat('文',200)]];
            $send=function($event,$valid=true){$body=json_encode(['destination'=>config('ppb_line.webhook_destination'),'events'=>[$event]]);$sig=$valid?base64_encode(hash_hmac('sha256',$body,config('ppb_line.messaging_channel_secret'),true)):'wrong';return $this->call('POST','https://v2.csdatw.xyz/api/line/webhook',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_X_LINE_SIGNATURE'=>$sig],$body);};
            $send($event,false)->assertForbidden();self::assertSame(0,DB::table('ppb_line_pending_contacts')->count());
            $send($event)->assertOk();$send($event)->assertOk();self::assertSame(1,DB::table('ppb_line_webhook_receipts')->count());self::assertSame(1,DB::table('ppb_line_pending_contacts')->count());
            DB::table('ppb_line_bindings')->insert(['provider_id'=>'100','channel_id'=>'101','user_hash'=>app(LinePolicy::class)->userHash($event['source']['userId']),'analyst_id'=>7]);
            $event['webhookEventId']='synthetic-2';$send($event)->assertOk();self::assertSame('PENDING',DB::table('ppb_line_webhook_receipts')->orderByDesc('id')->value('result_code'));
            self::assertSame($formal,DB::table('ppb_analysts')->get()->toJson());self::assertSame(1,DB::table('ppb_line_pending_contacts')->count());Http::assertNothingSent();
        }finally{DB::disconnect('dm_mysql');DB::purge('dm_mysql');$server->destroy();self::assertFalse(is_dir($server->directory));}
    }
}
