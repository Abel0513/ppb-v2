<?php
namespace App\Services\Ppb\Schedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Cache,DB,Http};
class JbotSuggester
{
    private const URL='https://api.sportsbot.tech/v2/odds';
    private const CODES=['NBA','MLB','CPB','NPB','KBO','FTB','ICE','TNS','VLB','BSK','BSE','BAD','TBT','LOL','CST'];
    private function result(string $status,?array $suggestion=null,string $current=''):array
    {
        $messages=['disabled'=>'建議功能尚未啟用','unmapped_sport'=>'此球種尚未設定對照','no_fixture'=>'找不到賽程','empty'=>'目前尚無開盤資料','ambiguous'=>'找到多場相符賽事，請人工確認','no_match'=>'沒有相符的賽事','busy'=>'請稍後再試','rate_limited'=>'查詢暫時受限，請稍後再試','error'=>'暫時無法取得建議編號','ok'=>'請核對隊名與時間後再套用'];
        return ['status'=>$status,'message'=>$messages[$status],'suggestion'=>$suggestion,'replaces'=>$suggestion!==null&&$current!==''&&$current!==$suggestion['id']];
    }
    public function suggest(int $fixtureId,string $current=''):array
    {
        if(!config('ppb_schedule.jbot_enabled')||!is_string(config('ppb_schedule.jbot_token'))||config('ppb_schedule.jbot_token')==='')return $this->result('disabled');
        $f=DB::table('ppb_sport_fixtures')->where('id',$fixtureId)->first();if(!$f||!$f->starts_at)return $this->result('no_fixture');
        $sport=config('ppb_schedule.jbot_sport_map.leagues',[])[$f->league??'']??config('ppb_schedule.jbot_sport_map.sports',[])[$f->sport]??null;
        if(!in_array($sport,self::CODES,true))return $this->result('unmapped_sport');
        try{
            $start=CarbonImmutable::parse($f->starts_at,'UTC')->tz('Asia/Taipei');$date=$start->format('Y-m-d');
            $response=$this->query($sport,$date);if($response['status']!=='data'&&$response['status']!=='empty')return $this->result($response['status']);
            $matched=$this->match($response['rows'],$f,$start,$sport,$current);
            if(in_array($matched['status'],['empty','no_match'],true)&&$start->hour<6){
                $response=$this->query($sport,$start->subDay()->format('Y-m-d'));if(!in_array($response['status'],['data','empty'],true))return $this->result($response['status']);
                return $this->match($response['rows'],$f,$start,$sport,$current);
            }
            return $matched;
        }catch(\Throwable $e){return $this->result('error');}
    }
    private function query(string $sport,string $date):array
    {
        $key='ppb:jbot:v1:'.$sport.':'.$date;
        if(Cache::has('ppb:jbot:backoff'))return ['status'=>'rate_limited'];
        $cached=Cache::get($key);if(is_array($cached))return $cached;
        $lock=Cache::lock($key.':lock',20);if(!$lock->get())return Cache::get($key.':stale')??['status'=>'busy'];
        try{
            $cached=Cache::get($key);if(is_array($cached))return $cached;
            $quota=Cache::lock('ppb:jbot:quota-lock',15);if(!$quota->get())return Cache::get($key.':stale')??['status'=>'busy'];
            try{
                $last=Cache::get('ppb:jbot:last-call');
                // Clock is shared with Laravel travelTo tests and uses subsecond precision.
                $now=CarbonImmutable::now()->getTimestampMs()/1000;
                if($last!==null&&$now-(float)$last<max(5,(int)config('ppb_schedule.jbot_min_interval_seconds',5)))return Cache::get($key.':stale')??['status'=>'busy'];
                Cache::put('ppb:jbot:last-call',$now,86400);
            }finally{$quota->release();}
            $out=['status'=>'error'];$ttl=30;
            try{
                if(config('ppb_schedule.jbot_base_url')!==self::URL)throw new \RuntimeException();
                $res=Http::withHeaders(['X-JBot-Token'=>config('ppb_schedule.jbot_token')])->withoutRedirecting()->timeout(8)->get(self::URL,['sport'=>$sport,'date'=>$date,'mode'=>'close']);
                if($res->status()===429){Cache::put('ppb:jbot:backoff',true,300);$out=['status'=>'rate_limited'];$ttl=300;}
                elseif($res->status()===200&&strlen($res->body())<=8000000){
                    $json=json_decode($res->body(),false,512,JSON_THROW_ON_ERROR);$rows=null;
                    foreach([$json,$json->data??null,$json->data->matches??null,$json->matches??null,$json->result??null]as$candidate)if(is_array($candidate)&&array_is_list($candidate)){$rows=$candidate;break;}
                    if($rows===null||count($rows)>5000)throw new \RuntimeException();
                    $out=['status'=>$rows?'data':'empty','rows'=>array_map(fn($r)=>is_object($r)?(array)$r:$r,$rows)];$ttl=$rows?max(600,(int)config('ppb_schedule.jbot_cache_seconds',600)):60;
                }
            }catch(\Throwable $e){/* Generic cached error, never response/exception/credential logging. */}
            Cache::put($key,$out,$ttl);if(($out['status']??null)==='data')Cache::put($key.':stale',$out,max(1200,$ttl*2));return $out;
        }finally{$lock->release();}
    }
    private function normalize(string $s):string
    {
        $s=class_exists(\Normalizer::class)?(\Normalizer::normalize($s,\Normalizer::FORM_KC)?:$s):mb_convert_kana($s,'KVas');return preg_replace('/[\s\p{Z}\p{P}\p{S}]+/u','',mb_strtolower($s));
    }
    private function team(string $s):string
    {
        $s=$this->normalize($s);foreach(config('ppb_schedule.jbot_team_aliases',[])as$alias=>$canonical)if($s===$this->normalize((string)$alias))return $this->normalize((string)$canonical);return $s;
    }
    private function match(array $rows,object $f,CarbonImmutable $start,string $sport,string $current):array
    {
        if(!$rows)return $this->result('empty');$matches=[];
        foreach($rows as$r){
            if(!is_array($r)||(!is_int($r['id']??null)&&!is_string($r['id']??null)))continue;$id=(string)$r['id'];
            if(!preg_match('/^[0-9]{1,10}$/D',$id)||$id==='8888'||!is_string($r['away']??null)||!is_string($r['home']??null)||mb_strlen($r['away'])>150||mb_strlen($r['home'])>150)continue;
            if($this->team($r['away'])===''||$this->team($r['home'])===''||$this->team($r['away'])!==$this->team($f->away_team??'')||$this->team($r['home'])!==$this->team($f->home_team??''))continue;
            $time=is_string($r['time']??null)?mb_substr($r['time'],0,80):null;$parsed=null;
            if($time!==null&&preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$/D',$time)){
                try{$parsed=CarbonImmutable::parse($time,'Asia/Taipei');}catch(\Throwable $e){}
            }
            if($parsed&&abs($parsed->timestamp-$start->timestamp)>max(0,(int)config('ppb_schedule.jbot_match_window_minutes',15))*60)continue;
            $matches[]=['id'=>$id,'jbot_sport'=>$sport,'time'=>$time,'away'=>$r['away'],'home'=>$r['home']];
        }
        return count($matches)===1?$this->result('ok',$matches[0],$current):$this->result($matches?'ambiguous':'no_match');
    }
}
