<?php
namespace App\Services\Ppb\Line;

use App\Models\PpbAssignment;
use Illuminate\Support\Facades\{Cache,Crypt,DB};
use Illuminate\Support\Str;

class LineWebhook
{
    public function __construct(private LinePolicy $policy,private LineBindings $bindings,private AnalystPortal $portal,private LineMessaging $messaging,private LongTextReader $reader){}
    public function realm(): string
    {
        return hash('sha256',json_encode([config('ppb_line.mode'),config('ppb_line.provider_id'),config('ppb_line.channel_id'),config('ppb_line.messaging_channel_id'),config('ppb_line.webhook_destination')],JSON_THROW_ON_ERROR));
    }
    private function key(string $user): string {return 'ppb-line-dm:'.$this->realm().':'.$this->policy->context().':'.$this->policy->userHash($user);}
    private function reply(string $token,string $text): void {if($token!=='')$this->messaging->reply($token,['type'=>'text','text'=>$text]);}
    public function event(string $user,array $event,string $eventHash): string
    {
        $token=is_string($event['replyToken']??null)&&strlen($event['replyToken'])<=256?$event['replyToken']:'';
        $binding=$this->bindings->lookup($user);
        $contact=DB::table('ppb_line_pending_contacts')->where('realm_hash',$this->realm())->where('user_hash',$this->policy->userHash($user))->first();
        $unbound=$binding['state']==='unbound';
        if($unbound){
            $this->pending($user,$contact);
            // First contact never runs keywords or treats this message as a manuscript.
            if(!$contact){$this->reply($token,'帳號尚待綁定，請聯絡管理員。');return 'PENDING';}
        }
        $analyst=$binding['analyst'];
        $temporary=$analyst && (in_array($analyst->name,config('ppb_line.temporary_names',[]),true)||in_array($analyst->display_name,config('ppb_line.temporary_names',[]),true));
        if($analyst && !$temporary && $contact && $contact->status==='pending'){
            DB::table('ppb_line_pending_contacts')->where('id',$contact->id)->update(['status'=>'resolved','updated_at'=>now()]);
        }
        if(!$unbound && ($binding['state']!=='bound' || !$analyst || $analyst->status!=='active' || !$this->policy->allowed((int)$analyst->id))){
            $this->reply($token,'此帳號目前無法使用上傳功能，請聯絡管理員。');return 'DENIED';
        }
        $text=($event['type']==='message' && ($event['message']['type']??null)==='text')?($event['message']['text']??null):null;
        // Known-record menu (and any future source-verified management commands) precedes temporary-name blocking.
        $menu=(string)config('ppb_line.webhook_menu_keyword');
        if(is_string($text) && $menu!=='' && $text===$menu){
            $links=[];foreach(['analyst','schedule','upload','longtext','stats'] as $page){$id=$this->policy->liffId($page);if($id!=='')$links[]='https://liff.line.me/'.rawurlencode($id);}
            $this->reply($token,$links?implode("\n",$links):'選單尚未設定。');return 'MENU';
        }
        if($unbound || $temporary){$this->reply($token,'帳號尚待綁定，請聯絡管理員。');return 'PENDING';}
        // Schedule is intentionally AFTER temporary/unbound blocking.
        $schedule=(string)config('ppb_line.webhook_schedule_keyword');
        if(is_string($text) && $schedule!=='' && $text===$schedule){
            $rows=$this->portal->picks((int)$analyst->id,now('Asia/Taipei')->format('Y-m'),'schedule');
            $this->reply($token,$rows?mb_substr(implode("\n",array_map(fn($r)=>$r['recommended_time'].' '.$r['matchup'],$rows)),0,4900):'目前沒有班表。');return 'SCHEDULE';
        }
        if($event['type']==='follow')return 'FOLLOW';
        if($event['type']==='postback')return $this->select($user,(int)$analyst->id,(string)($event['postback']['data']??''),$token,$eventHash);
        $message=$event['message']??[];$kind='short';$recommend='';$analysis='';
        if(($message['type']??null)==='file'){
            if(!is_string($message['fileName']??null)||!is_string($message['id']??null)||!is_numeric($message['fileSize']??null)||$message['fileSize']<0||$message['fileSize']>LongTextReader::MAX_BYTES){$this->reply($token,'檔案格式或大小不符。');return 'FILE_REJECTED';}
            try{$analysis=$this->reader->text($this->messaging->file($message['id'],$message['fileName']));}catch(\Throwable $e){$this->reply($token,'檔案無法安全解析，請重新提供支援格式。');return 'FILE_REJECTED';}
            $kind='long';$original=$analysis;
        }elseif(is_string($text)){
            $length=mb_strlen($text,'UTF-8');
            try{$this->reader->text($text);}catch(\Throwable $e){$this->reply($token,'文字格式或長度不符。');return 'TEXT_REJECTED';}
            if($length<18){$this->reply($token,'內容過短，請補充分析。');return 'TEXT_TOO_SHORT';}
            $lines=array_values(array_filter(preg_split('/\R/u',$text),fn($s)=>preg_match('/\S/u',$s)));
            $recommend=preg_replace('/^\s+|\s+$/u','',array_shift($lines)??'');$analysis=implode("\n",$lines);
            if($length<100 && trim($analysis)===''){$this->reply($token,'請將推薦與分析分行提供。');return 'BODY_REQUIRED';}
            if($length>=120 && $length<200){$this->reply($token,'此長度不屬於短文或長文，請調整後重送。');return 'TEXT_GAP';}
            if($length>=200){$kind='long';$analysis=$this->reader->text($text);$recommend='';}
            $original=$text;
        }else return 'IGNORED';
        $choices=$this->portal->messagePicks((int)$analyst->id,$kind);
        foreach($choices as &$choice)$choice['token']=Str::random(32);unset($choice);
        $state=['menu'=>Str::random(32),'analyst'=>(int)$analyst->id,'kind'=>$kind,'original'=>$original,'text'=>$analysis,'recommend'=>$recommend,'choices'=>$choices,'expires'=>now()->timestamp+600];
        $this->save($user,$state);$this->menu($token,$state,0);return 'MENU_READY';
    }
    private function requestId(string $eventHash): string
    {
        $h=hash('sha256',$this->realm().':'.$eventHash);
        return substr($h,0,8).'-'.substr($h,8,4).'-4'.substr($h,13,3).'-a'.substr($h,17,3).'-'.substr($h,20,12);
    }
    private function pending(string $user, ?object $existing): void
    {
        $key=['realm_hash'=>$this->realm(),'user_hash'=>$this->policy->userHash($user)];
        $values=['status'=>'pending','line_user_id_encrypted'=>Crypt::encryptString($user),'updated_at'=>now()];
        if(!$existing || $existing->line_display_name_encrypted===null){
            $name=$this->messaging->profile($user);
            if($name!==null)$values['line_display_name_encrypted']=Crypt::encryptString($name);
        }
        DB::table('ppb_line_pending_contacts')->insertOrIgnore($key+$values+['created_at'=>now()]);
        DB::table('ppb_line_pending_contacts')->where($key)->update($values);
    }
    private function save(string $user,array $state): void
    {
        $ttl=$state['expires']-now()->timestamp;if($ttl>0)Cache::put($this->key($user),Crypt::encryptString(json_encode($state,JSON_THROW_ON_ERROR)),$ttl);
    }
    private function menu(string $token,array $state,int $page): void
    {
        if($token==='')return;$items=[];
        foreach(array_slice($state['choices'],$page*10,10) as $choice)$items[]=['type'=>'action','action'=>['type'=>'postback','label'=>mb_substr($choice['label'],0,20),'data'=>'dm:'.$state['menu'].':s:'.$choice['token']]];
        foreach([$page-1=>'上一頁',$page+1=>'下一頁'] as $p=>$label)if($p>=0 && $p*10<count($state['choices']))$items[]=['type'=>'action','action'=>['type'=>'postback','label'=>$label,'data'=>'dm:'.$state['menu'].':p:'.$p]];
        $message=['type'=>'text','text'=>$items?'請選擇上傳場次（10 分鐘內有效）。':'目前沒有可上傳場次。'];
        if($items)$message['quickReply']=['items'=>$items];$this->messaging->reply($token,$message);
    }
    private function select(string $user,int $id,string $data,string $reply,string $eventHash): string
    {
        try{$raw=Cache::get($this->key($user));$state=is_string($raw)?json_decode(Crypt::decryptString($raw),true,32,JSON_THROW_ON_ERROR):null;}catch(\Throwable $e){$state=null;}
        if(!$state || $state['expires']<=now()->timestamp || $state['analyst']!==$id || !preg_match('/^dm:([A-Za-z0-9]{32}):(s|p):([A-Za-z0-9]{1,32})$/D',$data,$m)||!hash_equals($state['menu'],$m[1])){$this->reply($reply,'選單已失效，請重新傳送稿件。');return 'MENU_EXPIRED';}
        if($m[2]==='p'){
            if(!ctype_digit($m[3])||strlen($m[3])>6||(int)$m[3]*10>=count($state['choices']))return 'INVALID_OPTION';
            $this->menu($reply,$state,(int)$m[3]);return 'MENU_PAGE';
        }
        $index=null;foreach($state['choices'] as $i=>$choice)if(hash_equals($choice['token'],$m[3])){$index=$i;break;}
        if($index===null)return 'INVALID_OPTION';$choice=$state['choices'][$index];
        $cool='ppb-line-dm-option:'.$this->realm().':'.hash('sha256',$data);
        if(!Cache::add($cool,true,10))return 'DUPLICATE_OPTION';
        $longCool='ppb-line-dm-long:'.$this->realm().':'.$choice['id'];
        if($state['kind']==='long' && !Cache::add($longCool,true,120)){$this->reply($reply,'同一場長文請稍後再傳。');return 'LONG_COOLDOWN';}
        try{
            $this->portal->submit($id,$choice['id'],$state['kind'],$state['text'],$state['recommend'],$choice['revision'],$this->requestId($eventHash),true);
        }catch(\Throwable $e){
            if($state['kind']==='long')Cache::forget($longCool);
            $this->reply($reply,'場次或權限已變更，請重新傳送稿件選擇場次。');return 'SUBMISSION_REJECTED';
        }
        $a=PpbAssignment::with('game')->findOrFail($choice['id']);
        $row=DB::table('ppb_submissions')->where('assignment_id',$a->id)->sole();
        $state['choices'][$index]['revision']=$this->portal->version($a,$row,$a->game);$this->save($user,$state);
        $this->reply($reply,'稿件已保存。');
        try{app(LineManuscriptEffects::class)->run($a->id,$state['kind']);}catch(\Throwable $e){try{LineAudit::event($a->game_id,'line.effects_unavailable',['assignment_id'=>$a->id]);}catch(\Throwable $ignored){/* No raw error logging. */}}
        if($state['kind']==='long'){
            $status=DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->value('wp_status');
            $this->messaging->push($user,$status==='published'?'長文已發布。':'長文已保存，待發布或核對。');
        }
        return 'SAVED';
    }
}
