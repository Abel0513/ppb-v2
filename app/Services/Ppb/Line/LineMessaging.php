<?php
namespace App\Services\Ppb\Line;

use Illuminate\Support\Facades\Http;
use Illuminate\Http\UploadedFile;

/** Fixed LINE endpoints only. No raw response/exception/token/user logging. */
class LineMessaging
{
    private function maySend(): bool
    {
        return config('ppb_line.enabled') && config('ppb_line.webhook_enabled') && config('ppb_line.messaging_send_enabled')
            && config('ppb_line.mode') === 'production' && app(LinePolicy::class)->ready()
            && config('ppb_line.messaging_channel_id') === config('ppb_line.production_messaging_channel_id');
    }
    public function reply(string $token, array $message): void
    {
        if (!$this->maySend()) return;
        $this->send('reply', ['replyToken'=>$token,'messages'=>[$message]]);
    }
    public function push(string $user, string $text): void
    {
        if (!$this->maySend()) return;
        $this->send('push', ['to'=>$user,'messages'=>[['type'=>'text','text'=>$text]]]);
    }
    private function send(string $action, array $body): void
    {
        $token=(string)config('ppb_line.messaging_api_token');if($token==='')return;
        try { Http::withToken($token)->withoutRedirecting()->timeout(10)->post('https://api.line.me/v2/bot/message/'.$action,$body); }
        catch (\Throwable $e) { /* Never retry a consumed reply token or log transport payloads. */ }
    }
    public function file(string $id, string $name): string
    {
        abort_unless(preg_match('/^[0-9]{1,32}$/D',$id) && in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),['docx','odt','txt','pdf'],true),422,'LINE_FILE_TYPE');
        $token=(string)config('ppb_line.messaging_api_token');abort_if($token==='',503,'LINE_FILE_CONFIG');
        $path=tempnam(sys_get_temp_dir(),'ppb-line-');abort_if($path===false,503,'LINE_FILE_TEMP');
        try {
            // Stream to a private temporary file, abort while downloading rather than buffer unbounded bytes.
            chmod($path,0600);
            $res=Http::withToken($token)->withoutRedirecting()->timeout(15)->withOptions(['sink'=>$path,
                'progress'=>static function($total,$downloaded){if($total>LongTextReader::MAX_BYTES || $downloaded>LongTextReader::MAX_BYTES)throw new \RuntimeException('LINE_FILE_LIMIT');}])
                ->get('https://api-data.line.me/v2/bot/message/'.$id.'/content');
            abort_unless($res->successful(),422,'LINE_FILE_FETCH');
            // Http fakes do not implement sink. Only copy a bounded fake/body if sink was empty.
            if(filesize($path)===0){$body=$res->body();abort_if(strlen($body)>LongTextReader::MAX_BYTES,422,'LINE_FILE_LIMIT');file_put_contents($path,$body);}
            clearstatcache(true,$path);abort_if(filesize($path)>LongTextReader::MAX_BYTES,422,'LINE_FILE_LIMIT');
            return app(LongTextReader::class)->read(new UploadedFile($path,'manuscript.'.strtolower(pathinfo($name,PATHINFO_EXTENSION)),null,null,true));
        } catch(\Throwable $e){abort(422,'LINE_FILE_INVALID');}
        finally {if(is_file($path))unlink($path);}
    }
}
