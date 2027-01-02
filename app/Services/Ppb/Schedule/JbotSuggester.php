<?php
namespace App\Services\Ppb\Schedule;
use App\Models\PpbGame;
use App\Services\Ppb\Fixtures\{FixtureIdentity,FixtureImport};
use App\Services\Ppb\{GameMatchup,JbotHttp};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Cache,DB};
class JbotSuggester
{
    private ?int $refreshSeconds = null;
    private const URL='https://api.sportsbot.tech/v2/odds';
    private const CODES=['NBA','MLB','CPB','NPB','KBO','FTB','ICE','TNS','VLB','BSK','BSE','BAD','TBT','LOL','CST'];
    private function result(string $status,?array $suggestion=null,string $current=''):array
    {
        $messages=['deferred'=>'等待下次排程查詢','disabled'=>'建議功能尚未啟用','unmapped_sport'=>'此球種尚未設定對照','no_fixture'=>'找不到賽程','empty'=>'目前尚無開盤資料','ambiguous'=>'找到多場相符賽事，請人工確認','no_match'=>'沒有相符的賽事','busy'=>'請稍後再試','rate_limited'=>'查詢暫時受限，請稍後再試','daily_limit'=>'今日 JBOT 查詢次數已達上限','error'=>'暫時無法取得建議編號','ok'=>'請核對隊名與時間後再套用'];
        return ['status'=>$status,'message'=>$messages[$status],'suggestion'=>$suggestion,'replaces'=>$suggestion!==null&&$current!==''&&$current!==$suggestion['id']];
    }
    private function enabled(): bool
    {
        $token = config('ppb_schedule.jbot_token');
        return config('ppb_schedule.jbot_enabled') && is_string($token) && $token !== '';
    }

    public function suggest(int $fixtureId,string $current='',bool $requireTime=false,?CarbonImmutable $startOverride=null):array
    {
        if (!$this->enabled()) return $this->result('disabled');
        $f=DB::table('ppb_sport_fixtures')->where('id',$fixtureId)->first();if(!$f||(!$f->starts_at&&!$startOverride))return $this->result('no_fixture');
        try { $start = $startOverride ?? CarbonImmutable::parse($f->starts_at, 'UTC'); }
        catch (\Throwable $e) { return $this->result('error'); }
        return $this->lookup($f, $start, $current, $requireTime);
    }

    public function suggestManual(PpbGame $game, ?CarbonImmutable $start): array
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
        return $this->lookup($matchup, $reference, '', true, afterRecommendation: $start === null);
    }

    private function lookup(object $f, CarbonImmutable $reference, string $current, bool $requireTime, bool $afterRecommendation = false): array
    {
        $sport=config('ppb_schedule.jbot_sport_map.leagues',[])[$f->league??'']??config('ppb_schedule.jbot_sport_map.sports',[])[$f->sport]??null;
        if(!in_array($sport,self::CODES,true))return $this->result('unmapped_sport');
        try{
            $start=$reference->tz('Asia/Taipei');$date=$start->format('Y-m-d');
            $response=$this->query($sport,$date);if($response['status']!=='data'&&$response['status']!=='empty')return $this->result($response['status']);
            $matched=$this->match($response['rows'],$f,$start,$sport,$current,$requireTime,$afterRecommendation);
            if ($afterRecommendation) return $matched;
            if(in_array($matched['status'],['empty','no_match'],true)&&$start->hour<6){
                $response=$this->query($sport,$start->subDay()->format('Y-m-d'));if(!in_array($response['status'],['data','empty'],true))return $this->result($response['status']);
                return $this->match($response['rows'],$f,$start,$sport,$current,$requireTime);
            }
            return $matched;
        }catch(\Throwable $e){return $this->result('error');}
    }

    public function forBackfill(CarbonImmutable $start, ?CarbonImmutable $recommended): void
    {
        $now = CarbonImmutable::now();
        $seconds = $start->timestamp - $now->timestamp;
        if ($recommended && $recommended->gte($now->subMinutes(30))) {
            $seconds = min($seconds, $recommended->timestamp - $now->timestamp);
        }
        $this->refreshSeconds = match (true) {
            $seconds <= 3 * 3600 => 0,
            $seconds <= 12 * 3600 => 3600,
            default => 3 * 3600,
        };
    }

    /** One shared close-odds response per sport/date, including fixtures without a game. */
    public function reportOdds(string $sport, string $date): array
    {
        if (! in_array($sport, self::CODES, true)) {
            return ['status' => 'unmapped_sport'];
        }
        if (! $this->enabled()) {
            return ['status' => 'disabled'];
        }

        return $this->query($sport, $date, true);
    }

    private function query(string $sport, string $date, bool $report = false): array
    {
        $key = 'ppb:jbot:v1:'.$sport.':'.$date;
        $client = new JbotHttp(! $report && $this->refreshSeconds === null ? 'suggestion' : 'ppb:backfill-lottery-numbers', $sport, $date, true);
        try {
            return Cache::lock($key.':lock', 180)->block(120, function () use ($client, $key, $sport, $date, $report) {
                $cached = Cache::get($key);
                if (is_array($cached)) {
                    if (in_array($cached['status'], ['error', 'rate_limited'], true)) {
                        $client->record('cached_failure', ['error' => $cached['status']]);
                    }
                    return $cached;
                }
                $today = CarbonImmutable::today('Asia/Taipei');
                $daily = $key.':csda:'.$today->toDateString();
                if ($report) {
                    $rows = Cache::get("ppb:substitute:odds:$sport:$date");
                    if (is_array($rows) && $rows) {
                        return ['status' => 'data', 'rows' => $rows];
                    }
                    if (Cache::has($daily)) {
                        return Cache::get($key.':stale') ?? ['status' => 'deferred'];
                    }
                }
                // Cooldown is not a stale odds feed. Re-evaluate urgency for each individual game.
                if ($this->refreshSeconds && Cache::get($key.':checked', 0) + $this->refreshSeconds > now()->timestamp) {
                    $client->record('deferred', ['error' => 'scheduled cooldown']);
                    return ['status' => 'deferred'];
                }
                if (config('ppb_schedule.jbot_base_url') !== self::URL) return ['status' => 'error'];
                $result = $client->fetch(close: true);
                if (isset($result['http']) || in_array($result['error'] ?? null, ['JBOT timeout', 'JBOT network'], true)) {
                    Cache::put($daily, true, $today->addDay());
                }
                if (isset($result['error'])) {
                    switch ($result['error']) {
                        case 'JBOT daily cap': return Cache::get($key.':stale') ?? ['status' => 'daily_limit'];
                        case 'JBOT backoff': return ['status' => 'rate_limited'];
                        case 'JBOT lock busy': return ['status' => 'busy'];
                    }
                    $limited = ($result['http'] ?? null) === 429;
                    $out = ['status' => $limited ? 'rate_limited' : 'error'];
                    $ttl = $limited ? 300 : 30;
                } else {
                    $rows = $result['rows'];
                    if (!$report && $this->refreshSeconds!==null) FixtureImport::observe($sport,$date,$rows,true);
                    $out = ['status' => $rows ? 'data' : 'empty', 'rows' => $rows];
                    $ttl = $rows ? max(600, (int) config('ppb_schedule.jbot_cache_seconds', 600)) : 60;
                    if ($rows) Cache::put($key.':stale', $out, max(1200, $ttl * 2));
                }
                Cache::put($key, $out, $ttl);
                Cache::put($key.':checked', now()->timestamp, 10800);
                return $out;
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return ['status' => 'busy'];
        }
    }

    private function match(array $rows,object $f,CarbonImmutable $start,string $sport,string $current,bool $requireTime=false,bool $afterRecommendation=false):array
    {
        if(!$rows)return $this->result('empty');$matches=[];
        $identity=app(FixtureIdentity::class);
        foreach($rows as$r){
            if(!is_array($r)||(!is_int($r['id']??null)&&!is_string($r['id']??null)))continue;$id=(string)$r['id'];
            if(!preg_match('/^[0-9]{1,10}$/D',$id)||$id==='8888'||!is_string($r['away']??null)||!is_string($r['home']??null)||mb_strlen($r['away'])>150||mb_strlen($r['home'])>150)continue;
            $exact=JbotTeam::key($r['away'])===JbotTeam::key($f->away_team??'') && JbotTeam::key($r['home'])===JbotTeam::key($f->home_team??'');
            if (!$exact && ($afterRecommendation || ($r['league']??null)!==$f->league || !($kickoff=FixtureIdentity::kickoff($r['time']??null,$start->toDateString()))
                || !$identity->matches(['sport'=>$sport,'league'=>$f->league,'away'=>$f->away_team,'home'=>$f->home_team,'start'=>$start->utc()->toDateTimeString()],
                    ['sport'=>$sport,'start'=>$kickoff]+$r))) continue;
            if (JbotTeam::key($r['away'])===''||JbotTeam::key($r['home'])==='') continue;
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
