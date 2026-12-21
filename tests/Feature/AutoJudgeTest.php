<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class AutoJudgeTest extends TestCase
{
    use LineBusinessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->businessDatabase();
        Http::preventStrayRequests();
        DB::statement('ALTER TABLE ppb_games ADD COLUMN fixture_id INTEGER');
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INTEGER PRIMARY KEY,starts_at DATETIME,sport TEXT,league TEXT,away_team TEXT,home_team TEXT)');
        DB::statement('CREATE TABLE ppb_evaluation_ratings (id INTEGER PRIMARY KEY,source_type TEXT,source_id INTEGER,result_state INTEGER)');
        DB::statement('CREATE TABLE IF NOT EXISTS ppb_accounts (id INTEGER PRIMARY KEY)');
        (require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        config(['ppb_schedule.jbot_token' => 'fake', 'ppb_line.gpt_api_key' => 'fake', 'cache.default' => 'array']);
        DB::table('ppb_games')->update(['fixture_id' => 1, 'notes' => '{"lottery_no":"1060"}']);
        DB::table('ppb_sport_fixtures')->insert(['id' => 1, 'starts_at' => '2026-12-31 11:00:00', 'sport' => '足球', 'league' => '英超', 'away_team' => '里茲聯', 'home_team' => '利物浦']);
        DB::table('ppb_submissions')->where('id', 3)->update(['status' => 'submitted', 'recommend_pick' => '推 不讓分 利物浦']);
    }

    private function row(): array
    {
        return ['league' => '英超', 'away' => '里茲聯', 'home' => '利物浦', 'status' => 'Final', 'result' => ['home' => ['score' => 2], 'away' => ['score' => 0]]];
    }

    private function check(): void
    {
        $this->artisan('ppb:auto-judge')->assertSuccessful();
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

    public function test_at_24_hours_last_check_and_afterwards_no_call(): void
    {
        Http::fake(['*' => Http::response([['status' => 'Live'] + $this->row()])]);
        $this->travel(20)->hours();
        $this->check();
        Http::assertSentCount(1);
        $this->travel(1)->seconds();
        $this->check();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('ppb_pick_results', 0);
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

    public function test_draw_ratio_corners_and_ambiguous_abstain_gpt_is_blind_and_capped(): void
    {
        config(['ppb_schedule.auto_judge_max_gpt_calls' => 1]);
        $this->add(4, '讓分0:1，利物浦0:1');
        $this->add(5, '角球 大10.5');
        $this->add(6, '未知一');
        $this->add(7, '未知二', 'bonus');
        $row = $this->row();
        $row['result']['away']['score'] = 2;
        Http::fake(['api.sportsbot.tech/*' => Http::response([$row]), 'api.openai.com/*' => Http::response([], 500)]);
        $this->check();
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && array_keys(json_decode($r['messages'][1]['content'], true)) === ['recommendation', 'league', 'away', 'home', 'play_type', 'play_value']);
        $this->assertDatabaseCount('ppb_pick_results', 0);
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
        DB::table('ppb_sport_fixtures')->update(['starts_at'=>'2026-12-28 10:00:00']);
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
}
