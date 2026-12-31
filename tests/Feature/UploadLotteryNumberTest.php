<?php
namespace Tests\Feature;

use App\Models\PpbGame;
use App\Services\Ppb\Line\{LineOperations,LongNumberSwap};
use App\Services\Ppb\Schedule\UploadLotteryNumber;
use Illuminate\Support\Facades\{DB,Http,Cache,Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class UploadLotteryNumberTest extends TestCase
{
    use LineBusinessFixture;
    private function prepare():void
    {
        $this->businessDatabase();Cache::flush();
        \Illuminate\Support\Sleep::fake();
        Schema::table('ppb_games',function ($t) {
            $t->unsignedBigInteger('fixture_id')->nullable();
            $t->string('matchup_mode')->nullable();
            $t->string('league')->nullable();
            $t->string('sport')->nullable();
        });
        Schema::create('ppb_sport_fixtures',function($t){$t->id();$t->string('sport');$t->string('league');$t->string('away_team');$t->string('home_team');$t->dateTime('starts_at')->nullable();});
        DB::table('ppb_sport_fixtures')->insert(['id'=>1,'sport'=>'籃球','league'=>'美國職籃','away_team'=>'A','home_team'=>'H','starts_at'=>now('UTC')->addHours(2)]);
        DB::table('ppb_games')->where('id',1)->update(['fixture_id'=>1,'starts_at'=>now('UTC')->addHours(2),'notes'=>json_encode(['keep'=>'preserved'])]);
        config(['ppb_schedule.jbot_enabled'=>true,'ppb_schedule.jbot_token'=>'synthetic-test-only']);
    }
    private function match(array $more=[]):array{return $more+['id'=>'335','away'=>'A','home'=>'H','time'=>now('Asia/Taipei')->addHours(2)->toDateTimeString()];}
    private function save(string $path){return $path==='autosave'?$this->postJson('https://v2.csdatw.xyz/liff/upload/autosave',['revision_token'=>$this->token(3),'pick_id'=>3,'recommend_pick'=>'推薦','short_analysis'=>'正式稿']):$this->sendManuscript($path==='long'?1:3,$path==='long');}
    public static function paths():array{return [['short'],['long'],['autosave']];}
    #[DataProvider('paths')]
    public function test_d2_each_liff_and_workbench_path_fills_once_after_commit_without_changing_manuscript_or_slots(string $path):void
    {
        $this->prepare();$assignments=DB::table('ppb_assignments')->orderBy('id')->get()->toJson();
        Http::fake(function($r){self::assertSame(0,DB::transactionLevel());self::assertSame('submitted',DB::table('ppb_submissions')->where('id',$this->uploadId)->value('status'));return Http::response(['data'=>[$this->match()]]);});
        $this->uploadId=$path==='long'?1:3;
        $lookupCounts = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, function () use (&$lookupCounts) {
            $lookupCounts[] = Http::recorded()->count();
        });
        $response=$this->save($path)->assertOk();
        self::assertSame('335',PpbGame::find(1)->lotteryNumber());self::assertSame('preserved',json_decode(PpbGame::find(1)->notes,true)['keep']);
        self::assertSame($assignments,DB::table('ppb_assignments')->orderBy('id')->get()->toJson());
        if($path==='autosave')self::assertSame($this->token(3),$response->json('revision_token'));
        $this->save($path)->assertOk();Http::assertSentCount(1);
        self::assertSame([0, 1], $lookupCounts);
    }
    public function test_number_fill_accepts_a_parallel_autosave_without_writing_it_back(): void
    {
        $this->prepare();
        Http::fake(function () {
            DB::table('ppb_submissions')->where('id',3)->update(['analysis_text'=>'補號期間存稿','updated_at'=>now()]);
            return Http::response(['data'=>[$this->match()]]);
        });
        self::assertTrue(app(UploadLotteryNumber::class)->fill(1));
        self::assertSame('335', PpbGame::findOrFail(1)->lotteryNumber());
        $this->assertDatabaseHas('ppb_submissions',['id'=>3,'analysis_text'=>'補號期間存稿']);
        Http::assertSentCount(1);
    }

    private int $uploadId=3;
    public static function noFill():array{return [['none'],['many'],['other_team'],['outside'],['missing_time'],['invalid_time'],['timeout'],['http_error'],['quota'],['disabled'],['manual_number'],['missing_fixture'],['actual_time_differs']];}
    #[DataProvider('noFill')]
    public function test_d2_failures_ambiguity_and_missing_time_never_change_number_or_fail_upload(string $case):void
    {
        $this->prepare();
        if($case==='disabled')config(['ppb_schedule.jbot_enabled'=>false]);
        if($case==='quota')\Illuminate\Support\Facades\Cache::put('ppb:jbot:daily:'.now('Asia/Taipei')->toDateString(),300);
        if($case==='manual_number')DB::table('ppb_games')->where('id',1)->update(['notes'=>json_encode(['lottery_no'=>'123'])]);
        if($case==='missing_fixture')DB::table('ppb_games')->where('id',1)->update(['fixture_id'=>null]);
        if($case==='actual_time_differs')DB::table('ppb_games')->where('id',1)->update(['starts_at'=>now('UTC')->addHours(3)]);
        $attempts=0;Http::fake(function($r)use($case,&$attempts){$attempts++;
            if($case==='timeout')throw new \Illuminate\Http\Client\ConnectionException('synthetic timeout');
            $rows=match($case){'none'=>[], 'many'=>[$this->match(),$this->match(['id'=>'336'])], 'other_team'=>[$this->match(['home'=>'Other'])],
                'outside'=>[$this->match(['time'=>now('Asia/Taipei')->addHours(2)->addSeconds(901)->toDateTimeString()])],
                'missing_time'=>[$this->match(['time'=>null])], 'invalid_time'=>[$this->match(['time'=>'invalid'])],default=>[$this->match()]};
            return Http::response(['data'=>$rows],$case==='http_error'?500:200);
        });
        $this->save('short')->assertOk();self::assertSame('submitted',DB::table('ppb_submissions')->where('id',3)->value('status'));
        self::assertSame($case==='manual_number'?'123':null,PpbGame::find(1)->lotteryNumber());
        if (in_array($case, ['quota','disabled','manual_number','missing_fixture'])) {
            Http::assertNothingSent();
        } else {
            // At 01:00 Taipei a miss also checks the previous date, after the shared interval.
            self::assertSame(in_array($case, ['many','timeout','http_error']) ? 1 : 2, $attempts);
        }
    }
    public function test_d2_no_match_is_retried_on_later_upload_after_existing_empty_cache_expires():void
    {
        $this->prepare();Http::fakeSequence()->push(['data'=>[]])->push(['data'=>[]])->push(['data'=>[$this->match()]]);
        $this->save('short')->assertOk();self::assertNull(PpbGame::find(1)->lotteryNumber());
        $this->save('short')->assertOk();Http::assertSentCount(2);
        $this->travel(61)->seconds();$this->save('short')->assertOk();self::assertSame('335',PpbGame::find(1)->lotteryNumber());Http::assertSentCount(3);
    }
    public function test_d2_does_not_overwrite_a_manual_number_entered_during_http():void
    {
        $this->prepare();Http::fake(function(){DB::table('ppb_games')->where('id',1)->update(['notes'=>json_encode(['lottery_no'=>'999'])]);return Http::response(['data'=>[$this->match()]]);});
        $this->save('short')->assertOk();self::assertSame('999',PpbGame::find(1)->lotteryNumber());Http::assertSentCount(1);
    }
    public static function edges():array{return [[-900],[900]];}
    #[DataProvider('edges')]
    public function test_d2_fifteen_minute_edges_are_inclusive(int $seconds):void
    {
        $this->prepare();Http::fake(fn()=>Http::response(['data'=>[$this->match(['time'=>now('Asia/Taipei')->addHours(2)->addSeconds($seconds)->toDateTimeString()])]]));
        $this->save('short')->assertOk();self::assertSame('335',PpbGame::find(1)->lotteryNumber());
    }
    public function test_d2_published_long_uses_existing_placeholder_gate_and_swap_without_bypassing_it():void
    {
        $this->prepare();DB::table('ppb_publications')->insert(['game_id'=>1,'status'=>'published','verified_at'=>now(),'wp_site'=>'https://csdatw.com','wp_post_id'=>'123']);
        config(['ppb_line.long_number_swap_enabled'=>true]);
        Http::fake(fn()=>Http::response(['data'=>[$this->match()]]));
        $this->mock(LineOperations::class)->shouldReceive('canFillLotteryNumber')->once()->andReturn(true);
        $this->mock(LongNumberSwap::class)->shouldReceive('change')->once()->withArgs(fn($g,$n,$fields,$slots,$v)=>$g->id===1&&$n==='335'&&$g->lotteryNumber()===null&&strlen($v)===64)->andReturn(['status'=>'updated']);
        app(UploadLotteryNumber::class)->fill(1);Http::assertSentCount(1);
    }
    public function test_d2_unproven_published_long_remains_blocked_without_affecting_saved_manuscript():void
    {
        $this->prepare();DB::table('ppb_publications')->insert(['game_id'=>1,'status'=>'published','verified_at'=>now(),'wp_site'=>'https://csdatw.com','wp_post_id'=>'123']);
        config(['ppb_line.long_number_swap_enabled'=>true]);Http::fake(fn()=>Http::response(['data'=>[$this->match()]]));
        $this->mock(LongNumberSwap::class)->shouldNotReceive('change');
        $this->save('short')->assertOk();self::assertNull(PpbGame::find(1)->lotteryNumber());
    }
    public function test_autosave_after_fixture_start_still_uses_the_number_filler():void
    {
        $this->prepare();DB::table('ppb_games')->where('id',1)->update(['starts_at'=>null]);
        DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>now('UTC')]);
        Http::fake(fn()=>Http::response(['data'=>[$this->match(['time'=>now('Asia/Taipei')->toDateTimeString()])]]));
        $this->save('autosave')->assertOk();
        self::assertSame('335',PpbGame::find(1)->lotteryNumber());Http::assertSentCount(1);
    }
    public function test_d2_only_timestamp_qualified_matches_count_towards_uniqueness():void
    {
        $this->prepare();Http::fake(fn()=>Http::response(['data'=>[$this->match(),$this->match(['id'=>'336','time'=>null])]]));
        $this->save('short')->assertOk();self::assertSame('335',PpbGame::find(1)->lotteryNumber());Http::assertSentCount(1);
    }

    public function test_d2_matching_uses_the_actual_game_start_when_it_overrides_bound_fixture():void
    {
        $this->prepare();DB::table('ppb_games')->where('id',1)->update(['starts_at'=>now('UTC')->addHours(3)]);
        Http::fake(fn()=>Http::response(['data'=>[$this->match(['time'=>now('Asia/Taipei')->addHours(3)->toDateTimeString()])]]));
        $this->save('short')->assertOk();self::assertSame('335',PpbGame::find(1)->lotteryNumber());Http::assertSentCount(1);
    }

    public static function importedNumbers():array{return [[null,true],['',true],['  ',true],['8888',true],['1234',false],['188889',false]];}
    #[DataProvider('importedNumbers')]
    public function test_imported_placeholder_is_fillable_but_real_numbers_are_preserved(?string $number,bool $fillable):void
    {
        $this->prepare();DB::table('ppb_games')->where('id',1)->update(['notes'=>json_encode(['lottery_no'=>$number])]);
        Http::fake(fn()=>Http::response(['data'=>[$this->match()]]));
        $this->save('short')->assertOk();self::assertSame($fillable?'335':$number,PpbGame::find(1)->lotteryNumber());
        if($fillable)Http::assertSentCount(1);else Http::assertNothingSent();
    }
    public function test_manual_real_number_filled_while_querying_imported_8888_is_not_overwritten():void
    {
        $this->prepare();DB::table('ppb_games')->where('id',1)->update(['notes'=>json_encode(['lottery_no'=>'8888'])]);
        Http::fake(function(){DB::table('ppb_games')->where('id',1)->update(['notes'=>json_encode(['lottery_no'=>'1234'])]);return Http::response(['data'=>[$this->match()]]);});
        $this->save('short')->assertOk();self::assertSame('1234',PpbGame::find(1)->lotteryNumber());Http::assertSentCount(1);
    }


    private function manualGame(): array
    {
        $this->prepare();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-23 12:00:00', 'Asia/Taipei')->utc());
        DB::table('ppb_games')->where('id', 1)->update([
            'fixture_id'=>null, 'matchup_mode'=>'manual', 'league'=>'美國職籃', 'sport'=>'other',
            'away_team'=>'多倫多暴龍', 'home_team'=>'曼斐斯灰熊', 'starts_at'=>null,
            'matchup_text'=>'美國職籃 多倫多暴龍@曼斐斯灰熊', 'recommended_at'=>now('UTC')->addHours(4),
        ]);
        return ['id'=>'364', 'away'=>'多倫多暴龍', 'home'=>'曼斐斯灰熊', 'time'=>'2026-12-23 21:00:00'];
    }

    #[DataProvider('paths')]
    public function test_manual_upload_uses_taipei_date_and_game_teams_without_assuming_kickoff(string $path): void
    {
        $row = $this->manualGame();
        Http::fake(fn () => Http::response(['data'=>[$row]]));
        $this->save($path)->assertOk();
        self::assertSame('364', PpbGame::find(1)->lotteryNumber());
        Http::assertSent(fn ($r) => $r['sport'] === 'NBA' && $r['date'] === '2026-12-23');
        self::assertNull(PpbGame::find(1)->starts_at);
    }

    public function test_cross_day_upload_uses_resolved_kickoff_and_rejects_same_pair_outside_window(): void
    {
        $row = $this->manualGame();
        DB::table('ppb_sport_fixtures')->insert([
            'id'=>926, 'league'=>'美國職籃', 'sport'=>'籃球', 'away_team'=>$row['away'],
            'home_team'=>$row['home'], 'starts_at'=>'2026-12-24 01:00:00',
        ]);
        Http::fake(fn () => Http::response(['data'=>[
            ['id'=>'123','time'=>'2026-12-24 09:15:01'] + $row,
            ['time'=>'2026-12-24 09:00:00'] + $row,
        ]]));
        $this->save('autosave')->assertOk();
        Http::assertSent(fn ($r) => $r['date'] === '2026-12-24');
        $game = PpbGame::findOrFail(1);
        self::assertSame('364', $game->lotteryNumber());
        self::assertSame('2026-12-24 09:00', app(\App\Services\Ppb\Substitute\Drafts::class)->context($game)['start']->format('Y-m-d H:i'));
        self::assertNull($game->fixture_id);
    }

    public function test_no_local_kickoff_accepts_a_unique_later_row_even_across_midnight(): void
    {
        $row = $this->manualGame();
        Http::fake(fn () => Http::response(['data'=>[['time'=>'2026-12-24 09:00:00'] + $row]]));
        self::assertTrue(app(UploadLotteryNumber::class)->fill(1));
        self::assertSame('364', PpbGame::find(1)->lotteryNumber());
    }

    public static function manualMisses(): array
    {
        return [
            ['empty','EMPTY'], ['unrelated','NO_MATCH'], ['two','AMBIGUOUS'],
            ['before_recommendation','NO_MATCH'], ['known_start','NO_MATCH'], ['missing_time','NO_MATCH'], ['clock_only','NO_MATCH'],
        ];
    }

    #[DataProvider('manualMisses')]
    public function test_manual_miss_keeps_placeholder_and_records_reason(string $case, string $reason): void
    {
        $row = $this->manualGame();
        DB::table('ppb_games')->where('id', 1)->update([
            'notes'=>'{"lottery_no":"8888"}', 'starts_at'=>$case === 'known_start' ? now('UTC')->addHours(6) : null,
        ]);
        $rows = match ($case) {
            'empty'=>[], 'unrelated'=>[['home'=>'其他隊'] + $row],
            'two'=>[$row, ['id'=>'365', 'time'=>'2026-12-23 22:00:00'] + $row],
            'before_recommendation'=>[['time'=>'2026-12-23T07:59:00Z'] + $row],
            'missing_time'=>[['time'=>null] + $row],
            'clock_only'=>[['time'=>'21:00:00'] + $row],
            'known_start'=>[$row],
        };
        Http::fake(fn () => Http::response(['data'=>$rows]));
        self::assertFalse(app(UploadLotteryNumber::class)->fill(1));
        self::assertSame('8888', PpbGame::find(1)->lotteryNumber());
        $this->assertDatabaseHas('ppb_schedule_events', [
            'game_id'=>1, 'event'=>'line.jbot_fill_skipped', 'detail_json'=>json_encode(['code'=>'JBOT_FILL_'.$reason]),
        ]);
    }

    public function test_manual_number_entered_during_lookup_wins_and_prevents_further_queries(): void
    {
        $row = $this->manualGame();
        Http::fake(function () use ($row) {
            DB::table('ppb_games')->where('id', 1)->update(['notes'=>'{"lottery_no":"1234"}']);
            return Http::response(['data'=>[$row]]);
        });
        self::assertFalse(app(UploadLotteryNumber::class)->fill(1));
        Cache::flush();
        self::assertFalse(app(UploadLotteryNumber::class)->fill(1));
        self::assertSame('1234', PpbGame::find(1)->lotteryNumber());
        Http::assertSentCount(1);
    }

    public function test_backfill_includes_manual_games_only_in_future_window_and_shares_sport_date_cache(): void
    {
        $row = $this->manualGame();
        $now = now('UTC');
        foreach ([2=>$now->copy()->addHours(4), 3=>$now, 4=>$now->copy()->addHours(48)->addSecond()] as $id=>$at) {
            DB::table('ppb_games')->insert([
                'id'=>$id, 'game_number'=>$id, 'active_number'=>$id, 'month_key'=>'2026-12', 'game_type'=>1,
                'status'=>'scheduled', 'recommended_at'=>$at, 'matchup_mode'=>'manual', 'league'=>'美國職籃',
                'matchup_text'=>'美國職籃 金州勇士@洛杉磯快艇', 'notes'=>'{"lottery_no":"8888"}',
            ]);
        }
        Http::fake(fn () => Http::response(['data'=>[$row, [
            'id'=>'367','away'=>'金州勇士','home'=>'洛杉磯快艇','time'=>'2026-12-23 20:00:00',
        ]]]));
        $this->artisan('ppb:backfill-lottery-numbers')
            ->expectsOutput('掃描 2 場，補號 2 場，略過／未開盤 0 場。')->assertSuccessful();
        Http::assertSentCount(1);
        self::assertSame('364', PpbGame::find(1)->lotteryNumber());
        self::assertSame('367', PpbGame::find(2)->lotteryNumber());
    }

    public function test_backfill_limits_candidates_and_reuses_cache_for_missing_and_placeholder_numbers(): void
    {
        $this->prepare();
        $this->travel(10)->minutes(); // Normal :10 schedule, independent of the :00 delay.
        $now = now('UTC');
        foreach ([
            2 => ['starts_at'=>null, 'notes'=>'{"lottery_no":"8888"}'],
            3 => ['starts_at'=>$now->copy()->addHours(48)],
            4 => ['starts_at'=>$now->copy()->addHours(48)->addMinute()],
            5 => ['starts_at'=>$now],
            6 => ['starts_at'=>$now->copy()->subMinute()],
            7 => ['fixture_id'=>null],
            8 => ['notes'=>'{"lottery_no":"456"}'],
            9 => ['status'=>'cancelled'],
        ] as $id => $changes) {
            DB::table('ppb_games')->insert($changes + ['id'=>$id, 'game_number'=>$id, 'active_number'=>$id,
                'month_key'=>'2026-12', 'game_type'=>1, 'status'=>'scheduled', 'fixture_id'=>1,
                'recommended_at'=>$now->copy()->addHour(), 'starts_at'=>$now->copy()->addHours(2)]);
        }
        \Illuminate\Support\Sleep::fake(syncWithCarbon: true);
        Http::fakeSequence()->push(['data'=>[$this->match()]])->push(['data'=>[]]);
        $this->artisan('ppb:backfill-lottery-numbers')
            ->expectsOutput('掃描 3 場，補號 2 場，略過／未開盤 1 場。')->assertSuccessful();
        Http::assertSentCount(2);
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
        self::assertSame('335', PpbGame::find(2)->lotteryNumber());
        self::assertNull(PpbGame::find(3)->lotteryNumber());
        self::assertSame('456', PpbGame::find(8)->lotteryNumber());
        self::assertSame(2, DB::table('ppb_schedule_events')->where('event','game.updated')->count());
        $this->artisan('ppb:backfill-lottery-numbers')
            ->expectsOutput('掃描 1 場，補號 0 場，略過／未開盤 1 場。')->assertSuccessful();
        Http::assertSentCount(2);
    }

    #[DataProvider('misses')]
    public function test_backfill_cooldown_relaxes_near_recommendation(array $rows, int $status): void
    {
        $this->prepare();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-10 12:10', 'Asia/Taipei'));
        DB::table('ppb_games')->where('id', 1)->update([
            'starts_at' => now('UTC')->addDay(), 'recommended_at' => now('UTC')->addHours(16),
        ]);
        Http::fake(['*' => Http::response($rows, $status)]);
        foreach ([0 => 1, 30 => 1, 150 => 1, 180 => 2, 210 => 2, 240 => 3, 270 => 3, 780 => 4, 810 => 5] as $minute => $count) {
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-10 12:10', 'Asia/Taipei')->addMinutes($minute));
            $this->artisan('ppb:backfill-lottery-numbers')->assertSuccessful();
            Http::assertSentCount($count);
        }
        self::assertNull(PpbGame::find(1)->lotteryNumber());
    }

    public static function misses(): array
    {
        return [[[], 200], [[['away' => 'Other']], 200], [[], 503]];
    }

    public function test_legacy_top_of_hour_schedule_defers_first_lookup(): void
    {
        $this->prepare();
        \Illuminate\Support\Sleep::fake(syncWithCarbon: true);
        Http::fake(['*' => Http::response(['data' => [$this->match()]])]);
        $this->artisan('ppb:backfill-lottery-numbers')->assertSuccessful();
        self::assertSame(2, now()->minute);
        Http::assertSentCount(1);
    }
}
