<?php
namespace App\Services\Ppb\Line;

use App\Models\PpbAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Cache,Crypt,DB};
use Illuminate\Support\Str;

class LineWebhook
{
    // GPT (120s), WordPress (30s + 15s), number synchronization and notifications.
    public const PROCESSING_SECONDS = 360;

    public function __construct(private LinePolicy $policy,private LineBindings $bindings,private AnalystPortal $portal,private LineMessaging $messaging,private LongTextReader $reader){}
    public function realm(): string
    {
        return hash('sha256',json_encode([config('ppb_line.mode'),config('ppb_line.provider_id'),config('ppb_line.channel_id'),config('ppb_line.messaging_channel_id'),config('ppb_line.webhook_destination')],JSON_THROW_ON_ERROR));
    }
    private function key(string $user): string {return 'ppb-line-dm:'.$this->realm().':'.$this->policy->context().':'.$this->policy->userHash($user);}
    private function reply(string $token, string $text): void
    {
        abort_unless($token !== '' && $this->messaging->reply($token, ['type'=>'text','text'=>$text]),
            503, 'LINE 回覆失敗，請稍後重試。');
    }
    public function event(string $user,array $event,string $eventHash): string
    {
        $token=is_string($event['replyToken']??null)&&strlen($event['replyToken'])<=256?$event['replyToken']:'';
        $binding=$this->bindings->lookup($user);
        $contact=DB::table('ppb_line_pending_contacts')->where('realm_hash',$this->realm())->where('user_hash',$this->policy->userHash($user))->first();
        $unbound=$binding['state']==='unbound';
        if($unbound){
            $this->pending($user,$contact);
            // Every genuinely unbound message stops here; delivery retries remain receipt-deduplicated.
            $this->reply($token,'歡迎加入CSDA運彩協會，請通知管理者綁定分析師編號。');return 'PENDING';
        }
        $analyst=$binding['analyst'];
        $temporary=$analyst && (in_array($analyst->name,config('ppb_line.temporary_names',[]),true)||in_array($analyst->display_name,config('ppb_line.temporary_names',[]),true));
        if($analyst && !$temporary && $contact && $contact->status==='pending'){
            DB::table('ppb_line_pending_contacts')->where('id',$contact->id)->update(['status'=>'resolved','updated_at'=>now()]);
        }
        if(!$unbound && ($binding['state']!=='bound' || !$analyst || $analyst->status!=='active' || !$this->policy->allowed((int)$analyst->id))){
            $this->reply($token,'歡迎加入CSDA運彩協會，請通知管理者綁定分析師編號。');return 'DENIED';
        }
        $text=($event['type']==='message' && ($event['message']['type']??null)==='text')?($event['message']['text']??null):null;
        if($event['type']==='follow'){$this->reply($token,'歡迎回到CSDA運彩協會。');return 'FOLLOW';}
        // PIP:160,326-328,347-357,376-378,569-570,832: commands precede /help;
        // the legacy implementations are stubs, not permission to perform external updates.
        if (is_string($text) && in_array($text,['更新官網','更新長文','代班'],true)) {
            if ((int)$analyst->user_type !== 1) $this->reply($token,'你沒有權限!!');
            else $this->reply($token,"「{$text}」指令目前尚未開放。\n請改由後台操作。");
            return 'ADMIN_COMMAND';
        }
        // PIP:162: known-record menu precedes temporary-name blocking.
        $menu=(string)config('ppb_line.webhook_menu_keyword');
        if(is_string($text) && $menu!=='' && $text===$menu){
            $message=app(LineHelpMenu::class)->message();
            abort_unless($token !== '' && $this->messaging->reply($token, $message), 503, 'LINE 選單回覆失敗，請稍後重試。');
            return 'MENU';
        }
        if($temporary){$this->reply($token,'未綁定!!請通知管理者綁定分析師編號。');return 'PENDING';}
        // Schedule is intentionally AFTER temporary/unbound blocking.
        $schedule=(string)config('ppb_line.webhook_schedule_keyword');
        if(is_string($text) && $schedule!=='' && $text===$schedule){
            $this->reply($token, mb_substr($this->scheduleText((int) $analyst->id), 0, 4900));
            return 'SCHEDULE';
        }
        if($event['type']==='postback')return $this->select($user,(int)$analyst->id,(string)($event['postback']['data']??''),$token,$eventHash);
        $message=$event['message']??[];$kind='short';$recommend='';$analysis='';$rawFile=null;
        if(($message['type']??null)==='file'){
            if(!is_string($message['fileName']??null)||!is_string($message['id']??null)||!is_numeric($message['fileSize']??null)||$message['fileSize']<0||$message['fileSize']>LongTextReader::MAX_BYTES){$this->reply($token,'檔案下載失敗');return 'FILE_REJECTED';}
            try{$download=$this->messaging->fileWithSource($message['id'],$message['fileName']);$analysis=$this->reader->text($download['text']);$rawFile=$download['source'];}catch(\Throwable $e){if($e instanceof \Symfony\Component\HttpKernel\Exception\HttpException && $e->getStatusCode()===503)throw $e;$this->reply($token,'只支援 docx / odt / txt / pdf');return 'FILE_REJECTED';}
            $kind='long';$original=$download['raw_text'];
        }elseif(is_string($text)){
            $length=mb_strlen($text,'UTF-8');
            if($length<18){$this->reply($token,'不要和我聊天.. 我沒空😦');return 'TEXT_TOO_SHORT';}
            try{$this->reader->text($text);}catch(\Throwable $e){$this->reply($token,'文字格式或長度不符。');return 'TEXT_REJECTED';}
            // PIP:633-658: preserve recommendation bytes and internal paragraph breaks.
            $lines=explode("\n",$text);
            while ($lines && trim($lines[0])==='') array_shift($lines);
            $recommend=array_shift($lines)??'';
            while ($lines && trim($lines[0])==='') array_shift($lines);
            $analysis=implode("\n",$lines);
            if($length<100 && trim($analysis)===''){$this->reply($token,"🚫上傳推薦+短文，請【換行】將推薦與短文區隔。\n\n範例:\n我的推薦\n響尾蛇Nelson近期回穩，近2場都繳出優質先發，在主場防禦率僅2字頭，對手打擊率才2，本場要單隊打大不容易");return 'BODY_REQUIRED';}
            if($length>=120 && $length<200){$this->reply($token,'短文長度限制為120字。');return 'TEXT_GAP';}
            if($length>=200){$kind='long';$analysis=$this->reader->text($text);$recommend='';}
            $original=$text;
        }else{$this->reply($token,'不要和我聊天.. 我沒空😦');return 'IGNORED';}
        // PIP:276,312: intake adjustment precedes the separate publication adjustment.
        if($kind==='long' && config('ppb_line.gpt_adjustment_enabled',false) && config('ppb_line.enabled') && config('ppb_line.mode')==='production' && $this->policy->ready())
            $analysis=app(LineManuscriptEffects::class)->adjust($analysis);
        $choices=$this->portal->messagePicks((int)$analyst->id,$kind);
        foreach($choices as &$choice)$choice['token']=Str::random(32);unset($choice);
        $state=['menu'=>Str::random(32),'analyst'=>(int)$analyst->id,'kind'=>$kind,'original'=>$original,'raw_file'=>$rawFile,'text'=>$analysis,'recommend'=>$recommend,'choices'=>$choices,'expires'=>now()->timestamp+600];
        $this->save($user,$state);$this->menu($token,$state,0);return 'MENU_READY';
    }
    private function dateType($time, bool $bonus, bool $long): string
    {
        $date=$time instanceof \DateTimeInterface?CarbonImmutable::instance($time):CarbonImmutable::parse($time,'Asia/Taipei');
        $date=$date->tz('Asia/Taipei');
        return $date->format('n/j').'('.['日','一','二','三','四','五','六'][$date->dayOfWeek].') '.($bonus?'BONUS':($long?'分析文':'推薦+短文'));
    }
    private function successText(PpbAssignment $a, ?string $link=null): string
    {
        $matchup=trim((string)$a->game->matchup_text);
        if($matchup==='')$matchup='未知賽事';
        else{$parts=explode('@',$matchup);$home=trim($parts[count($parts)-1]);$away=preg_replace('/.*\s/','',trim($parts[0]));$matchup=$away.'@'.$home;}
        return $this->dateType($a->game->recommended_at,$a->kind==='bonus',$a->kind==='long')."\n【".$matchup."】\n上傳成功。✅".($link!==null?"\n".$link:'');
    }
    private function scheduleText(int $id): string
    {
        $rows=$this->portal->picks($id,now('Asia/Taipei')->format('Y-m'),'schedule');
        if(!$rows)return '目前沒有安排您的班次，請聯繫排班人員確認。';
        $uploaded=DB::table('ppb_submissions')->whereIn('assignment_id',array_column($rows,'pick_id'))->where('submitted_analyst_id',$id)
            ->whereIn('status',['submitted','approved','changes_requested','legacy_imported'])
            ->where(fn($q)=>$q->whereNotNull('submitted_at')->orWhere('status','legacy_imported'))->pluck('assignment_id')->all();
        // PIP:594: the raw schedule matchup, or 未知賽事 when it is empty.
        $matchups=\App\Models\PpbGame::whereIn('id',array_column($rows,'gid'))->pluck('matchup_text','id');
        // PIP:609-611 uses PHP empty(trim(...)): blank or "0" recommend_pick / short_analysis means 未上傳.
        $blank=static fn($value)=>in_array(trim((string)$value),['','0'],true);
        $parts=[];foreach($rows as $row){
            $matchup=trim((string)($matchups[$row['gid']]??''));
            $missing=$row['is_long']?!in_array($row['pick_id'],$uploaded):($blank($row['recommend_pick'])||$blank($row['short_analysis']));
            $parts[]=$this->dateType($row['recommended_time'],(bool)$row['is_bonus'],(bool)$row['is_long'])
                ."\n【".($matchup!==''?$matchup:'未知賽事').'】'.($missing?"\n🆘未上傳!":'');
        }
        return implode("\n\n",$parts);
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
        $items=[];
        // PIP:742-759: up to twelve choices plus cancellation fit on one page.
        $size=count($state['choices'])<=12?12:10;
        foreach(array_slice($state['choices'],$page*$size,$size) as $choice)$items[]=['type'=>'action','action'=>['type'=>'postback','label'=>mb_substr($choice['label'],0,20),'data'=>'dm:'.$state['menu'].':s:'.$choice['token']]];
        foreach([$page-1=>'上一頁',$page+1=>'下一頁'] as $p=>$label)if($p>=0 && $p*$size<count($state['choices']))$items[]=['type'=>'action','action'=>['type'=>'postback','label'=>$label,'data'=>'dm:'.$state['menu'].':p:'.$p]];
        $message=['type'=>'text','text'=>$items?'請選擇要上傳的場次：':'目前沒有安排您的班次，請聯繫排班人員確認。'];
        if($items)$items[]=['type'=>'action','action'=>['type'=>'postback','label'=>'取消上傳','data'=>'cancel_upload']];
        if($items)$message['quickReply']=['items'=>$items];
        abort_unless($token !== '' && $this->messaging->reply($token, $message),
            503, 'LINE 場次選單回覆失敗，請稍後重試。');
    }
    private function select(string $user,int $id,string $data,string $reply,string $eventHash): string
    {
        if($data==='cancel_upload'){Cache::forget($this->key($user));$this->reply($reply,'已取消上傳。');return 'CANCELLED';}
        try{$raw=Cache::get($this->key($user));$state=is_string($raw)?json_decode(Crypt::decryptString($raw),true,32,JSON_THROW_ON_ERROR):null;}catch(\Throwable $e){$state=null;}
        if(!$state || $state['expires']<=now()->timestamp || $state['analyst']!==$id || !preg_match('/^dm:([A-Za-z0-9]{32}):(s|p):([A-Za-z0-9]{1,32})$/D',$data,$m)||!hash_equals($state['menu'],$m[1])){$this->reply($reply,'已取消上傳。');return 'MENU_EXPIRED';}
        if($m[2]==='p'){
            $size=count($state['choices'])<=12?12:10;
            if(!ctype_digit($m[3])||strlen($m[3])>6||(int)$m[3]*$size>=count($state['choices']))return 'INVALID_OPTION';
            // Re-render only still-available choices; keep original tokens/expiry for clear stale-click errors.
            $ids = array_column($this->portal->messagePicks($id,$state['kind']), 'id');
            $display = $state;
            $display['choices'] = array_values(array_filter($state['choices'],fn($choice)=>in_array($choice['id'],$ids,true)));
            $page = min((int)$m[3],max(0,(int)ceil(count($display['choices'])/(count($display['choices'])<=12?12:10))-1));
            $this->menu($reply,$display,$page);return 'MENU_PAGE';
        }
        $index=null;foreach($state['choices'] as $i=>$choice)if(hash_equals($choice['token'],$m[3])){$index=$i;break;}
        if($index===null)return 'INVALID_OPTION';$choice=$state['choices'][$index];
        $current = PpbAssignment::with('game')->find($choice['id']);
        if ($current && ((int)$current->current_analyst_id===$id || $this->portal->open($current))
            && app(\App\Services\Ppb\GameStartTime::class)->hasStarted($current->game)) {
            $this->reply($reply,\App\Services\Ppb\GameStartTime::CLOSED_MESSAGE);return 'SUBMISSION_REJECTED';
        }
        $cool='ppb-line-dm-option:'.$this->realm().':'.hash('sha256',$data);
        $optionLock = Cache::lock($cool, 10);
        if (! $optionLock->get()) return 'DUPLICATE_OPTION';
        $longLock = $state['kind'] === 'long'
            ? Cache::lock('ppb-line-dm-long:'.$this->realm().':'.$choice['id'], self::PROCESSING_SECONDS)
            : null;
        if ($longLock && ! $longLock->get()) {
            $this->reply($reply, '⏳ 分析文上傳中，請稍候...');
            return 'LONG_COOLDOWN';
        }
        try {
            return $this->submitChoice($user, $id, $reply, $eventHash, $state, $index);
        } catch (\Throwable $e) {
            $optionLock->release();
            throw $e;
        } finally {
            $longLock?->release();
        }
    }

    private function submitChoice(string $user, int $id, string $reply, string $eventHash, array $state, int $index): string
    {
        $choice = $state['choices'][$index];
        if($state['kind']==='long')$this->reply($reply,'⏳ 分析文上傳中，請稍候...');
        try{
            $this->portal->submit($id,$choice['id'],$state['kind'],$state['text'],$state['recommend'],$choice['revision'],$this->requestId($eventHash),true,$state['original'],$state['raw_file']??null);
        }catch(\Throwable $e){
            if(!($e instanceof \Illuminate\Validation\ValidationException)
                && !($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $e->getStatusCode()<500))throw $e;
            $error = $e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['kickoff'])
                ? \App\Services\Ppb\GameStartTime::CLOSED_MESSAGE : '目前沒有安排您的班次，請聯繫排班人員確認。';
            if($state['kind']==='long')$this->messaging->push($user,$error);else $this->reply($reply,$error);return 'SUBMISSION_REJECTED';
        }
        $a=PpbAssignment::with('game')->findOrFail($choice['id']);
        $row=DB::table('ppb_submissions')->where('assignment_id',$a->id)->sole();
        $state['choices'][$index]['revision']=$this->portal->version($a,$row,$a->game);$this->save($user,$state);
        // A failed acknowledgement must not interrupt effects or replay a committed submission.
        $acknowledged = $state['kind'] === 'long' || ($reply !== '' &&
            $this->messaging->reply($reply, ['type'=>'text', 'text'=>$this->successText($a)]));
        $link=null;
        try{$link=app(LineManuscriptEffects::class)->run($a->id,$state['kind'],true);}catch(\Throwable $e){try{LineAudit::event($a->game_id,'line.effects_unavailable',['assignment_id'=>$a->id]);}catch(\Throwable $ignored){/* No raw error logging. */}}
        app(\App\Services\Ppb\Schedule\UploadLotteryNumber::class)->fill((int)$a->game_id);
        // Filling a number changes game revision; WP can also change long recommend_pick.
        // Refresh only this still-current menu, for both short and long uploads.
        try{
            $cached=Cache::get($this->key($user));$latest=is_string($cached)?json_decode(Crypt::decryptString($cached),true):null;
            if(($latest['menu']??null)===$state['menu']){
                $fresh=$a->fresh('game');$row=DB::table('ppb_submissions')->where('assignment_id',$a->id)->sole();
                $state['choices'][$index]['revision']=$this->portal->version($fresh,$row,$fresh->game);$this->save($user,$state);
            }
        }catch(\Throwable $ignored){/* Menu refresh is best effort, without logging private data. */}
        if($state['kind']==='long'){
            if(config('ppb_line.mode')!=='production' || !config('ppb_line.wp_publish_enabled'))$link=null;
            $this->messaging->push($user,$this->successText($a,$link));
        }
        return $acknowledged ? 'SAVED' : 'SAVED_REPLY_FAILED';
    }
}
