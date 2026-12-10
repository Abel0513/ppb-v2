<?php
namespace Tests\Feature;
use App\Services\Ppb\Schedule\{OfficialScheduleFeed,FixtureIdentity,ScheduleSyncException};
use Illuminate\Support\Facades\Http;
use Tests\Support\ScheduleSyncFixture;
use Tests\TestCase;
class OfficialScheduleFeedTest extends TestCase
{
    use ScheduleSyncFixture;
    public function test_feed_is_validated_deduplicated_sorted_and_taipei_wall_clock_converts_to_utc():void
    {
        $this->scheduleDatabase();$raw=$this->feed([$this->row(),$this->row(),$this->row('2026-12-09 13:00:00')]);$raw['list'][0]['sn']="\u{00a0}籃球　";
        Http::fake([OfficialScheduleFeed::URL.'*'=>Http::response($raw)]);$snapshot=app(OfficialScheduleFeed::class)->fetch();self::assertCount(1,$snapshot['rows']);self::assertSame('籃球',$snapshot['rows'][0]['sport']);self::assertSame('2026-12-10 04:00:00',FixtureIdentity::columns($snapshot['rows'][0])['starts_at']);
        Http::assertSent(fn($r)=>str_starts_with($r->url(),OfficialScheduleFeed::URL.'?')&&$r->hasHeader('Cache-Control','no-cache')&&$r->hasHeader('Pragma','no-cache'));Http::assertSentCount(1);
        self::assertSame($snapshot['fingerprint'],app(OfficialScheduleFeed::class)->validate($raw)['fingerprint']);
    }
    public static function invalidCases():array{return array_map(fn($s)=>[$s],['udt_missing','udt_old','udt_future','udt_string','empty','too_many','missing','kdt_string','kdt_fraction','kdt_low','kdt_high','html','control','blank','long_sport','long_league','future_day','all_past','not_list']);}
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCases')]
    public function test_invalid_snapshot_rejects_every_row_without_writes(string $case):void
    {
        $this->scheduleDatabase();$raw=$this->feed();
        switch($case){
            case 'udt_missing':unset($raw['udt']);break;case 'udt_old':$raw['udt']-=172800001;break;case 'udt_future':$raw['udt']+=300001;break;case 'udt_string':$raw['udt']=(string)$raw['udt'];break;
            case 'empty':$raw['list']=[];break;case 'too_many':$raw['list']=array_fill(0,5001,$raw['list'][0]);break;case 'missing':unset($raw['list'][0]['atn']);break;
            case 'kdt_string':$raw['list'][0]['kdt']=(string)$raw['list'][0]['kdt'];break;case 'kdt_fraction':$raw['list'][0]['kdt']++;break;case 'kdt_low':$raw['list'][0]['kdt']=999999999000;break;case 'kdt_high':$raw['list'][0]['kdt']=4102444801000;break;
            case 'html':$raw['list'][0]['htn']='<private>';break;case 'control':$raw['list'][0]['htn']="A\nB";break;case 'blank':$raw['list'][0]['sn']='　';break;case 'long_sport':$raw['list'][0]['sn']=str_repeat('文',21);break;case 'long_league':$raw['list'][0]['ln']=str_repeat('文',51);break;
            case 'future_day':$raw=$this->feed([$this->row('2027-01-11 12:00:00')]);break;case 'all_past':$raw=$this->feed([$this->row('2026-12-09 12:00:00')]);break;case 'not_list':$raw['list']=['wrong'=>$raw['list'][0]];break;
        }
        try{app(OfficialScheduleFeed::class)->validate($raw);self::fail('Invalid feed accepted');}catch(ScheduleSyncException $e){self::assertMatchesRegularExpression('/^OFFICIAL_[A-Z_]+$/',$e->getMessage());}self::assertSame(0,\Illuminate\Support\Facades\DB::table('ppb_sport_fixtures')->count());Http::assertNothingSent();
    }
    public static function badHttp():array{return [[502,'{}'],[200,'not JSON'],[302,'{}']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('badHttp')]
    public function test_http_failures_are_sanitized_and_not_retried(int $code,string $body):void
    {
        $this->scheduleDatabase();Http::fake(['*'=>Http::response($body,$code)]);try{app(OfficialScheduleFeed::class)->fetch();self::fail('Invalid HTTP accepted');}catch(ScheduleSyncException $e){self::assertStringNotContainsString($body,$e->getMessage());}Http::assertSentCount(1);
    }
    public function test_json_object_with_numeric_members_is_not_a_schedule_array():void
    {
        $this->scheduleDatabase();$feed=$this->feed();$feed['list']=(object)$feed['list'];Http::fake(['*'=>Http::response(json_encode($feed),200,['Content-Type'=>'application/json'])]);$this->expectException(ScheduleSyncException::class);$this->expectExceptionMessage('OFFICIAL_LIST_INVALID');app(OfficialScheduleFeed::class)->fetch();
    }

}
