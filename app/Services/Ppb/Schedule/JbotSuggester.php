<?php
namespace App\Services\Ppb\Schedule;
use App\Models\PpbGame;
use App\Services\Ppb\{GameMatchup,JbotPlan};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Cache,DB,Http};
class JbotSuggester
{
    private const URL='https://api.sportsbot.tech/v2/odds';
    private const CODES=['NBA','MLB','CPB','NPB','KBO','FTB','ICE','TNS','VLB','BSK','BSE','BAD','TBT','LOL','CST'];
    private function result(string $status,?array $suggestion=null,string $current=''):array
    {
        $messages=['disabled'=>'建議功能尚未啟用','unmapped_sport'=>'此球種尚未設定對照','no_fixture'=>'找不到賽程','empty'=>'目前尚無開盤資料','ambiguous'=>'找到多場相符賽事，請人工確認','no_match'=>'沒有相符的賽事','busy'=>'請稍後再試','rate_limited'=>'查詢暫時受限，請稍後再試','daily_limit'=>'今日 JBOT 查詢次數已達上限','error'=>'暫時無法取得建議編號','ok'=>'請核對隊名與時間後再套用'];
        return ['status'=>$status,'message'=>$messages[$status],'suggestion'=>$suggestion,'replaces'=>$suggestion!==null&&$current!==''&&$current!==$suggestion['id']];
    }
    private function enabled(): bool
    {
        $token = config('ppb_schedule.jbot_token');
        return config('ppb_schedule.jbot_enabled') && is_string($token) && $token !== '';
    }

    public function suggest(int $fixtureId,string $current='',bool $requireTime=false,?CarbonImmutable $startOverride=null,bool $waitForInterval=false):array
    {
        if (!$this->enabled()) return $this->result('disabled');
        $f=DB::table('ppb_sport_fixtures')->where('id',$fixtureId)->first();if(!$f||(!$f->starts_at&&!$startOverride))return $this->result('no_fixture');
        try { $start = $startOverride ?? CarbonImmutable::parse($f->starts_at, 'UTC'); }
        catch (\Throwable $e) { return $this->result('error'); }
        return $this->lookup($f, $start, $current, $requireTime, $waitForInterval);
    }

    public function suggestManual(PpbGame $game, ?CarbonImmutable $start, bool $waitForInterval): array
    {
        if (!$this->enabled()) return $this->result('disabled');
        $teams = GameMatchup::resolve($game, null);
        if ($teams['away'] === '' || $teams['home'] === '') return $this->result('no_match');

        $matchup = (object) [
            'league' => $teams['league'], 'sport' => $game->sport,
            'away_team' => $teams['away'], 'home_team' => $teams['home'],
        ];
        $reference = $start ?? $game->recommended_at?->toImmutable();
        if (!$reference) return $this->result('no_match');
        return $this->lookup($matchup, $reference, '', true, $waitForInterval, afterRecommendation: $start === null);
    }

    private function lookup(object $f, CarbonImmutable $reference, string $current, bool $requireTime, bool $waitForInterval, bool $afterRecommendation = false): array
    {
        $sport=config('ppb_schedule.jbot_sport_map.leagues',[])[$f->league??'']??config('ppb_schedule.jbot_sport_map.sports',[])[$f->sport]??null;
        if(!in_array($sport,self::CODES,true))return $this->result('unmapped_sport');
        try{
            $start=$reference->tz('Asia/Taipei');$date=$start->format('Y-m-d');
            $response=$this->query($sport,$date,$waitForInterval);if($response['status']!=='data'&&$response['status']!=='empty')return $this->result($response['status']);
            $matched=$this->match($response['rows'],$f,$start,$sport,$current,$requireTime,$afterRecommendation);
            if ($afterRecommendation) return $matched;
            if(in_array($matched['status'],['empty','no_match'],true)&&$start->hour<6){
                $response=$this->query($sport,$start->subDay()->format('Y-m-d'), true);if(!in_array($response['status'],['data','empty'],true))return $this->result($response['status']);
                return $this->match($response['rows'],$f,$start,$sport,$current,$requireTime);
            }
            return $matched;
        }catch(\Throwable $e){return $this->result('error');}
    }
    private function query(string $sport,string $date, bool $waitForInterval = false):array
    {
        $key='ppb:jbot:v1:'.$sport.':'.$date;
        if(Cache::has('ppb:jbot:backoff'))return ['status'=>'rate_limited'];
        $cached=Cache::get($key);if(is_array($cached))return $cached;
        // Never sleep under a cache lock. Recheck shared quota and interval on reservation.
        if ($waitForInterval) {
            $wait = (float) Cache::get('ppb:jbot:last-call', 0) + JbotPlan::interval()
                - CarbonImmutable::now()->getTimestampMs() / 1000;
            if ($wait > 0 && $wait <= JbotPlan::interval()) {
                \Illuminate\Support\Sleep::usleep((int) ceil($wait * 1000000));
            }
            if (Cache::has('ppb:jbot:backoff')) return ['status'=>'rate_limited'];
        }
        $lock=Cache::lock($key.':lock',20);if(!$lock->get())return Cache::get($key.':stale')??['status'=>'busy'];
        try{
            $cached=Cache::get($key);if(is_array($cached))return $cached;
            $quota=Cache::lock('ppb:jbot:quota-lock',15);if(!$quota->get())return Cache::get($key.':stale')??['status'=>'busy'];
            try{
                $last=Cache::get('ppb:jbot:last-call');
                $now=CarbonImmutable::now()->getTimestampMs()/1000;
                if(config('ppb_schedule.jbot_base_url')!==self::URL)return ['status'=>'error'];
                $dailyKey='ppb:jbot:daily:'.CarbonImmutable::now('Asia/Taipei')->format('Y-m-d');
                $used=(int)Cache::get($dailyKey,0);
                if($used >= JbotPlan::DAILY_LIMIT)return Cache::get($key.':stale')??['status'=>'daily_limit'];
                if($last!==null&&$now-(float)$last<JbotPlan::interval())return Cache::get($key.':stale')??['status'=>'busy'];
                // One shared cache lock covers reservation, HTTP and usage reconciliation.
                // Production uses CACHE_STORE=database; tests use their isolated in-memory store.
                Cache::put($dailyKey,$used+1,172800);
                Cache::put('ppb:jbot:last-call',$now,86400);
                $out=['status'=>'error'];$ttl=30;
                try{
                    $res=Http::withHeaders(['X-JBot-Token'=>config('ppb_schedule.jbot_token')])->withoutRedirecting()->timeout(8)->get(self::URL,['sport'=>$sport,'date'=>$date,'mode'=>'close']);
                    $json=null;
                    if(strlen($res->body())<=8000000){
                        try{$json=json_decode($res->body(),false,512,JSON_THROW_ON_ERROR);}catch(\Throwable $e){}
                    }
                    $upstreamUsed=$json->user->day_used??null;$upstreamLimit=$json->user->day_limit??null;
                    if(is_numeric($upstreamUsed)&&is_numeric($upstreamLimit)&&is_finite((float)$upstreamUsed)&&is_finite((float)$upstreamLimit)
                        &&(float)$upstreamUsed>=0&&(float)$upstreamUsed<=PHP_INT_MAX&&(float)$upstreamLimit>=0){
                        Cache::put($dailyKey,max((int)Cache::get($dailyKey,0),(int)ceil((float)$upstreamUsed)),172800);
                    }
                    if($res->status()===429){Cache::put('ppb:jbot:backoff',true,300);$out=['status'=>'rate_limited'];$ttl=300;}
                    elseif($res->status()===200&&$json!==null){
                        $rows=null;
                        foreach([$json,$json->data??null,$json->data->matches??null,$json->matches??null,$json->result??null]as$candidate)if(is_array($candidate)&&array_is_list($candidate)){$rows=$candidate;break;}
                        if($rows===null||count($rows)>5000)throw new \RuntimeException();
                        $out=['status'=>$rows?'data':'empty','rows'=>array_map(fn($r)=>is_object($r)?(array)$r:$r,$rows)];$ttl=$rows?max(600,(int)config('ppb_schedule.jbot_cache_seconds',600)):60;
                    }
                }catch(\Throwable $e){/* No response, exception, credential or team logging. */}
                Cache::put($key,$out,$ttl);if(($out['status']??null)==='data')Cache::put($key.':stale',$out,max(1200,$ttl*2));return $out;
            }finally{$quota->release();}
        }finally{$lock->release();}
    }
    private function match(array $rows,object $f,CarbonImmutable $start,string $sport,string $current,bool $requireTime=false,bool $afterRecommendation=false):array
    {
        if(!$rows)return $this->result('empty');$matches=[];
        foreach($rows as$r){
            if(!is_array($r)||(!is_int($r['id']??null)&&!is_string($r['id']??null)))continue;$id=(string)$r['id'];
            if(!preg_match('/^[0-9]{1,10}$/D',$id)||$id==='8888'||!is_string($r['away']??null)||!is_string($r['home']??null)||mb_strlen($r['away'])>150||mb_strlen($r['home'])>150)continue;
            if(JbotTeam::key($r['away'])===''||JbotTeam::key($r['home'])===''||JbotTeam::key($r['away'])!==JbotTeam::key($f->away_team??'')||JbotTeam::key($r['home'])!==JbotTeam::key($f->home_team??''))continue;
            $time=is_string($r['time']??null)?mb_substr($r['time'],0,80):null;$parsed=null;
            if($time!==null&&trim($time)!==''){
                try{$parsed=CarbonImmutable::parse($time,'Asia/Taipei');}catch(\Throwable $e){}
            }
            if($requireTime&&!$parsed)continue;
            // With no local kickoff, only consider later games in the returned odds feed.
            if ($afterRecommendation) {
                // A time without a date would implicitly use the server's current day.
                $parts = date_parse($time);
                if (!$parsed || !$parts['year'] || !$parts['month'] || !$parts['day'] || $parts['warning_count']
                    || $parsed->lte($start)) continue;
            } elseif ($parsed && abs($parsed->timestamp - $start->timestamp) > max(0, (int) config('ppb_schedule.jbot_match_window_minutes', 15)) * 60) {
                continue;
            }
            $matches[]=['id'=>$id,'jbot_sport'=>$sport,'time'=>$time,'away'=>$r['away'],'home'=>$r['home']];
        }
        return count($matches)===1?$this->result('ok',$matches[0],$current):$this->result($matches?'ambiguous':'no_match');
    }
}
