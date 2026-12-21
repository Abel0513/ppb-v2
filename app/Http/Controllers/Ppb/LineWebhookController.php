<?php
namespace App\Http\Controllers\Ppb;

use App\Http\Middleware\PpbRequireSecureHost;
use App\Services\Ppb\Line\{LinePolicy,LineWebhook};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache,DB,Schema,RateLimiter,Log};

class LineWebhookController
{
    public function __invoke(Request $request, LineWebhook $webhook, LinePolicy $policy)
    {
        abort_unless(config('ppb_line.enabled') && config('ppb_line.webhook_enabled'),404);
        abort_unless(PpbRequireSecureHost::eligible($request),403);
        $secret=(string)config('ppb_line.messaging_channel_secret');
        $body=$request->getContent();$signature=(string)$request->header('X-Line-Signature');
        abort_unless($secret!=='' && strlen($body)<=1048576 && hash_equals(base64_encode(hash_hmac('sha256',$body,$secret,true)),$signature),403,'LINE_WEBHOOK_SIGNATURE');
        $channel=(string)config('ppb_line.messaging_channel_id');$production=(string)config('ppb_line.production_messaging_channel_id');
        abort_unless($policy->ready() && preg_match('/^[0-9]+$/D',$channel) && preg_match('/^[0-9]+$/D',$production)
            && (config('ppb_line.mode')==='test' ? $channel!==$production : $channel===$production),503,'LINE_WEBHOOK_CONFIG');
        try {$data=json_decode($body,true,32,JSON_THROW_ON_ERROR);}catch(\Throwable $e){abort(400,'LINE_WEBHOOK_JSON');}
        $destination=(string)config('ppb_line.webhook_destination');
        abort_unless(preg_match('/^U[0-9a-f]{32}$/D',$destination) && ($data['destination']??null)===$destination
            && is_array($data['events']??null) && array_is_list($data['events']) && count($data['events'])<=50,400,'LINE_WEBHOOK_ENVELOPE');
        abort_unless(Schema::hasTable('ppb_line_pending_contacts') && Schema::hasTable('ppb_line_webhook_receipts'),503,'LINE_WEBHOOK_SCHEMA');
        foreach($data['events'] as $event){
            if(!is_array($event) || ($event['source']['type']??null)!=='user')continue;
            $user=$event['source']['userId']??null;$eventId=$event['webhookEventId']??null;
            if(!is_string($user)||!preg_match('/^U[0-9a-f]{32}$/D',$user)||!is_string($eventId)||$eventId===''||strlen($eventId)>200)continue;
            if(!in_array($event['type']??null,['message','postback','follow'],true))continue;
            $realm=$webhook->realm();
            $rate='ppb-line-dm-rate:'.$realm.':'.$policy->userHash($user);
            abort_if(RateLimiter::tooManyAttempts($rate,120),429,'LINE_WEBHOOK_RATE');RateLimiter::hit($rate,60);
            $eventHash=hash_hmac('sha256',$eventId,(string)config('app.key'));
            $lock=Cache::lock('ppb-line-dm-lock:'.$realm.':'.$policy->userHash($user), LineWebhook::PROCESSING_SECONDS);
            abort_unless($lock->get(),503,'LINE_WEBHOOK_BUSY');
            try{
                $key = ['realm_hash'=>$realm, 'event_hash'=>$eventHash];
                $receipt = DB::table('ppb_line_webhook_receipts')->where($key);
                // Use the existing result column as an ownership token until processing completes.
                $claim = bin2hex(random_bytes(16));
                $values = ['status'=>'processing', 'result_code'=>$claim, 'updated_at'=>now()];
                if (!DB::table('ppb_line_webhook_receipts')->insertOrIgnore($key + $values + ['created_at'=>now()])) {
                    $taken = (clone $receipt)->where('status', 'processing')
                        ->where('updated_at', '<=', now()->subMinutes(15))->update($values);
                    if (!$taken) {
                        if ((clone $receipt)->whereIn('status', ['done', 'reply_failed'])->exists()) continue;
                        abort(503, '事件仍在處理中，請稍後重試。');
                    }
                    Log::warning('重新處理逾時的 LINE 事件', ['event_hash'=>$eventHash]);
                }
                $owned = $receipt->where('status','processing')->where('result_code',$claim);
                try {
                    $code = $webhook->event($user, $event, $eventHash);
                    $status = in_array($code, ['SAVED_REPLY_FAILED','REJECTED_REPLY_FAILED'], true) ? 'reply_failed' : 'done';
                    if ($status === 'reply_failed') Log::error('稿件處理後 LINE 回覆失敗', ['event_hash'=>$eventHash, 'result_code'=>$code]);
                    abort_unless((clone $owned)->update(['status'=>$status,'result_code'=>$code,'updated_at'=>now()]),
                        503, '事件處理權已變更。');
                } catch (\Throwable $e) {
                    // A late worker cannot delete a replacement claim or a completed receipt.
                    $owned->delete();
                    Log::error('LINE 事件處理失敗，等待重送', ['event_hash'=>$eventHash, 'error'=>$e::class]);
                    if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpException && $e->getStatusCode()===503) throw $e;
                    abort(503, '事件處理失敗，請稍後重試。');
                }
            }finally{$lock->release();}
        }
        return response()->json(['ok'=>true])->header('Cache-Control','no-store');
    }
}
