<?php
namespace Tests\Feature;
use App\Services\Ppb\Schedule\JbotSuggester;
use Illuminate\Support\Facades\{DB,Http,Cache};
use Tests\Support\ScheduleSyncFixture;
use Tests\TestCase;
class JbotSuggestionTest extends TestCase
{
    use ScheduleSyncFixture;
    private string $secret;
    private function setupJbot():void{$this->scheduleDatabase();$this->fixture();$this->secret=bin2hex(random_bytes(24));config(['ppb_schedule.jbot_enabled'=>true,'ppb_schedule.jbot_token'=>$this->secret]);}
    private function match(array $more=[]):array{return $more+['id'=>'300','time'=>'2026-12-10 12:00:00','away'=>'測試客','home'=>'測試主','league'=>'美國職籃'];}
    private function suggest(int $id=1,string $current=''):array{return app(JbotSuggester::class)->suggest($id,$current);}
    public static function wrappers():array{return [['top'],['data'],['data.matches'],['matches'],['result']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('wrappers')]
    public function test_unique_match_supported_wrappers_header_and_readonly_endpoint(string $wrapper):void
    {
        $this->setupJbot();$this->staff();$rows=[$this->match()];$data=match($wrapper){'top'=>$rows,'data'=>['data'=>$rows],'data.matches'=>['data'=>['matches'=>$rows]],'matches'=>['matches'=>$rows],'result'=>['result'=>$rows]};Http::fake(['*'=>Http::response($data)]);$before=$this->snapshot();$games=DB::table('ppb_games')->get()->toJson();
        $r=$this->getJson('https://v2.csdatw.xyz/admin/games/jbot-suggestion?fixture_id=1&current=123')->assertOk()->assertJsonPath('status','ok')->assertJsonPath('suggestion.id','300')->assertJsonPath('replaces',true);self::assertStringContainsString('no-store',$r->headers->get('Cache-Control'));self::assertStringNotContainsString($this->secret,$r->getContent());self::assertSame($before,$this->snapshot());self::assertSame($games,DB::table('ppb_games')->get()->toJson());Http::assertSent(fn($r)=>$r->hasHeader('X-JBot-Token',$this->secret)&&!str_contains($r->url(),$this->secret)&&str_contains($r->url(),'sport=NBA')&&str_contains($r->url(),'date=2026-12-10'));
        self::assertSame('ok',$this->suggest()['status']);Http::assertSentCount(1);
    }
    public static function results():array{return [['empty','empty'],['double','ambiguous'],['16min','no_match'],['14min','ok'],['swapped','no_match'],['placeholder','no_match'],['not_number','no_match'],['missing_time','ok'],['bad_time','ok'],['nfkc','ok'],['iso_far','no_match']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('results')]
    public function test_matching_never_guesses_between_multiple_candidates(string $case,string $status):void
    {
        $this->setupJbot();$row=$this->match();$rows=[$row];switch($case){case 'empty':$rows=[];break;case 'double':$rows=[$row,$this->match(['id'=>'301'])];break;case '16min':$rows=[$this->match(['time'=>'2026-12-10 12:16:00'])];break;case '14min':$rows=[$this->match(['time'=>'2026-12-10 12:14:00'])];break;case 'swapped':$rows=[$this->match(['home'=>'測試客','away'=>'測試主'])];break;case 'placeholder':$rows=[$this->match(['id'=>'8888'])];break;case 'not_number':$rows=[$this->match(['id'=>'private'])];break;case 'missing_time':unset($rows[0]['time']);break;case 'bad_time':$rows[0]['time']='unknown';break;case 'nfkc':$rows[0]['away']='　測 試－客　';break;case 'iso_far':$rows[0]['time']='2026-12-11T12:00:00+08:00';break;}
        Http::fake(['*'=>Http::response(['data'=>$rows])]);self::assertSame($status,$this->suggest()['status']);Http::assertSentCount(1);
    }
    public function test_disabled_missing_token_unmapped_and_missing_fixture_make_no_http_requests():void
    {
        $this->setupJbot();config(['ppb_schedule.jbot_enabled'=>false]);self::assertSame('disabled',$this->suggest()['status']);config(['ppb_schedule.jbot_enabled'=>true,'ppb_schedule.jbot_token'=>'']);self::assertSame('disabled',$this->suggest()['status']);config(['ppb_schedule.jbot_token'=>$this->secret]);self::assertSame('no_fixture',$this->suggest(99)['status']);DB::table('ppb_sport_fixtures')->where('id',1)->update(['league'=>'unknown','sport'=>'unknown']);self::assertSame('unmapped_sport',$this->suggest()['status']);Http::assertNothingSent();
    }
    public function test_global_min_interval_and_date_sport_keys_prevent_duplicate_id_cross_matching():void
    {
        $this->setupJbot();$this->fixture(2,['starts_at'=>'2026-12-11 04:00:00']);Http::fake(fn($r)=>Http::response(['data'=>[str_contains($r->url(),'2026-12-11')?$this->match(['away'=>'Other','time'=>'2026-12-11 12:00:00']):$this->match()]]));self::assertSame('ok',$this->suggest()['status']);\Illuminate\Support\Sleep::fake(true,true);self::assertSame('no_match',$this->suggest(2)['status']);self::assertSame('ok',$this->suggest()['status']);Http::assertSentCount(2);
    }
    public function test_429_backoff_blocks_retries_for_three_hundred_seconds():void
    {
        $this->setupJbot();Http::fake(['*'=>Http::response([],429)]);self::assertSame('rate_limited',$this->suggest()['status']);$this->travel(299)->seconds();self::assertSame('rate_limited',$this->suggest()['status']);Http::assertSentCount(1);$this->travel(2)->seconds();self::assertSame('rate_limited',$this->suggest()['status']);Http::assertSentCount(2);
    }
    public static function errors():array{return [[500,'private response'],[200,'not-json'],[200,'{"wrong":true}'],[200,'{}'],[200,'{"data":{}}']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('errors')]
    public function test_errors_are_generic_and_cached_thirty_seconds(int $status,string $body):void
    {
        $this->setupJbot();Http::fake(['*'=>Http::response($body,$status)]);$r=$this->suggest();self::assertSame('error',$r['status']);self::assertStringNotContainsString($this->secret,json_encode($r));self::assertStringNotContainsString($body,json_encode($r));self::assertSame('error',$this->suggest()['status']);Http::assertSentCount(1);
    }
    public function test_early_morning_fallback_obeys_global_limit_and_then_uses_previous_date():void
    {
        $this->setupJbot();DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>'2026-12-09 18:00:00']);Http::fake(fn($r)=>Http::response(['data'=>str_contains($r->url(),'date=2026-12-09')?[$this->match(['time'=>'2026-12-10 02:00:00'])]:[]]));\Illuminate\Support\Sleep::fake(true,true);self::assertSame('ok',$this->suggest()['status']);Http::assertSentCount(2);
    }
    public function test_aliases_are_applied_after_normalization_and_lock_contention_waits_for_release():void
    {
        $this->setupJbot();$key='ppb:jbot:v1:NBA:2026-12-10';$lock=Cache::lock($key.':lock',20);$lock->get();\Illuminate\Support\Sleep::fake(true,true);\Illuminate\Support\Sleep::whenFakingSleep(fn()=> $lock->release());config(['ppb_schedule.jbot_team_aliases'=>['Other Alias'=>'測試客']]);Http::fake(['*'=>Http::response(['data'=>[$this->match(['away'=>'Ｏｔｈｅｒ Alias'])]])]);self::assertSame('ok',$this->suggest()['status']);Http::assertSentCount(1);
    }
    public function test_cache_and_global_interval_cannot_be_configured_below_minimum():void
    {
        $this->setupJbot();config(['ppb_schedule.jbot_cache_seconds'=>1,'ppb_schedule.jbot_min_interval_seconds'=>1]);$this->fixture(2,['starts_at'=>'2026-12-11 04:00:00']);Http::fake(['*'=>Http::response(['data'=>[$this->match()]])]);self::assertSame('ok',$this->suggest()['status']);$this->travel(2)->seconds();$this->travel(597)->seconds();self::assertSame('ok',$this->suggest()['status']);Http::assertSentCount(1);$this->travel(2)->seconds();self::assertSame('ok',$this->suggest()['status']);Http::assertSentCount(2);
    }
    public function test_timeout_is_sanitized_and_not_retried():void
    {
        $this->setupJbot();Http::fake(function(){throw new \Illuminate\Http\Client\ConnectionException('private upstream diagnostic');});$r=$this->suggest();self::assertSame('error',$r['status']);self::assertStringNotContainsString('private upstream diagnostic',json_encode($r));self::assertSame('error',$this->suggest()['status']);
    }


    public function test_cold_early_game_waits_for_previous_day_without_resetting_shared_quota(): void
    {
        $this->setupJbot();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-10 01:30','Asia/Taipei'));
        DB::table('ppb_sport_fixtures')->update(['starts_at'=>now('UTC')]);
        $times = [];
        Http::fake(function ($request) use (&$times) {
            $times[$request['date']] = now()->timestamp;
            return Http::response(count($times) === 1 ? [] : [$this->match(['time'=>'2026-12-10 01:30:00'])]);
        });
        \Illuminate\Support\Sleep::fake(true,true);
        try {
            self::assertSame('ok',$this->suggest()['status']);
            self::assertSame(['2026-12-10','2026-12-09'], array_keys($times));
            self::assertSame(\App\Services\Ppb\JbotPlan::interval(),max($times)-min($times));
            self::assertSame(2,Cache::get('ppb:jbot:daily:2026-12-10'));
        } finally {
            \Illuminate\Support\Sleep::fake(false);
        }
    }

    public function test_throttling_log_separates_real_request_from_cached_error_without_credentials(): void
    {
        $this->setupJbot();
        \Illuminate\Support\Facades\Log::spy();
        Http::fake(['*' => Http::response([
            'message' => 'Rate limited '.$this->secret, 'user' => ['day_used' => 91, 'day_limit' => 300],
        ], 429, ['Retry-After' => '600'])]);
        self::assertSame('rate_limited', $this->suggest()['status']);
        self::assertSame('rate_limited', $this->suggest()['status']);
        $this->travel(301)->seconds();
        self::assertSame('rate_limited', $this->suggest()['status']);
        Http::assertSentCount(1);
        foreach (['http', 'cached_failure', 'backoff'] as $origin) {
            \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with('ppb.jbot', \Mockery::on(function ($log) use ($origin) {
                return $log['origin'] === $origin && !str_contains(json_encode($log), $this->secret)
                    && $log['sport'] === 'NBA' && $log['date'] === '2026-12-10'
                    && ($origin !== 'http' || ($log['http'] === 429 && $log['day_used'] === 91
                        && $log['retry_after'] === 600 && str_contains($log['message'], 'Rate limited')));
            }))->once();
        }
    }
}
