<?php

namespace Tests\Feature;

use App\Services\Ppb\Judging\JudgingSlots;
use App\Services\Ppb\Judging\RecommendationParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class AutoJudgeTest extends TestCase
{
    use LineBusinessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->businessDatabase();
        Sleep::fake(true, true);
        Http::preventStrayRequests();
        DB::statement('ALTER TABLE ppb_games ADD COLUMN fixture_id INTEGER');
        DB::statement('ALTER TABLE ppb_games ADD COLUMN matchup_mode TEXT');
        DB::statement('ALTER TABLE ppb_games ADD COLUMN league TEXT');
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INTEGER PRIMARY KEY,starts_at DATETIME,sport TEXT,league TEXT,away_team TEXT,home_team TEXT)');
        DB::statement('CREATE TABLE ppb_evaluation_ratings (id INTEGER PRIMARY KEY,source_type TEXT,source_id INTEGER,result_state INTEGER)');
        DB::statement('CREATE TABLE IF NOT EXISTS ppb_accounts (id INTEGER PRIMARY KEY)');
        (require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        config(['ppb_schedule.jbot_token' => 'fake', 'ppb_line.gpt_api_key' => 'fake', 'cache.default' => 'array']);
        DB::table('ppb_games')->update(['fixture_id' => 1, 'notes' => '{"lottery_no":"1060"}']);
        DB::table('ppb_sport_fixtures')->insert(['id' => 1, 'starts_at' => '2026-12-31 11:00:00', 'sport' => '足球', 'league' => '英超', 'away_team' => '里茲聯', 'home_team' => '利物浦']);
        DB::table('ppb_submissions')->where('id', 3)->update(['status' => 'submitted', 'recommend_pick' => '推 不讓分 利物浦']);
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        parent::tearDown();
    }

    private function row(): array
    {
        return ['league' => '英超', 'away' => '里茲聯', 'home' => '利物浦', 'status' => 'Final', 'result' => ['home' => ['score' => 2], 'away' => ['score' => 0]]];
    }

    private function check(): void
    {
        $this->artisan('ppb:auto-judge')->assertSuccessful();
    }

    private function manualGame(string $start = '2026-12-23 01:00:00'): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-23 13:00:00', 'UTC'));
        DB::table('ppb_games')->update([
            'fixture_id' => null, 'starts_at' => null, 'matchup_mode' => 'manual',
            'recommended_at' => '2026-12-22 08:00:00', 'league' => '英超',
            'away_team' => '里茲聯', 'home_team' => '利物浦', 'matchup_text' => '英超 里茲聯@利物浦',
        ]);
        DB::table('ppb_sport_fixtures')->update(['starts_at' => $start]);
    }

    public function test_december_23_manual_candidates_at_2100_taipei_require_resolvable_kickoffs(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-23 13:00:00', 'UTC'));
        DB::table('ppb_games')->where('id', 1)->update(['status'=>'cancelled', 'fixture_id'=>null]);
        foreach ([
            777 => ['聯賽甲', '客隊甲', '主隊甲', null, null],
            778 => ['聯賽乙', '客隊乙', '主隊乙', null, null],
            779 => ['聯賽丙', '客隊丙', '主隊丙', null, null],
            781 => ['美國職籃', '底特律活塞', '奧克拉荷馬雷霆', '籃球', '2026-12-23 01:00:00'],
            782 => ['義大利超級盃', '拉齊歐', '國際米蘭', '足球', '2026-12-22 20:00:00'],
        ] as $id => [$league, $away, $home, $sport, $start]) {
            // Only the two known kickoffs have matching local fixtures in this scenario.
            DB::table('ppb_games')->insert([
                'id'=>$id, 'status'=>'scheduled', 'matchup_mode'=>'manual', 'fixture_id'=>null, 'starts_at'=>null,
                'recommended_at'=>'2026-12-22 08:00:00', 'league'=>$league, 'away_team'=>$away, 'home_team'=>$home,
                'matchup_text'=>"$league $away@$home", 'notes'=>'{"lottery_no":"1060"}',
            ]);
            DB::table('ppb_assignments')->insert(['id'=>$id, 'game_id'=>$id, 'current_analyst_id'=>7,
                'kind'=>'pick', 'slot_no'=>1, 'status'=>'active']);
            DB::table('ppb_submissions')->insert(['id'=>$id, 'assignment_id'=>$id, 'game_id'=>$id,
                'submitted_analyst_id'=>7, 'kind'=>'pick', 'status'=>$start ? 'submitted' : 'legacy_imported',
                'recommend_pick'=>$start ? '推 不讓分 '.$home : null]);
            if ($start) {
                DB::table('ppb_sport_fixtures')->insert(['id'=>$id + 100, 'starts_at'=>$start, 'sport'=>$sport,
                    'league'=>$league, 'away_team'=>$away, 'home_team'=>$home]);
            }
        }
        $slots = app(JudgingSlots::class);
        self::assertEqualsCanonicalizing([781,782], $slots->eligible()->all());
        foreach ([777,778,779] as $id) self::assertSame([], $slots->snapshot($id));
        foreach ([781=>'NBA',782=>'FTB'] as $id=>$code) {
            $slot = $slots->snapshot($id)[$id];
            self::assertSame($code, $slot['context']['sport']);
            self::assertSame($id + 100, $slot['context']['fixture']);
            self::assertNull($slot['reason']);
        }
        Http::assertNothingSent();
    }

    public static function manualStarts(): array
    {
        return [
            'G65 kickoff, 12 hours' => ['2026-12-23 01:00:00'],
            'G66 kickoff, 17 hours' => ['2026-12-22 20:00:00'],
            'four hours' => ['2026-12-23 09:00:00'],
            'fourteen days' => ['2026-12-09 13:00:00'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('manualStarts')]
    public function test_manual_slot_uses_unique_fixture_and_stores_result_without_binding(string $start): void
    {
        $this->manualGame($start);
        $kickoff = \Carbon\CarbonImmutable::parse($start, 'UTC');
        if ($kickoff->lte('2026-12-22 08:00:00')) {
            DB::table('ppb_games')->update(['recommended_at' => $kickoff->subDay()->setTime(8, 0)]);
        }
        $before = DB::table('ppb_games')->first();
        $slots = app(JudgingSlots::class);
        self::assertSame([1], $slots->eligible()->all());
        $slot = $slots->snapshot(1)[3];
        self::assertNull($slot['reason']);
        self::assertSame(1, $slot['context']['fixture']);
        self::assertSame($start, $slot['context']['start']);

        Http::fake(fn () => Http::response([$this->row()]));
        $this->check();
        Http::assertSent(fn ($request) => $request['date'] === $kickoff->tz('Asia/Taipei')->toDateString());
        $this->assertDatabaseHas('ppb_pick_results', ['game_id'=>1, 'source_type'=>'assignment', 'source_id'=>3, 'result_state'=>1]);
        self::assertEquals($before, DB::table('ppb_games')->first());
    }

    public static function excludedManualGames(): array
    {
        return ['missing'=>['missing'], 'too early'=>['early'], 'expired'=>['expired'], 'cancelled'=>['cancelled'],
            'tied fixtures'=>['tie'], 'league mismatch'=>['league'], 'at recommendation'=>['same'], 'rematch'=>['rematch']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('excludedManualGames')]
    public function test_manual_slot_requires_unique_in_window_identity(string $case): void
    {
        $this->manualGame();
        $fixtures = DB::table('ppb_sport_fixtures');
        if ($case === 'missing') $fixtures->update(['starts_at'=>null]);
        if ($case === 'early') $fixtures->update(['starts_at'=>'2026-12-23 09:00:01']);
        if ($case === 'same') $fixtures->update(['starts_at'=>'2026-12-22 08:00:00']);
        if ($case === 'league') $fixtures->update(['league'=>'其他聯賽']);
        if ($case === 'cancelled') DB::table('ppb_games')->update(['status'=>'cancelled']);
        if (in_array($case, ['expired','rematch'], true)) {
            DB::table('ppb_games')->update(['recommended_at'=>'2026-12-08 08:00:00']);
            $fixtures->update(['starts_at'=>'2026-12-09 12:59:59']);
        }
        if (in_array($case, ['tie','rematch'], true)) {
            $fixtures->insert(['id'=>2, 'starts_at'=>'2026-12-23 01:00:00'] + (array) $fixtures->first());
        }
        if (in_array($case, ['missing','same','tie'], true)) Http::fake(fn () => Http::response([]));
        $slots = app(JudgingSlots::class);
        self::assertTrue($slots->eligible()->isEmpty());
        self::assertSame([], $slots->snapshot(1));
        $this->check();
        Http::assertNothingSent();
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_manual_import_with_no_recommendation_can_be_selected_but_is_not_judged(): void
    {
        $this->manualGame();
        DB::table('ppb_submissions')->where('id', 3)->update([
            'status'=>'legacy_imported', 'legacy_source_pick_id'=>99, 'recommend_pick'=>null,
            'content_body'=>json_encode(['_ppb_legacy_pick_v1'=>true]),
        ]);
        $slots = app(JudgingSlots::class);
        self::assertSame([1], $slots->eligible()->all());
        self::assertSame('missing recommendation', $slots->snapshot(1)[3]['reason']);
        $this->check();
        Http::assertNothingSent();
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_manual_write_rechecks_identity_and_rejects_new_binding_even_to_same_id(): void
    {
        $this->manualGame();
        $slots = app(JudgingSlots::class);
        $slot = $slots->snapshot(1)[3];
        DB::table('ppb_games')->update(['fixture_id'=>1]);
        self::assertFalse($slots->store(1, 3, $slot, 1));
        DB::table('ppb_games')->update(['fixture_id'=>null]);
        DB::table('ppb_sport_fixtures')->update(['id'=>2]);
        self::assertFalse($slots->store(1, 3, $slot, 1));
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_manual_write_rejects_new_ambiguity_during_score_lookup(): void
    {
        $this->manualGame();
        Http::fake(function () {
            DB::table('ppb_sport_fixtures')->insert(['id'=>2] + (array) DB::table('ppb_sport_fixtures')->first());
            return Http::response([$this->row()]);
        });
        $this->check();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_bound_cross_day_game_uses_kickoff_day_for_scores_and_skips_non_manual_unbound_game(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-24 06:00:00', 'UTC'));
        DB::table('ppb_games')->update(['recommended_at'=>'2026-12-23 08:00:00', 'fixture_id'=>null,
            'away_team'=>'里茲聯', 'home_team'=>'利物浦']);
        DB::table('ppb_sport_fixtures')->update(['starts_at'=>'2026-12-24 01:00:00']);
        Http::fake(fn () => Http::response([$this->row()]));
        $this->check();
        Http::assertNothingSent();
        DB::table('ppb_games')->update(['fixture_id'=>1]);
        $this->check();
        Http::assertSent(fn ($r) => $r['date'] === '2026-12-24');
        $this->assertDatabaseHas('ppb_pick_results', ['source_id'=>3, 'result_state'=>1]);
    }

    public function test_direct_command_checks_fixture_window_and_final_only(): void
    {
        Http::fakeSequence()->push([['status' => 'Live'] + $this->row()])->push([$this->row()]);
        $this->travel(-1)->seconds();
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('需查比分=0 JBOT異常=0')->assertSuccessful();
        Http::assertNothingSent();
        $this->travel(1)->seconds();
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('略過=1 需查比分=1 JBOT異常=0')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('ppb_pick_results', 0);
        $this->travel(1)->hours();
        $this->check();
        $this->assertDatabaseHas('ppb_pick_results', ['source_type' => 'assignment', 'source_id' => 3, 'result_state' => 1]);
        $this->check();
        Http::assertSentCount(2);
    }

    public static function judgingWindow(): array
    {
        return [
            'too early' => [3, true, null, false],
            'four hours inclusive' => [4, true, null, true],
            'five hours' => [5, true, null, true],
            'five days' => [5 * 24, true, null, true],
            'thirteen days' => [13 * 24, true, null, true],
            'fourteen days inclusive' => [14 * 24, true, null, true],
            'one second too old' => [14 * 24, true, null, false, 1],
            'existing loss' => [5 * 24, true, 2, false],
            'manual reset' => [5 * 24, true, 0, false],
            'unbound with explicit start' => [5 * 24, false, null, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('judgingWindow')]
    public function test_command_window_for_imported_pick_with_only_archived_recommendation(
        int $hours, bool $bound, ?int $existing, bool $settles, int $seconds = 0
    ): void {
        $start = now('UTC')->subHours($hours)->subSeconds($seconds);
        DB::table('ppb_sport_fixtures')->update(['starts_at' => $start]);
        DB::table('ppb_games')->update([
            'recommended_at' => $start->copy()->subHours(2),
            'fixture_id' => $bound ? 1 : null, 'starts_at' => $bound ? null : $start,
        ]);
        DB::table('ppb_submissions')->where('id', 3)->update([
            'status' => 'legacy_imported', 'legacy_source_pick_id' => 99, 'recommend_pick' => null,
            'content_body' => json_encode(['_ppb_legacy_pick_v1' => true]),
        ]);
        DB::table('ppb_legacy_pick_contents')->insert([
            'game_id' => 1, 'source_pick_id' => 99, 'kind' => 'pick', 'legacy_analyst_id' => 72,
            'recommend_pick' => '推 不讓分 利物浦', 'legacy_is_win' => 0,
        ]);
        $key = ['game_id' => 1, 'source_type' => 'legacy', 'source_id' => 99];
        if ($existing !== null) {
            DB::table('ppb_pick_results')->insert($key + ['result_state' => $existing]);
        }
        Http::fake(['*' => Http::response([$this->row()])]);
        $this->check();
        Http::assertSentCount($settles ? 1 : 0);
        if ($settles || $existing !== null) {
            $this->assertDatabaseHas('ppb_pick_results', $key + ['result_state' => $existing ?? 1]);
        } else {
            $this->assertDatabaseCount('ppb_pick_results', 0);
        }
    }

    public function test_manual_edit_during_lookup_wins(): void
    {
        Http::fake(function () {
            DB::table('ppb_pick_results')->insert(['game_id' => 1, 'source_type' => 'assignment', 'source_id' => 3, 'result_state' => 2]);

            return Http::response([$this->row()]);
        });
        $this->check();
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 2, 'revision' => 1]);
    }

    public function test_scores_without_lottery_number_or_time_use_taipei_fixture_day_and_exact_teams(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-31 21:00:00', 'UTC'));
        DB::table('ppb_sport_fixtures')->update(['starts_at' => '2026-12-31 17:00:00']);
        Http::fake(['api.sportsbot.tech/v2/scores*' => Http::response(['data' => ['matches' => [
            ['league' => '英冠'] + $this->row(),
            ['away' => '利物浦', 'home' => '里茲聯'] + $this->row(),
            $this->row(),
        ]]])]);
        $this->check();
        Http::assertSent(fn ($request) => $request['sport'] === 'FTB' && $request['date'] === '2027-01-01');
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 1]);
    }

    public function test_matching_number_ignores_response_time(): void
    {
        Http::fakeSequence()->push([['lottery_no' => 1060, 'time' => '19:15'] + $this->row()]);
        $this->check();
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 1]);
    }

    public function test_wrong_number_invalid_score_duplicate_and_manual_reset(): void
    {
        Http::fakeSequence()->push([['lottery_no' => 1061] + $this->row()])->push([['result' => ['home' => ['score' => 2]]] + $this->row()])->push([$this->row(), $this->row()]);
        for ($i = 0; $i < 3; $i++) {
            $this->check();
            $this->travel(1)->hours();
        }
        $this->assertDatabaseCount('ppb_pick_results', 0);
        DB::table('ppb_pick_results')->insert(['game_id' => 1, 'source_type' => 'assignment', 'source_id' => 3, 'result_state' => 0]);
        $this->check();
        Http::assertSentCount(3);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 0]);
    }

    private function add(int $id, string $text, string $kind = 'pick'): void
    {
        DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => 1, 'current_analyst_id' => 8, 'kind' => $kind, 'slot_no' => $kind === 'bonus' ? 1 : $id - 3, 'status' => 'active']);
        DB::table('ppb_submissions')->insert(['id' => $id, 'game_id' => 1, 'assignment_id' => $id, 'submitted_analyst_id' => 8, 'kind' => $kind, 'status' => 'submitted', 'recommend_pick' => $text]);
    }

    private function cornerEvent(): array
    {
        return ['id' => '401878731', 'date' => '2026-12-26T15:00Z',
            'status' => ['type' => ['name' => 'STATUS_FULL_TIME', 'completed' => true]],
            'competitions' => [['competitors' => [
                ['homeAway' => 'home', 'team' => ['displayName' => 'Tottenham'], 'score' => '1',
                    'statistics' => [['name' => 'wonCorners', 'displayValue' => '5']]],
                ['homeAway' => 'away', 'team' => ['displayName' => 'Bournemouth'], 'score' => '0',
                    'statistics' => [['name' => 'wonCorners', 'displayValue' => '4']]],
            ]]]];
    }

    private function cornerGame(string $pick, string $away = '伯恩茅斯', string $home = '托特納姆熱刺', string $utc = '2026-12-26 15:00:00'): void
    {
        DB::table('ppb_sport_fixtures')->update(['league' => '英格蘭超級聯賽', 'starts_at' => $utc,
            'away_team' => $away, 'home_team' => $home]);
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => $pick]);
    }

    public function test_espn_full_time_corners_for_8188_and_8206_and_a_regular_pick(): void
    {
        Log::spy();
        (require database_path('migrations/2027_01_02_000048_create_ppb_fixture_results.php'))->up();
        $this->cornerGame('推 角球大8.5');
        $this->add(8188, '推 角球大小 角球大10.5', 'bonus');
        $this->add(8206, '推 角球大小 角球大9.5', 'bonus');
        DB::table('ppb_games')->update(['id' => 793]);
        DB::table('ppb_games')->insert(['id' => 796, 'fixture_id' => 2, 'status' => 'scheduled', 'recommended_at' => '2026-12-27 08:00:00',
            'play_type' => 1, 'notes' => '{"lottery_no":"1061"}']);
        DB::table('ppb_sport_fixtures')->insert(['id' => 2, 'starts_at' => '2026-12-27 14:00:00', 'sport' => '足球',
            'league' => '英格蘭超級聯賽', 'away_team' => '切爾西', 'home_team' => '科芬特里城']);
        DB::table('ppb_assignments')->update(['game_id' => 793]);
        DB::table('ppb_submissions')->update(['game_id' => 793]);
        DB::table('ppb_assignments')->where('id', 8206)->update(['game_id' => 796]);
        DB::table('ppb_submissions')->where('assignment_id', 8206)->update(['game_id' => 796]);
        $second = $this->cornerEvent();
        $second['id'] = '401878736';
        $second['date'] = '2026-12-27T14:00Z';
        $second['competitions'][0]['competitors'] = [
            ['homeAway' => 'away', 'team' => ['displayName' => 'Chelsea'], 'score' => '3',
                'statistics' => [['name' => 'wonCorners', 'displayValue' => '1']]],
            ['homeAway' => 'home', 'team' => ['displayName' => 'Coventry'], 'score' => '1',
                'statistics' => [['name' => 'wonCorners', 'displayValue' => '5']]],
        ];
        $url = 'https://site.api.espn.com/apis/site/v2/sports/soccer/eng.1/scoreboard?dates=';
        Http::fake([
            $url.'20261226' => Http::response(['events' => [$this->cornerEvent()]]),
            $url.'20261227' => Http::response(['events' => [$second]]),
        ]);
        $this->check();
        Http::assertSentCount(2);
        foreach ([8188 => 9, 8206 => 6] as $slot => $total) {
            Log::shouldHaveReceived('info')->with('ppb.auto_judge', \Mockery::on(fn ($entry) => ($entry['pick_id'] ?? null) === $slot && str_contains($entry['reason'], "ESPN 總角球 {$total}，")))->once();
        }
        foreach ([[793, 8188, 2], [796, 8206, 2], [793, 3, 1]] as [$game,$slot,$state]) {
            $this->assertDatabaseHas('ppb_pick_results', ['game_id' => $game, 'source_id' => $slot, 'result_state' => $state]);
        }
    }

    public static function cornerSkips(): array
    {
        return [
            ['push', '與盤口相同'], ['live', '尚未完賽'], ['missing', 'wonCorners'], ['invalid', 'wonCorners'],
            ['team', '隊名未對照'], ['league', '聯盟未對照'], ['double', '比對多筆'],
            ['kickoff', '無相符賽事'], ['reverse', '無相符賽事'], ['offline', '清單讀取失敗'],
        ];
    }

    #[DataProvider('cornerSkips')]
    public function test_corner_totals_abstain_with_reason(string $case, string $reason): void
    {
        Log::spy();
        $this->cornerGame($case === 'push' ? '推 角球小9' : '推 角球小9.5');
        $event = $this->cornerEvent();
        switch ($case) {
            case 'live': $event['status']['type']['name'] = 'STATUS_IN_PROGRESS';
                break;
            case 'missing': unset($event['competitions'][0]['competitors'][1]['statistics']);
                break;
            case 'invalid': $event['competitions'][0]['competitors'][1]['statistics'][0]['displayValue'] = '-';
                break;
            case 'team': DB::table('ppb_sport_fixtures')->update(['home_team' => '未對照']);
                break;
            case 'league': DB::table('ppb_sport_fixtures')->update(['league' => '未對照']);
                break;
            case 'kickoff': $event['date'] = '2026-12-26T15:01Z';
                break;
            case 'reverse':
                $event['competitions'][0]['competitors'][0]['homeAway'] = 'away';
                $event['competitions'][0]['competitors'][1]['homeAway'] = 'home';
                break;
        }
        $events = $case === 'double' ? [$event, ['id' => '999'] + $event] : [$event];
        Http::fake(['site.api.espn.com/*' => Http::response(['events' => $events], $case === 'offline' ? 503 : 200)]);
        $this->check();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        Log::shouldHaveReceived('info')->with('ppb.auto_judge', \Mockery::on(fn ($entry) => ($entry['pick_id'] ?? null) === 3 && str_contains($entry['reason'], $reason)))->once();
    }

    public function test_corner_retry_and_manual_reset_protection(): void
    {
        $this->cornerGame('推 角球小9.5');
        $event = $this->cornerEvent();
        $live = $event;
        $live['status']['type']['completed'] = false;
        Http::fake(['site.api.espn.com/*' => Http::sequence()->push(['events' => [$live]])->push(['events' => [$event]])]);
        $this->check();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        $this->travel(1)->hour();
        $this->check();
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 1]);
        $this->check();
        DB::table('ppb_pick_results')->update(['result_state' => 0]);
        $this->check();
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 0]);
        Http::assertSentCount(2);
    }

    public function test_other_corner_markets_do_not_use_totals(): void
    {
        $parser = new RecommendationParser;
        foreach (['角球讓分 主隊-1.5', '角球不讓分', '角球讓分 大10.5', '角球大9.25'] as $text) {
            self::assertArrayHasKey('error', $parser->parse([], $text));
        }
    }

    public static function threeWayDraws(): array
    {
        return [
            ['英超', '足球', '布萊頓', '推 不讓分 布萊頓', '全場', 8264],
            ['美國職籃', '籃球', '休士頓火箭', '推薦 第一節不讓分 火箭', '第一節', 8297],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('threeWayDraws')]
    public function test_draw_only_wins_for_draw_choice(string $league, string $sport, string $away, string $text, string $period, int $id): void
    {
        $home = $period === '全場' ? '利物浦' : '金州勇士';
        DB::table('ppb_sport_fixtures')->update(compact('league', 'sport') + ['away_team' => $away, 'home_team' => $home]);
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => $period.'不讓分和局']);
        $this->add($id, $text, 'bonus');
        $row = $this->row();
        $row['away'] = $away;
        $row['home'] = $home;
        $row['league'] = $league;
        $row['result'] = $period === '全場'
            ? ['away' => ['score' => 2], 'home' => ['score' => 2]]
            : ['away' => ['score' => 108, 'box' => [25, 28, 25, 30]], 'home' => ['score' => 104, 'box' => [25, 27, 22, 30]]];
        Http::fake(['api.sportsbot.tech/*' => Http::response([$row])]);
        $this->check();
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => $id, 'result_state' => 2]);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 1]);
    }

    public function test_final_for_unresolved_market_survives_next_hour_on_mixed_day(): void
    {
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => '角球讓分']);
        Http::fake(['api.sportsbot.tech/*' => Http::response([$this->row(), ['status' => 'Live']])]);
        $this->check();
        $this->travel(1)->hours();
        $this->check();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_explicit_ratio_is_judged_while_corners_and_ambiguous_picks_abstain(): void
    {
        config(['ppb_schedule.auto_judge_max_gpt_calls' => 1]);
        DB::table('ppb_games')->update(['play_type' => 3, 'play_value' => '2.5']);
        $this->add(4, '讓分0:1，利物浦0:1', 'bonus');
        $this->add(5, '角球 大10.5');
        $this->add(6, '未知一');
        $this->add(7, '未知二');
        $row = $this->row();
        $row['result']['away']['score'] = 2;
        Http::fake(['api.sportsbot.tech/*' => Http::response([$row]), 'api.openai.com/*' => Http::response([], 500),
            'site.api.espn.com/*' => Http::response(['events' => []])]);
        $this->check();
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && array_keys(json_decode($r['messages'][1]['content'], true)) === ['recommendation', 'league', 'away', 'home', 'play_type', 'play_value']);
        $this->assertDatabaseCount('ppb_pick_results', 2);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 4, 'result_state' => 1]);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 2]);
    }

    public function test_shared_daily_budget_and_single_fetch_for_multiple_slots(): void
    {
        $this->add(4, '兩隊是否都進球：是', 'bonus');
        $key = 'ppb:jbot:daily:2026-12-31';
        Cache::put($key, 300);
        Http::fake(['*' => Http::response(['data' => ['matches' => [$this->row()]]])]);
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('JBOT異常=2')->assertFailed();
        Http::assertNothingSent();
        Cache::put($key, 299);
        $this->check();
        Http::assertSentCount(1);
        self::assertSame(300, Cache::get($key));
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 4, 'result_state' => 2]);
        $this->assertDatabaseCount('ppb_pick_results', 2);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('outageScope')]
    public function test_across_games_same_day_failure_cached_and_other_sport_waits_for_shared_interval(bool $allFailed): void
    {
        foreach ([2 => '足球', 3 => '籃球'] as $id => $sport) {
            DB::table('ppb_sport_fixtures')->insert(['id' => $id, 'starts_at' => '2026-12-31 11:00:00', 'sport' => $sport, 'league' => '測試', 'away_team' => '客隊', 'home_team' => '主隊']);
            DB::table('ppb_games')->insert(['id' => $id, 'fixture_id' => $id, 'status' => 'scheduled', 'notes' => json_encode(['lottery_no' => 1060 + $id])]);
            $this->add(3 + $id, '大2.5');
            foreach (['ppb_submissions', 'ppb_assignments'] as $table) {
                DB::table($table)->where('id', 3 + $id)->update(['game_id' => $id]);
            }
        }
        Sleep::fake(true, true);
        $times = [];
        Http::fake(function ($request) use (&$times, $allFailed) {
            $times[$request['sport']] = now()->timestamp;

            return Http::response([], !$allFailed && $request['sport'] === 'BSK' ? 200 : 503);
        });
        try {
            $this->artisan('ppb:auto-judge')->expectsOutputToContain('需查比分=3 JBOT異常='.($allFailed ? 3 : 2))
                ->assertExitCode($allFailed ? 1 : 0);
            Http::assertSentCount(2);
            self::assertSame(8, abs($times['BSK'] - $times['FTB']));
        } finally {
            Sleep::fake(false);
        }
    }

    public function test_preserves_rating_and_imported_decisions(): void
    {
        DB::table('ppb_evaluation_ratings')->insert(['source_type' => 'v2', 'source_id' => 3, 'result_state' => 2]);
        $this->add(4, '大2.5', 'bonus');
        DB::table('ppb_submissions')->where('id', 4)->update(['status' => 'legacy_imported', 'legacy_source_pick_id' => 99,
            'content_body' => json_encode(['_ppb_legacy_pick_v1' => true, 'recommend_pick' => '大2.5', 'is_win' => 1])]);
        Http::fake();
        $this->check();
        Http::assertNothingSent();
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_gpt_only_structures_unknown_pick_and_php_settles_it(): void
    {
        $this->add(4, '看好客隊里茲聯不讓分', 'bonus');
        $pick = ['period' => '全場', 'market' => '不讓分', 'side' => 'away', 'line' => null, 'choice' => '客隊', 'ambiguous' => false];
        Http::fake([
            'api.sportsbot.tech/*' => Http::response([$this->row()]),
            'api.openai.com/*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($pick)]]]]),
        ]);
        $this->check();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 4, 'result_state' => 2]);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 1]);
    }

    public static function outageScope(): array
    {
        return [[true], [false]];
    }

    public static function outages(): array
    {
        return [[401], [403], [503], [429], [0]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('outages')]
    public function test_service_outage_reports_failure_without_settlement(int $status): void
    {
        Http::fake(function () use ($status) {
            if (!$status) throw new \Illuminate\Http\Client\ConnectionException('synthetic');
            return Http::response([], $status);
        });
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('需查比分=1 JBOT異常=1')
            ->expectsOutputToContain('本批比分查詢全部失敗')->assertFailed();
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_postponement_changes_window_and_taipei_lookup_day_and_rechecks_before_write(): void
    {
        DB::table('ppb_games')->update(['starts_at'=>'2026-12-31 17:00:00']);
        Http::fake(function () {
            DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHour()]);
            return Http::response([$this->row()]);
        });
        $this->check();
        Http::assertNothingSent();
        $this->travel(6)->hours();
        $this->check();
        Http::assertSent(fn ($r) => $r['date']==='2027-01-01' && $r['sport']==='FTB');
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_override_inside_window_even_when_fixture_expired(): void
    {
        DB::table('ppb_games')->update(['starts_at'=>'2026-12-31 10:00:00']);
        DB::table('ppb_sport_fixtures')->update(['starts_at'=>'2026-12-15 10:00:00']);
        Http::fakeSequence()->push([$this->row()]);
        $this->check();
        $this->assertDatabaseHas('ppb_pick_results', ['source_id'=>3,'result_state'=>1]);
    }

    public function test_local_doubleheader_requires_unique_matching_lottery_number(): void
    {
        $other = (array) DB::table('ppb_sport_fixtures')->sole();
        DB::table('ppb_sport_fixtures')->insert(['id'=>2,'starts_at'=>'2026-12-31 14:00:00'] + $other);
        Http::fakeSequence()->push([$this->row()])->push([['lottery_no'=>'1060'] + $this->row(), $this->row()]);
        $this->check();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        $this->travel(1)->hours();
        $this->check();
        $this->assertDatabaseHas('ppb_pick_results', ['source_id'=>3,'result_state'=>1]);
    }

    public function test_judging_locks_fixture_before_game_and_rejects_a_changed_binding(): void
    {
        $slots = app(\App\Services\Ppb\Judging\JudgingSlots::class);
        $snapshot = $slots->snapshot(1)[3];
        DB::table('ppb_games')->update(['fixture_id'=>2]);
        self::assertFalse($slots->store(1,3,$snapshot,1));
        DB::table('ppb_games')->update(['fixture_id'=>1]);
        $reads = [];
        DB::listen(function ($query) use (&$reads) {
            if (DB::transactionLevel() && preg_match('/select \* from "(ppb_sport_fixtures|ppb_games)"/', $query->sql, $m)) $reads[] = $m[1];
        });
        self::assertTrue($slots->store(1,3,$snapshot,1));
        self::assertSame(['ppb_sport_fixtures','ppb_games'],array_slice($reads,0,2));
        Http::assertNothingSent();
    }

    private function rewriteImport(bool $manual = false): void
    {
        DB::statement('CREATE TABLE ppb_legacy_analyst_links (legacy_analyst_id INTEGER, analyst_id INTEGER)');
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>72,'analyst_id'=>7]);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>99,'game_id'=>1,'kind'=>'pick',
            'legacy_analyst_id'=>72,'legacy_is_substitute'=>0,'recommend_pick'=>'推 不讓分 利物浦','legacy_is_win'=>1]);
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'legacy_imported','legacy_source_pick_id'=>99]);
        if ($manual) {
            DB::table('ppb_accounts')->insert(['id'=>1]);
            DB::table('ppb_pick_results')->insert(['game_id'=>1,'source_type'=>'legacy','source_id'=>99,'result_state'=>0,'actor_id'=>1]);
        }
        $this->travel(-5)->hours();
        DB::table('ppb_games')->update(['recommended_at'=>now('UTC')->addMinutes(30)]);
        app(\App\Services\Ppb\Line\WorkbenchAutosave::class)->save(7, [
            'pick_id'=>3, 'revision_token'=>$this->token(3), 'recommend_pick'=>'推 不讓分 里茲聯', 'short_analysis'=>'改推客隊',
        ]);
        $this->travel(5)->hours();
    }

    public function test_rewritten_import_uses_one_slot_for_card_judging_public_record_and_pay(): void
    {
        $this->rewriteImport();
        $game = \App\Models\PpbGame::with('assignments')->findOrFail(1);
        $card = app(\App\Services\Ppb\SchedulePickDisplay::class)->load(collect([$game]))['assigned'][3];
        self::assertSame(['assignment',3], $card['_result_key']);
        self::assertSame('推 不讓分 里茲聯', $card['recommend_pick']);
        Http::fakeSequence()->push([$this->row()]);
        $this->check();
        $this->assertDatabaseHas('ppb_pick_results',['source_type'=>'assignment','source_id'=>3,'result_state'=>2]);
        $this->assertDatabaseCount('ppb_pick_results',1);
        $public = app(\App\Services\Ppb\PublicPages\AnalystResults::class)->rows()->sole();
        self::assertSame(2, $public->win);
        $rows = app(\App\Services\Ppb\Evaluation\LocalEvaluationData::class)->records()->all();
        self::assertCount(1, $rows);
        self::assertSame('v2', $rows[0]['_source_type']);
        self::assertSame(2, $rows[0]['is_win']);
        $schedule = ['v2:1'=>['market_type'=>1]];
        $selected = app(\App\Services\Ppb\Evaluation\LegacyMonthSelector::class)->select($rows,'legacy:72',$public->month,$schedule);
        $report = app(\App\Services\Ppb\Evaluation\EvaluationReport::class);
        self::assertSame(50, $report->calculate($selected,$report->defaults($public->month),$schedule,[],0,2)['salary']['short']);
        $manual = app(\App\Services\Ppb\PickResultToggle::class)->forAssignment(1,3);
        self::assertSame(['is_win'=>0,'source_type'=>'assignment','source_id'=>3], $manual);
        self::assertSame(0,app(\App\Services\Ppb\Evaluation\LocalEvaluationData::class)->records()->sole()['is_win']);
    }

    public static function preCutoverDecisions(): array
    {
        return ['manual win' => [1, 1], 'manual loss' => [2, 1], 'reset without actor' => [0, null]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('preCutoverDecisions')]
    public function test_old_manual_decision_after_rewrite_is_read_until_next_slot_toggle(int $state, ?int $actor): void
    {
        $this->rewriteImport();
        DB::table('ppb_accounts')->insert(['id'=>1]);
        DB::table('ppb_pick_results')->insert(['game_id'=>1,'source_type'=>'legacy','source_id'=>99,
            'result_state'=>$state,'actor_id'=>$actor]);
        DB::table('ppb_evaluation_ratings')->insert(['source_type'=>'v2','source_id'=>3,'result_state'=>2]);
        $game = \App\Models\PpbGame::with('assignments')->findOrFail(1);
        $assertReaders = function (int $expected) use ($game) {
            $card = app(\App\Services\Ppb\SchedulePickDisplay::class)->load(collect([$game]))['assigned'][3];
            self::assertSame(['assignment',3], $card['_result_key']);
            self::assertSame($expected, $card['is_win']);
            self::assertSame($expected, app(\App\Services\Ppb\PublicPages\AnalystResults::class)->rows()->sole()->win);
            self::assertSame($expected, app(\App\Services\Ppb\Evaluation\LocalEvaluationData::class)->records()->sole()['is_win']);
            $this->check();
            Http::assertNothingSent();
        };
        $assertReaders($state);
        $this->assertDatabaseCount('ppb_pick_results', 1);
        $next = ($state + 1) % 3;
        self::assertSame(['is_win'=>$next,'source_type'=>'assignment','source_id'=>3],
            app(\App\Services\Ppb\PickResultToggle::class)->forAssignment(1,3));
        $assertReaders($next);
        $this->assertDatabaseHas('ppb_pick_results',['source_type'=>'legacy','source_id'=>99,'result_state'=>$state]);
    }

    public function test_automatic_legacy_result_does_not_block_judging_a_rewrite(): void
    {
        $this->rewriteImport();
        DB::table('ppb_pick_results')->insert(['game_id'=>1,'source_type'=>'legacy','source_id'=>99,
            'result_state'=>1,'actor_id'=>null]);
        Http::fakeSequence()->push([$this->row()]);
        $this->check();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('ppb_pick_results',['source_type'=>'assignment','source_id'=>3,'result_state'=>2]);
    }

    public function test_import_manual_reset_survives_rewrite_and_blocks_automatic_settlement(): void
    {
        $this->rewriteImport(true);
        $this->check();
        Http::assertNothingSent();
        $this->assertDatabaseHas('ppb_pick_results',['source_type'=>'assignment','source_id'=>3,'result_state'=>0,'actor_id'=>1]);
    }

    public function test_overlapping_command_skips_and_only_formally_returned_rows_are_judged(): void
    {
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'changes_requested']);
        $this->check();
        DB::table('ppb_submissions')->where('id',3)->update(['submitted_at'=>now()]);
        $lock = Cache::lock('ppb:auto-judge:running',7200);
        self::assertTrue($lock->get());
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('略過本次排程')->assertSuccessful();
        Http::assertNothingSent();
        self::assertTrue($lock->release());
        Http::fakeSequence()->push([$this->row()]);
        $this->check();
        $this->assertDatabaseHas('ppb_pick_results',['source_id'=>3,'result_state'=>1]);
        self::assertTrue(Cache::lock('ppb:auto-judge:running',1)->get());
    }

    public function test_version_conflict_during_locked_recheck_does_not_abort_next_game(): void
    {
        $second = (array) DB::table('ppb_games')->first();
        $second['id'] = 2;
        DB::table('ppb_games')->insert($second);
        $this->add(4,'大1.5');
        foreach (['ppb_submissions','ppb_assignments'] as $table) DB::table($table)->where('id',4)->update(['game_id'=>2]);
        $fired = false;
        DB::listen(function ($query) use (&$fired) {
            if (!$fired && DB::transactionLevel() && str_contains($query->sql, 'ppb_sport_fixtures')) {
                $fired = true;
                abort(409);
            }
        });
        Http::fakeSequence()->push([$this->row()]);
        $this->check();
        self::assertTrue($fired);
        $this->assertDatabaseCount('ppb_pick_results',1);
        $this->assertDatabaseHas('ppb_pick_results',['source_id'=>4,'result_state'=>1]);
    }
}
