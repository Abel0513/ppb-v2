<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\LineMessaging;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LineMessagingRealmTest extends TestCase
{
    private function settings(string $mode='test'): void
    {
        config(['app.key'=>'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'ppb_line'=>['enabled'=>true,'webhook_enabled'=>true,'messaging_send_enabled'=>true,'mode'=>$mode,
                'provider_id'=>$mode==='production'?'200':'100','channel_id'=>$mode==='production'?'201':'101',
                'production_provider_id'=>'200','production_channel_id'=>'201','channel_secret'=>'synthetic',
                'test_analyst_ids'=>[7],'messaging_channel_id'=>$mode==='production'?'202':'102','production_messaging_channel_id'=>'202',
                'messaging_api_token'=>$mode==='production'?'synthetic-production-token':'synthetic-test-token']]);
        // Fresh fake on EVERY case; caught transport exceptions must not make negative tests vacuous.
        Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['ok'=>true])]));
    }
    private function sendBoth(): void
    {
        $messaging=new LineMessaging;
        $messaging->reply('synthetic-reply',['type'=>'text','text'=>'Synthetic choice']);
        $messaging->push('U'.str_repeat('a',32),'Synthetic saved');
    }
    public function test_test_channel_can_reply_and_push_using_its_configured_token(): void
    {
        $this->settings();$this->sendBoth();Http::assertSentCount(2);
        Http::assertSent(fn($r)=>$r->method()==='POST'&&$r->url()==='https://api.line.me/v2/bot/message/reply'&&$r->hasHeader('Authorization','Bearer synthetic-test-token')&&$r['replyToken']==='synthetic-reply');
        Http::assertSent(fn($r)=>$r->method()==='POST'&&$r->url()==='https://api.line.me/v2/bot/message/push'&&$r->hasHeader('Authorization','Bearer synthetic-test-token')&&$r['to']==='U'.str_repeat('a',32));
    }
    public static function rejectedTestChannels(): array
    {
        return [['202','202'],[202,'202'],['0202','202'],['202','000202'],['102x','202'],['','202'],[null,'202'],['102',''],['102','formal'],['102',null]];
    }
    #[DataProvider('rejectedTestChannels')]
    public function test_test_mode_rejects_formal_or_unverifiable_channel($current,$formal): void
    {
        $this->settings();config(['ppb_line.messaging_channel_id'=>$current,'ppb_line.production_messaging_channel_id'=>$formal]);$this->sendBoth();Http::assertNothingSent();
    }
    public static function requiredGates(): array {return [['enabled'],['webhook_enabled'],['messaging_send_enabled'],['policy']];}
    #[DataProvider('requiredGates')]
    public function test_each_send_gate_is_required(string $gate): void
    {
        $this->settings();if($gate==='policy')config(['ppb_line.channel_secret'=>'']);else config(['ppb_line.'.$gate=>false]);$this->sendBoth();Http::assertNothingSent();
    }
    public function test_production_matching_pin_keeps_existing_reply_and_push_behavior(): void
    {
        $this->settings('production');$this->sendBoth();Http::assertSentCount(2);Http::assertSent(fn($r)=>$r->hasHeader('Authorization','Bearer synthetic-production-token'));
    }
    public function test_production_rejects_other_channel_and_unknown_mode_never_sends(): void
    {
        $this->settings('production');config(['ppb_line.messaging_channel_id'=>'102']);$this->sendBoth();Http::assertNothingSent();
        $this->settings('preview');$this->sendBoth();Http::assertNothingSent();
    }
    public function test_production_keeps_strict_pin_comparison_and_missing_token_never_sends(): void
    {
        $this->settings('production');config(['ppb_line.messaging_channel_id'=>202]);$this->sendBoth();Http::assertNothingSent();
        $this->settings();config(['ppb_line.messaging_api_token'=>'']);$this->sendBoth();Http::assertNothingSent();
    }

    public function test_http_results_include_redacted_failure_details_and_transport_failure(): void
    {
        $this->settings();
        \Illuminate\Support\Facades\Log::spy();
        Http::swap((new Factory)->preventStrayRequests());
        Http::fakeSequence()->push([],202)->push([],204)
            ->push('invalid synthetic-reply synthetic-test-token',400)
            ->push('too many requests',429)->push(['errorCode'=>'INVALID_REPLY_TOKEN'],200);
        $client = new LineMessaging;
        $payload = ['type'=>'text','text'=>'私人訊息'];
        self::assertTrue($client->reply('synthetic-reply',$payload));
        self::assertTrue($client->push('synthetic-user','私人訊息'));
        self::assertFalse($client->reply('synthetic-reply',$payload));
        self::assertFalse($client->push('synthetic-user','私人訊息'));
        self::assertFalse($client->reply('synthetic-reply',$payload));
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->with('LINE 發送未獲受理', [
            'action'=>'reply','status'=>400,'body'=>'invalid [已遮罩] [已遮罩]',
        ])->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->with('LINE 發送未獲受理', [
            'action'=>'push','status'=>429,'body'=>'too many requests',
        ])->once();
        Http::swap((new Factory)->preventStrayRequests()->fake(fn()=>throw new \RuntimeException('private')));
        self::assertFalse($client->push('synthetic-user','私人訊息'));
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->with('LINE 發送連線失敗', [
            'action'=>'push','status'=>null,'body'=>null,'error'=>\RuntimeException::class,
        ])->once();
    }

}
