<?php
namespace Tests\Feature;
use App\Services\Ppb\Schedule\JbotSuggester;
use Illuminate\Support\Facades\{Cache,DB,Http};
use Tests\Support\ScheduleSyncFixture;
use Tests\TestCase;
class JbotCodesAndDailyCapTest extends TestCase
{
    use ScheduleSyncFixture;
    private function setupJbot():void
    {
        $this->scheduleDatabase();$this->fixture();config(['ppb_schedule.jbot_enabled'=>true,'ppb_schedule.jbot_token'=>bin2hex(random_bytes(24))]);
    }
    private function response():array{return ['data'=>[['id'=>'300','time'=>'2026-12-10 12:00:00','away'=>'測試客','home'=>'測試主']]];}
    private function suggest(int $id=1):array{return app(JbotSuggester::class)->suggest($id);}
    private function key():string{return 'ppb:jbot:daily:'.now('Asia/Taipei')->format('Y-m-d');}
    public static function mappings():array{return [
        ['籃球','美國職籃','NBA'],['籃球','韓國職籃','BSK'],['籃球','國家籃球聯賽(澳洲)','BSK'],['籃球','世界盃資格賽歐洲區','BSK'],
        ['棒球','美國職棒','MLB'],['棒球','美國大聯盟','MLB'],['棒球','中華職棒','CPB'],['棒球','日本職棒','NPB'],['棒球','韓國職棒','KBO'],
        ['足球','英格蘭超級聯賽','FTB'],['冰球','美國冰球聯盟','ICE'],['網球','哥本哈根挑戰賽','TNS'],['排球','南韓男排','VLB'],['羽球','年終賽男單','BAD'],['桌球','任意','TBT'],['電競','英雄聯盟','LOL'],['電競','絕對武力','CST'],
    ];}
    #[\PHPUnit\Framework\Attributes\DataProvider('mappings')]
    public function test_official_league_then_sport_mapping_is_sent_as_the_exact_api_code(string $sport,string $league,string $code):void
    {
        $this->setupJbot();DB::table('ppb_sport_fixtures')->where('id',1)->update(['sport'=>$sport,'league'=>$league]);Http::fake(['*'=>Http::response($this->response())]);self::assertSame('ok',$this->suggest()['status']);Http::assertSent(fn($r)=>str_contains($r->url(),'sport='.$code.'&'));Http::assertSentCount(1);self::assertSame(1,Cache::get($this->key()));
    }
    public static function unmapped():array{return [['綜合格鬥','UFC數字賽'],['美式足球','國家美式足球聯盟'],['電競','世界大賽(BO5)'],['電競','任意未列 league'],['電競','英雄聯盟世界賽'],['電競','英雄聯盟 '],['籃 球','美國職籃 季後賽']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('unmapped')]
    public function test_unmapped_and_nonexact_names_never_make_http_requests_or_consume_quota(string $sport,string $league):void
    {
        $this->setupJbot();DB::table('ppb_sport_fixtures')->where('id',1)->update(['sport'=>$sport,'league'=>$league]);self::assertSame('unmapped_sport',$this->suggest()['status']);Http::assertNothingSent();self::assertNull(Cache::get($this->key()));
    }
    public function test_mapping_values_are_exactly_the_fifteen_documented_codes_and_default_is_disabled():void
    {
        $this->scheduleDatabase();$c=require config_path('ppb_schedule.php');$codes=(new \ReflectionClass(JbotSuggester::class))->getConstant('CODES');$expected=['NBA','MLB','CPB','NPB','KBO','FTB','ICE','TNS','VLB','BSK','BSE','BAD','TBT','LOL','CST'];self::assertSame($expected,$codes);$mapped=array_values(array_unique(array_merge(array_values($c['jbot_sport_map']['leagues']),array_values($c['jbot_sport_map']['sports']))));sort($mapped);sort($codes);self::assertSame($codes,$mapped);self::assertFalse($c['jbot_enabled']);self::assertSame(300,\App\Services\Ppb\JbotPlan::DAILY_LIMIT);
    }
    public function test_cap_prevents_a_new_http_call_even_when_within_the_global_interval():void
    {
        $this->setupJbot();$this->fixture(2,['starts_at'=>'2026-12-11 04:00:00']);Cache::put($this->key(),299,172800);Http::fake(['*'=>Http::response($this->response())]);self::assertSame('ok',$this->suggest()['status']);$r=$this->suggest(2);self::assertSame('daily_limit',$r['status']);self::assertSame('今日 JBOT 查詢次數已達上限',$r['message']);self::assertNull($r['suggestion']);self::assertSame(300,Cache::get($this->key()));Http::assertSentCount(1);
    }
    public function test_fresh_and_stale_cache_do_not_consume_additional_quota_at_the_cap():void
    {
        $this->setupJbot();Cache::put($this->key(),299,172800);Http::fake(['*'=>Http::response($this->response())]);self::assertSame('ok',$this->suggest()['status']);self::assertSame('ok',$this->suggest()['status']);$this->travel(601)->seconds();self::assertSame('ok',$this->suggest()['status']);self::assertSame(300,Cache::get($this->key()));Http::assertSentCount(1);
    }
    public function test_taipei_midnight_changes_the_counter_but_keeps_the_previous_day_for_two_days():void
    {
        $this->setupJbot();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-10 15:59:50','UTC'));$old=$this->key();Http::fake(['*'=>Http::response($this->response())]);self::assertSame('ok',$this->suggest()['status']);$this->travel(11)->seconds();Cache::forget('ppb:jbot:v1:NBA:2026-12-10');self::assertNotSame($old,$this->key());self::assertSame('ok',$this->suggest()['status']);self::assertSame(1,Cache::get($old));self::assertSame(1,Cache::get($this->key()));Http::assertSentCount(2);$this->travel(172790)->seconds();self::assertNull(Cache::get($old));
    }
    public function test_numeric_upstream_usage_includes_the_legacy_consumption_and_never_decreases():void
    {
        $this->setupJbot();$this->fixture(2,['starts_at'=>'2026-12-11 04:00:00']);Http::fake(['*'=>Http::response($this->response()+['user'=>['day_used'=>'300','day_limit'=>'300']])]);self::assertSame('ok',$this->suggest()['status']);self::assertSame(300,Cache::get($this->key()));$this->travel(5)->seconds();self::assertSame('daily_limit',$this->suggest(2)['status']);Http::assertSentCount(1);
    }
    public static function usage():array{return [[0,300,1],['bad',300,1],[null,300,1],[2,'bad',1],[2,300,2],[1.1,300,2]];}
    #[\PHPUnit\Framework\Attributes\DataProvider('usage')]
    public function test_invalid_usage_is_ignored_and_valid_usage_only_increases_the_counter($used,$limit,int $expected):void
    {
        $this->setupJbot();Http::fake(['*'=>Http::response($this->response()+['user'=>['day_used'=>$used,'day_limit'=>$limit]])]);self::assertSame('ok',$this->suggest()['status']);self::assertSame($expected,Cache::get($this->key()));Http::assertSentCount(1);
    }
    public function test_cap_configuration_cannot_exceed_three_hundred():void
    {
        $this->setupJbot();$this->fixture(2,['starts_at'=>'2026-12-11 04:00:00']);config(['ppb_schedule.jbot_daily_call_cap'=>999]);Cache::put($this->key(),299,172800);Http::fake(['*'=>Http::response($this->response())]);self::assertSame('ok',$this->suggest()['status']);self::assertSame(300,Cache::get($this->key()));self::assertSame('daily_limit',$this->suggest(2)['status']);Http::assertSentCount(1);
    }
    public function test_disabled_and_backoff_do_not_increment_and_lock_waits():void
    {
        $this->setupJbot();config(['ppb_schedule.jbot_enabled'=>false]);self::assertSame('disabled',$this->suggest()['status']);config(['ppb_schedule.jbot_enabled'=>true]);Cache::put('ppb:jbot:backoff',true,300);self::assertSame('rate_limited',$this->suggest()['status']);Cache::forget('ppb:jbot:backoff');$lock=Cache::lock('ppb:jbot:quota-lock',15);$lock->get();
        self::assertNull(Cache::get($this->key()));Http::assertNothingSent();
        \Illuminate\Support\Sleep::fake(true,true);
        \Illuminate\Support\Sleep::whenFakingSleep(fn()=> $lock->release());
        Http::fake(['*'=>Http::response($this->response())]);
        self::assertSame('ok',$this->suggest()['status']);
        Http::assertSentCount(1);
    }
    public function test_inflight_call_holds_the_quota_lock_and_response_usage_stays_on_request_date():void
    {
        $this->setupJbot();$this->fixture(2,['starts_at'=>'2026-12-11 04:00:00']);$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-10 15:59:59','UTC'));$old=$this->key();Http::fake(function(){self::assertFalse(Cache::lock('ppb:jbot:quota-lock',15)->get());$this->travel(2)->seconds();return Http::response($this->response()+['user'=>['day_used'=>90,'day_limit'=>300]]);});self::assertSame('ok',$this->suggest()['status']);self::assertSame(90,Cache::get($old));self::assertNull(Cache::get($this->key()));Http::assertSentCount(1);
    }
    public function test_http_errors_count_as_attempts_and_do_not_allow_over_budget_retries():void
    {
        $this->setupJbot();Cache::put($this->key(),299,172800);Http::fake(['*'=>Http::response([],500)]);self::assertSame('error',$this->suggest()['status']);$this->travel(31)->seconds();self::assertSame('daily_limit',$this->suggest()['status']);self::assertSame(300,Cache::get($this->key()));Http::assertSentCount(1);
    }
    public function test_removing_only_response_caches_does_not_reset_daily_consumption():void
    {
        $this->setupJbot();Cache::put($this->key(),299,172800);Http::fake(['*'=>Http::response($this->response())]);self::assertSame('ok',$this->suggest()['status']);Cache::forget('ppb:jbot:v1:NBA:2026-12-10');Cache::forget('ppb:jbot:v1:NBA:2026-12-10:stale');self::assertSame('daily_limit',$this->suggest()['status']);self::assertSame(300,Cache::get($this->key()));Http::assertSentCount(1);
    }

    public static function intervals(): array { return [[1,8],[9,9],[60,9]]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('intervals')]
    public function test_preview_and_suggestions_share_interval_and_paid_quota(int $configured, int $seconds): void
    {
        $this->setupJbot();
        config(['ppb_schedule.jbot_min_interval_seconds'=>$configured,'ppb_schedule.jbot_daily_call_cap'=>250]);
        Cache::put($this->key(),298);
        \Illuminate\Support\Sleep::fake(true,true);
        $times = [];
        Http::fake(function () use (&$times) {
            $times[] = now()->timestamp;
            $this->travel(4)->seconds();
            return Http::response($this->response());
        });
        $client = app(\App\Services\Ppb\Judging\JbotScoresClient::class);
        self::assertSame(299,$client->fetch('NBA','2026-12-09',preview:true)['used']);
        self::assertSame('ok',$this->suggest()['status']);
        self::assertSame(4 + $seconds, $times[1] - $times[0]);
        self::assertSame('JBOT daily cap',$client->fetch('NBA','2026-12-09',preview:true)['error']);
        Http::assertSentCount(2);
    }
}
