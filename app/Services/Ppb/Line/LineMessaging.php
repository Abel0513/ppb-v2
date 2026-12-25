<?php
namespace App\Services\Ppb\Line;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\UploadedFile;

/** Fixed LINE endpoints only. Never log request headers, message content or recipients. */
class LineMessaging
{
    private function maySend(): bool
    {
        if (!config('ppb_line.enabled') || !config('ppb_line.webhook_enabled') || !config('ppb_line.messaging_send_enabled')
            || !app(LinePolicy::class)->ready()) return false;
        if (config('ppb_line.mode') === 'production') {
            // Preserve the existing production pin and strict comparison.
            return config('ppb_line.messaging_channel_id') === config('ppb_line.production_messaging_channel_id');
        }
        if (config('ppb_line.mode') !== 'test') return false;
        $channel = (string) config('ppb_line.messaging_channel_id');
        $production = (string) config('ppb_line.production_messaging_channel_id');
        return preg_match('/^[0-9]+$/D', $channel) === 1 && preg_match('/^[0-9]+$/D', $production) === 1
            && ltrim($channel, '0') !== ltrim($production, '0');
    }
    public function reply(string $token, array $message): bool
    {
        if (!$this->maySend()) return false;
        return $this->send('reply', ['replyToken'=>$token,'messages'=>[$message]]);
    }
    public function push(string $user, string $text): bool
    {
        if (!$this->maySend()) return false;
        return $this->send('push', ['to'=>$user,'messages'=>[['type'=>'text','text'=>$text]]]);
    }

    /** Bearer links must never be echoed through LINE error bodies into application logs. */
    public function pushPrivateLink(string $user, string $text): bool
    {
        if (!$this->maySend()) return false;
        return $this->send('push', ['to'=>$user,'messages'=>[['type'=>'text','text'=>$text]]], true);
    }

    public function pushPrivateFlex(string $user, array $message): bool
    {
        if (!$this->maySend()) return false;
        return $this->send('push', ['to'=>$user,'messages'=>[$message]], true);
    }

    public static function isGroupId(string $id): bool
    {
        return preg_match('/^C[0-9a-f]{32}$/D', $id) === 1;
    }

    /** Scheduled notifications never accept a personal destination. */
    public function pushReminder(string $group, string $text): bool
    {
        if (config('ppb_line.mode') !== 'production' || !self::isGroupId($group) || !$this->maySend()) {
            return false;
        }

        return $this->send('push', ['to' => $group, 'messages' => [['type' => 'text', 'text' => $text]]]);
    }

    private function send(string $action, array $body, bool $private = false): bool
    {
        $token = (string) config('ppb_line.messaging_api_token');
        if ($token === '') {
            Log::warning('LINE 發送設定缺少權杖', ['action'=>$action]);
            return false;
        }
        try {
            $response = Http::withToken($token)->withoutRedirecting()->timeout(10)
                ->post('https://api.line.me/v2/bot/message/'.$action, $body);
        } catch (\Throwable $e) {
            Log::error('LINE 發送連線失敗', ['action'=>$action, 'status'=>null, 'body'=>null, 'error'=>$e::class]);
            return false;
        }
        $reply = $action === 'reply' ? $response->json() : null;
        if ($response->successful() && empty($reply['error']) && empty($reply['errorCode'])
            && empty($reply['error_code']) && empty($reply['errors'])) return true;

        if ($private) {
            Log::error('LINE 私人連結發送未獲受理', ['action'=>$action, 'status'=>$response->status()]);
            return false;
        }

        // LINE can echo invalid fields. Keep the response, masking credentials and destinations.
        $private = array_filter([$token, $body['replyToken'] ?? null, $body['to'] ?? null, $body['messages'][0]['text'] ?? null]);
        $detail = str_replace($private, '[已遮罩]', $response->body());
        $detail = preg_replace('/[UCR][a-f0-9]{32}/i', '[已遮罩]', $detail);
        Log::error('LINE 發送未獲受理', ['action'=>$action, 'status'=>$response->status(), 'body'=>$detail]);

        return false;
    }

    /** Signed source ID only; profile response identity must agree. Never log URL/body/errors. */
    public function profile(string $user): ?string
    {
        if(!preg_match('/^U[0-9a-f]{32}$/D',$user))return null;
        $token=(string)config('ppb_line.messaging_api_token');if($token==='')return null;
        try{
            $res=Http::withToken($token)->withoutRedirecting()->timeout(5)->withOptions(['progress'=>static function($total,$downloaded){
                if($total>65536 || $downloaded>65536)throw new \RuntimeException('LINE_PROFILE_LIMIT');
            }])->get('https://api.line.me/v2/bot/profile/'.$user);
            if(!$res->successful() || strlen($res->body())>65536 || $res->json('userId')!==$user)return null;
            $name=$res->json('displayName');
            return is_string($name) && mb_check_encoding($name,'UTF-8') && mb_strlen($name)<=256 && trim($name)!==''
                && !preg_match('/[\x00-\x1f\x7f]/u',$name) ? $name : null;
        }catch(\Throwable $e){return null;}
    }
    public function file(string $id, string $name): string { return $this->fileWithSource($id,$name)['text']; }
    public function fileWithSource(string $id, string $name): array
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
            $file=new UploadedFile($path,$name,null,null,true);
            $source=app(ManuscriptArchive::class)->fileMeta($file);
            $text=app(LongTextReader::class)->read($file);
            return ['text'=>$text,'source'=>$source,'raw_text'=>strtolower($file->getClientOriginalExtension())==='txt'?(string)file_get_contents($path):$text];
        } catch(\Throwable $e){if($e instanceof \Symfony\Component\HttpKernel\Exception\HttpException && $e->getStatusCode()===503)throw $e;abort(422,'LINE_FILE_INVALID');}
        finally {if(is_file($path))unlink($path);}
    }
}
