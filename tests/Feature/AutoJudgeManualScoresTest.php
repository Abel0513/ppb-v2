<?php

namespace Tests\Feature;

use App\Services\Ppb\Judging\JbotScoresClient;
use App\Services\Ppb\Judging\JudgingSlots;
use App\Services\Ppb\Judging\ManualSportResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class AutoJudgeManualScoresTest extends TestCase
{
    use LineBusinessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->businessDatabase();
        Sleep::fake(true, true);
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
        DB::statement('ALTER TABLE ppb_games ADD COLUMN fixture_id INTEGER');
        DB::statement('ALTER TABLE ppb_games ADD COLUMN matchup_mode TEXT');
        DB::statement('ALTER TABLE ppb_games ADD COLUMN league TEXT');
        DB::statement("ALTER TABLE ppb_games ADD COLUMN sport TEXT DEFAULT 'other'");
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INTEGER PRIMARY KEY,starts_at DATETIME,sport TEXT,league TEXT,away_team TEXT,home_team TEXT)');
        DB::statement('CREATE TABLE ppb_evaluation_ratings (id INTEGER PRIMARY KEY,source_type TEXT,source_id INTEGER,result_state INTEGER)');
        DB::statement('CREATE TABLE IF NOT EXISTS ppb_accounts (id INTEGER PRIMARY KEY)');
        (require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        config(['ppb_schedule.jbot_token' => 'synthetic', 'ppb_schedule.auto_judge_max_gpt_calls' => 0]);
        DB::table('ppb_games')->where('id', 1)->update(['fixture_id' => null, 'starts_at' => null, 'matchup_mode' => 'manual', 'sport' => 'other',
            'recommended_at' => '2026-12-21 08:00:00', 'league' => '義大利超級盃', 'away_team' => '拉齊歐', 'home_team' => '國際米蘭', 'matchup_text' => '義大利超級盃 拉齊歐@國際米蘭',
            'play_type' => 1, 'play_value' => '1:0', 'notes' => '{"lottery_no":"1060"}']);
        // League evidence from a different matchup. There is no matching local fixture.
        DB::table('ppb_sport_fixtures')->insert(['id' => 1, 'league' => '義大利超級盃', 'sport' => '足球', 'away_team' => 'other away', 'home_team' => 'other home', 'starts_at' => '2026-12-20 01:00:00']);
        DB::table('ppb_submissions')->where('id', 3)->update(['status' => 'submitted', 'recommend_pick' => '推 讓分1：0 拉齊歐']);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        parent::tearDown();
    }

    private function row(array $changes = []): array
    {
        return array_replace(['league' => '義大利超級盃', 'away' => '拉齊歐', 'home' => '國際米蘭', 'time' => '2026-12-22T04:00', 'status' => 'Final',
            'result' => ['away' => ['score' => 2], 'home' => ['score' => 1]]], $changes);
    }

    private function fakeRows(array $byDate): void
    {
        Http::fake(function ($request) use ($byDate) {
            self::assertSame(0, DB::transactionLevel(), 'No JBOT requests inside SQL transactions');

            return Http::response($byDate[$request['date']] ?? []);
        });
    }

    public function test_fixture_missing_but_unique_scores_select_and_settle_imported_recommendation_without_backfill(): void
    {
        DB::table('ppb_submissions')->where('id', 3)->update(['status' => 'legacy_imported', 'legacy_source_pick_id' => 99, 'recommend_pick' => null, 'content_body' => '{"_ppb_legacy_pick_v1":true}']);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id' => 99, 'game_id' => 1, 'kind' => 'pick', 'legacy_analyst_id' => 72, 'recommend_pick' => '推 讓分1：0 拉齊歐', 'legacy_is_win' => 0]);
        $before = DB::table('ppb_games')->get()->toJson();
        $archive = DB::table('ppb_legacy_pick_contents')->get()->toJson();
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('待判=1 已判=1')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['source_type' => 'legacy', 'source_id' => 99, 'result_state' => 1]);
        self::assertSame($before, DB::table('ppb_games')->get()->toJson());
        self::assertSame($archive, DB::table('ppb_legacy_pick_contents')->get()->toJson());
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => $r['sport'] === 'FTB' && $r['date'] === '2026-12-21');
    }

    public function test_unlinked_imported_recommendation_is_read_from_existing_schedule_display(): void
    {
        DB::table('ppb_submissions')->where('id', 3)->update(['assignment_id' => null, 'status' => 'legacy_imported', 'legacy_source_pick_id' => 99, 'recommend_pick' => null, 'content_body' => '{"_ppb_legacy_pick_v1":true}']);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id' => 99, 'game_id' => 1, 'kind' => 'pick', 'legacy_analyst_id' => 72, 'recommend_pick' => '推 讓分1：0，和局', 'legacy_is_win' => 0]);
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['source_type' => 'legacy', 'source_id' => 99, 'result_state' => 2]);
    }

    public static function missingMatches(): array
    {
        return [['none'], ['multiple'], ['across days'], ['not Final'], ['no time'], ['bad time'], ['reverse teams'], ['wrong league'], ['date only'], ['relative time']];
    }

    #[DataProvider('missingMatches')]
    public function test_missing_ambiguous_or_unverified_scores_never_settle_and_log_a_reason(string $case): void
    {
        $row = $this->row();
        $dates = ['2026-12-22' => [$row]];
        if ($case === 'none') {
            $dates = [];
        }
        if ($case === 'multiple') {
            $dates['2026-12-22'][] = $this->row(['time' => '2026-12-22T06:00']);
        }
        if ($case === 'across days') {
            $dates['2026-12-23'] = [$this->row(['time' => '2026-12-23T04:00'])];
        }
        if ($case === 'not Final') {
            $dates['2026-12-22'][0]['status'] = 'Live';
        }
        if ($case === 'no time') {
            unset($dates['2026-12-22'][0]['time']);
        }
        if ($case === 'bad time') {
            $dates['2026-12-22'][0]['time'] = '2026-02-30T01:00';
        }
        if ($case === 'date only') {
            $dates['2026-12-22'][0]['time'] = '2026-12-22';
        }
        if ($case === 'relative time') {
            $dates['2026-12-22'][0]['time'] = '2026-12-22T04:00 +1 day';
        }
        if ($case === 'reverse teams') {
            $dates['2026-12-22'][0] = array_replace($row, ['away' => $row['home'], 'home' => $row['away']]);
        }
        if ($case === 'wrong league') {
            $dates['2026-12-22'][0]['league'] = 'different';
        }
        Log::spy();
        $this->fakeRows($dates);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        Log::shouldHaveReceived('info')->withArgs(fn ($name, $data) => $name === 'ppb.auto_judge' && $data['gid'] === 1 && isset($data['reason']))->atLeast()->once();
    }

    public function test_ambiguous_local_fixture_ids_never_fall_back_to_remote_identity(): void
    {
        foreach ([2, 3] as $id) {
            DB::table('ppb_sport_fixtures')->insert(['id' => $id, 'league' => '義大利超級盃', 'sport' => '足球', 'away_team' => '拉齊歐', 'home_team' => '國際米蘭', 'starts_at' => '2026-12-21 20:00:00']);
        }
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        Http::assertNothingSent();
        self::assertNull(DB::table('ppb_games')->value('fixture_id'));
    }

    public function test_known_leagues_use_verified_evidence_unknown_or_conflicting_leagues_do_not_query(): void
    {
        $resolver = app(ManualSportResolver::class);
        self::assertSame('FTB', $resolver->resolve('英格蘭超級聯賽')); // Bundled verified fixture snapshot.
        self::assertSame('NBA', $resolver->resolve('美國職籃')); // Existing explicit league map.
        DB::table('ppb_sport_fixtures')->insert(['id' => 2, 'league' => '義大利超級盃', 'sport' => '籃球']);
        self::assertNull($resolver->resolve('義大利超級盃'));
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertNothingSent();
        DB::table('ppb_games')->update(['league' => 'unverified league']);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_owner_g61_g62_g63_score_identities_are_selected_without_matching_fixtures(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 02:00:00', 'Asia/Taipei'));
        DB::table('ppb_games')->update(['status' => 'cancelled']);
        // Owner-verified IDs/leagues/dates; teams are synthetic because the old teams were not supplied.
        foreach ([61 => ['中華職棒', '2026-05-02'], 69 => ['美國職棒', '2026-05-04'],
            160 => ['美國職棒', '2026-06-02'], 224 => ['美國職棒', '2026-06-23'],
            442 => ['日本職棒', '2026-09-02'], 605 => ['美國職籃', '2026-10-25'], 636 => ['美國職籃', '2026-11-04']] as $oldId => [$oldLeague, $date]) {
            $old = (array) DB::table('ppb_games')->where('id', 1)->first();
            $old = array_replace($old, ['id' => $oldId, 'status' => 'scheduled', 'league' => $oldLeague,
                'recommended_at' => $date.' 08:00:00', 'away_team' => 'synthetic away '.$oldId, 'home_team' => 'synthetic home '.$oldId,
                'matchup_text' => $oldLeague.' synthetic away '.$oldId.'@synthetic home '.$oldId]);
            DB::table('ppb_games')->insert($old);
            DB::table('ppb_assignments')->insert(['id' => $oldId, 'game_id' => $oldId, 'current_analyst_id' => 7, 'kind' => 'pick', 'slot_no' => 1, 'status' => 'active']);
            DB::table('ppb_submissions')->insert(['id' => $oldId, 'game_id' => $oldId, 'assignment_id' => $oldId, 'submitted_analyst_id' => 7, 'kind' => 'pick', 'status' => 'submitted', 'recommend_pick' => '推 兩隊是否都進球，是']);
        }
        $rows = [];
        foreach ([
            777 => ['英格蘭超級聯賽', '阿斯頓維拉', '切爾西', '04:00', 'FTB', 2, 0],
            778 => ['美國職籃', '紐約尼克', '克里夫蘭騎士', '08:00', 'NBA', 100, 107],
            779 => ['美國職籃', '印第安那溜馬', '洛杉磯湖人', '11:00', 'NBA', 108, 109],
        ] as $id => [$league,$away,$home,$time,$sport,$awayScore,$homeScore]) {
            $game = (array) DB::table('ppb_games')->first();
            $game['id'] = $id;
            $game['status'] = 'scheduled';
            $game['league'] = $league;
            $game['away_team'] = $away;
            $game['home_team'] = $home;
            $game['matchup_text'] = "$league $away@$home";
            DB::table('ppb_games')->insert($game);
            DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => $id, 'current_analyst_id' => 7, 'kind' => 'pick', 'slot_no' => 1, 'status' => 'active']);
            // This owner-supplied text is only a formal-row marker here; actual G61–63 picks were not supplied.
            DB::table('ppb_submissions')->insert(['id' => $id, 'game_id' => $id, 'assignment_id' => $id, 'submitted_analyst_id' => 7, 'kind' => 'pick', 'status' => 'submitted', 'recommend_pick' => '推 兩隊是否都進球，是']);
            $rows[$sport][] = ['league' => $league, 'away' => $away, 'home' => $home, 'time' => '2026-12-22T'.$time, 'status' => 'Final', 'result' => ['away' => ['score' => $awayScore], 'home' => ['score' => $homeScore]]];
        }
        Http::fake(fn ($r) => Http::response($r['date'] === '2026-12-22' ? ($rows[$r['sport']] ?? []) : []));
        $slots = app(JudgingSlots::class);
        self::assertSame([777, 778, 779], $slots->eligible()->all());
        foreach ([777 => [2, 0], 778 => [100, 107], 779 => [108, 109]] as $id => [$away,$home]) {
            $slot = $slots->snapshot($id)[$id];
            self::assertNull($slot['context']['fixture']);
            self::assertSame($away, $slot['context']['manual_score']['result']['away']['score']);
            self::assertSame($home, $slot['context']['manual_score']['result']['home']['score']);
        }
        Http::assertSentCount(6); // Cold cache: FTB/NBA × three dates; seven old games never query.
        Http::assertNotSent(fn ($r) => $r['date'] < '2026-12-21' || ! in_array($r['sport'], ['FTB', 'NBA'], true));
        foreach ([61, 69, 160, 224, 442, 605, 636] as $oldId) {
            self::assertSame([], $slots->snapshot($oldId));
        }
        Http::assertSentCount(6);
    }

    public function test_all_g66_verbatim_picks_settle_but_existing_bonus_result_is_untouched(): void
    {
        config(['ppb_schedule.auto_judge_max_gpt_calls' => 20, 'ppb_line.gpt_api_key' => 'synthetic']);
        $texts = ['推 讓分1：0 拉齊歐', '推 讓分1：0，和局', '推 讓分1:0，和局1:0', '推 讓分1：0 國際米蘭1：0', '推 讓分1:0，國際米蘭1:0', '推 兩隊是否都進球，是'];
        foreach ($texts as $i => $text) {
            $id = $i + 3;
            if ($i) {
                DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => 1, 'current_analyst_id' => 7, 'kind' => $i === 5 ? 'bonus' : 'pick', 'slot_no' => $i + 1, 'status' => 'active']);
                DB::table('ppb_submissions')->insert(['id' => $id, 'game_id' => 1, 'assignment_id' => $id, 'submitted_analyst_id' => 7, 'kind' => $i === 5 ? 'bonus' : 'pick', 'status' => 'submitted', 'recommend_pick' => $text]);
            } else {
                DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => $text]);
            }
        }
        DB::table('ppb_pick_results')->insert(['game_id' => 1, 'source_type' => 'assignment', 'source_id' => 8, 'result_state' => 1]);
        $before = DB::table('ppb_pick_results')->where('source_id', 8)->first();
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('已判=5')->assertSuccessful();
        foreach ([3 => 1, 4 => 2, 5 => 2, 6 => 2, 7 => 2, 8 => 1] as $id => $state) {
            $this->assertDatabaseHas('ppb_pick_results', ['source_type' => 'assignment', 'source_id' => $id, 'result_state' => $state]);
        }
        self::assertEquals($before, DB::table('ppb_pick_results')->where('source_id', 8)->first());
        Http::assertSentCount(3);
    }

    public function test_mismatched_ratio_stays_unsettled_without_generic_gpt_calls(): void
    {
        config(['ppb_schedule.auto_judge_max_gpt_calls' => 20, 'ppb_line.gpt_api_key' => 'synthetic']);
        DB::table('ppb_games')->update(['play_value' => '2:0']);
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'openai.com'));
    }

    public function test_same_sport_day_is_shared_and_existing_daily_cap_still_blocks_http(): void
    {
        $game = (array) DB::table('ppb_games')->first();
        $game['id'] = 2;
        DB::table('ppb_games')->insert($game);
        DB::table('ppb_assignments')->insert(['id' => 4, 'game_id' => 2, 'current_analyst_id' => 7, 'kind' => 'pick', 'slot_no' => 1, 'status' => 'active']);
        DB::table('ppb_submissions')->insert(['id' => 4, 'assignment_id' => 4, 'game_id' => 2, 'submitted_analyst_id' => 7, 'kind' => 'pick', 'status' => 'submitted', 'recommend_pick' => '推 讓分1：0，和局']);
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertDatabaseCount('ppb_pick_results', 2);
        self::assertSame(3, Cache::get('ppb:jbot:daily:2026-12-23'));
        DB::table('ppb_pick_results')->delete();
        Cache::flush(); // A cold cache still respects the shared paid-plan cap.
        Cache::put('ppb:jbot:daily:2026-12-23', 300);
        Http::fake();
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('手動比對服務異常=2')->assertFailed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_write_rechecks_window_binding_identity_and_uses_no_network_inside_transaction(): void
    {
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        $slots = app(JudgingSlots::class);
        $slot = $slots->snapshot(1)[3];
        $count = count(Http::recorded());
        $this->travel(15)->days();
        self::assertFalse($slots->store(1, 3, $slot, 1));
        self::assertCount($count, Http::recorded());
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    private function primedBoundary(int $age): JudgingSlots
    {
        $start = now('UTC')->toImmutable()->subSeconds($age);
        $recommended = $start->subHour();
        DB::table('ppb_games')->update(['recommended_at' => $recommended]);
        $date = $start->tz('Asia/Taipei')->toDateString();
        $this->fakeRows([$date => [$this->row(['time' => $start->tz('Asia/Taipei')->format('Y-m-d\TH:i:s')])]]);
        $scores = app(JbotScoresClient::class);
        for ($day = $recommended->tz('Asia/Taipei')->startOfDay(); $day->lte(now('UTC')->toImmutable()->subHours(4)->tz('Asia/Taipei')->startOfDay()); $day = $day->addDay()) {
            Cache::forget('ppb:jbot:last-call'); // Prime cache without advancing the exact boundary clock.
            $scores->day('FTB', $day->toDateString());
        }
        $slots = app(JudgingSlots::class);
        $slots->eligible($scores);

        return $slots;
    }

    public static function boundaryCases(): array
    {
        return [[14400, true], [14399, false], [14 * 86400 - 3601, true], [14 * 86400, false], [14 * 86400 + 1, false]];
    }

    #[DataProvider('boundaryCases')]
    public function test_manual_score_window_uses_actual_kickoff_including_both_boundaries(int $age, bool $allowed): void
    {
        $slots = $this->primedBoundary($age);
        $before = count(Http::recorded());
        $snapshot = $slots->snapshot(1);
        self::assertSame($allowed, isset($snapshot[3]));
        if ($allowed) {
            self::assertTrue($slots->store(1, 3, $snapshot[3], 1));
        } else {
            $this->assertDatabaseCount('ppb_pick_results', 0);
        }
        self::assertCount($before, Http::recorded());
    }

    public function test_remote_history_admission_is_rechecked_before_write_when_recommendation_crosses_fourteen_days(): void
    {
        $slots = $this->primedBoundary(14 * 86400 - 3601);
        $snapshot = $slots->snapshot(1)[3];
        $before = count(Http::recorded());
        $this->travel(2)->seconds();
        self::assertFalse($slots->store(1, 3, $snapshot, 1));
        self::assertCount($before, Http::recorded());
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_daily_scan_has_no_per_run_request_cap_and_obeys_shared_interval(): void
    {
        DB::table('ppb_games')->update(['recommended_at' => now('UTC')->subDays(13)]);
        $date = now('UTC')->subDay()->tz('Asia/Taipei')->toDateString();
        $times = [];
        $row = $this->row(['time' => now('UTC')->subDay()->tz('Asia/Taipei')->format('Y-m-d\TH:i:s')]);
        Http::fake(function ($r) use ($date, $row, &$times) {
            $times[] = now('UTC')->timestamp;

            return Http::response($r['date'] === $date ? [$row] : []);
        });
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 1);
        Http::assertSentCount(14);
        for ($i = 1; $i < count($times); $i++) {
            self::assertSame(8, $times[$i] - $times[$i - 1]);
        }
    }

    public function test_no_per_run_call_cap_for_multiple_recent_sports(): void
    {
        $times = [];
        Http::fake(function () use (&$times) {
            $times[] = now('UTC')->timestamp;

            return Http::response([]);
        });
        $recommended = now('UTC')->toImmutable()->subDays(13);
        foreach (['FTB', 'NBA'] as $sport) {
            self::assertSame('no exact manual score match', (new JbotScoresClient)->manual(array_replace($this->remoteIdentity(), ['sport' => $sport]), $recommended, null)['error']);
        }
        Http::assertSentCount(28); // 14 complete dates × two sports, with no arbitrary per-run ceiling.
        for ($i = 1; $i < count($times); $i++) {
            self::assertSame(8, $times[$i] - $times[$i - 1]);
        }
    }

    public function test_recent_recommendation_admission_includes_exactly_fourteen_days_but_not_one_second_earlier(): void
    {
        $now = now('UTC')->toImmutable();
        self::assertNull(JbotScoresClient::historyGapReason($now->subDays(14)));
        self::assertNotNull(JbotScoresClient::historyGapReason($now->subDays(14)->subSecond()));
        DB::table('ppb_games')->update(['recommended_at' => $now->subDays(14)->subSecond()]);
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        Log::spy();
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        Log::shouldHaveReceived('info')->withArgs(fn ($name, $data) => $name === 'ppb.auto_judge'
            && ($data['reason'] ?? null) === 'manual history uniqueness unproven before judging window')->atLeast()->once();
    }

    public static function remotePreflightCases(): array
    {
        return [['expired'], ['too soon'], ['future'], ['no number'], ['blank number'], ['placeholder']];
    }

    #[DataProvider('remotePreflightCases')]
    public function test_remote_preflight_rejects_explicit_window_and_missing_number_without_http(string $case): void
    {
        $change = match ($case) {
            'expired' => ['starts_at' => now('UTC')->subDays(15)],
            'too soon' => ['starts_at' => now('UTC')->subHours(3)],
            'future' => ['starts_at' => now('UTC')->addDay()],
            'no number' => ['notes' => '{}'],
            'blank number' => ['notes' => '{"lottery_no":"   "}'],
            default => ['notes' => '{"lottery_no":"8888"}'],
        };
        DB::table('ppb_games')->update($change);
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        self::assertSame([], app(JudgingSlots::class)->eligible()->all());
        self::assertSame([], app(JudgingSlots::class)->snapshot(1));
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public static function localRejections(): array
    {
        return [['league'], ['explicit time'], ['unknown time'], ['before recommendation']];
    }

    #[DataProvider('localRejections')]
    public function test_existing_but_rejected_local_identity_never_uses_remote_fallback(string $case): void
    {
        $fixture = ['id' => 2, 'league' => '義大利超級盃', 'sport' => '足球', 'away_team' => '拉齊歐', 'home_team' => '國際米蘭', 'starts_at' => '2026-12-21 20:00:00'];
        if ($case === 'league') {
            $fixture['league'] = 'different league';
        }
        if ($case === 'explicit time') {
            DB::table('ppb_games')->update(['starts_at' => '2026-12-21 21:00:00']);
        }
        if ($case === 'unknown time') {
            $fixture['starts_at'] = null;
        }
        if ($case === 'before recommendation') {
            $fixture['starts_at'] = '2026-12-20 01:00:00';
        }
        DB::table('ppb_sport_fixtures')->insert($fixture);
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        self::assertSame([], app(JudgingSlots::class)->eligible()->all());
        self::assertSame([], app(JudgingSlots::class)->snapshot(1));
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    private function remoteIdentity(): array
    {
        return ['sport' => 'FTB', 'league' => '義大利超級盃', 'away' => '拉齊歐', 'home' => '國際米蘭'];
    }

    public function test_completed_day_survives_next_hour_but_empty_past_day_is_refetched(): void
    {
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        $recommended = CarbonImmutable::parse('2026-12-21 08:00:00', 'UTC');
        self::assertArrayHasKey('score', (new JbotScoresClient)->manual($this->remoteIdentity(), $recommended, null));
        Http::assertSentCount(3);
        $this->travel(1)->hours();
        self::assertArrayHasKey('score', (new JbotScoresClient)->manual($this->remoteIdentity(), $recommended, null));
        Http::assertSentCount(5); // Completed Dec22 remains cached; empty Dec21 and open Dec23 refresh.
        self::assertSame(1, count(Http::recorded(fn ($r) => $r['date'] === '2026-12-22')));
        self::assertSame(2, count(Http::recorded(fn ($r) => $r['date'] === '2026-12-21')));
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_closed_day_empty_success_expires_and_later_final_is_settled_by_next_schedule(): void
    {
        $closedDayCalls = 0;
        Http::fake(function ($request) use (&$closedDayCalls) {
            return Http::response($request['date'] === '2026-12-22' && ++$closedDayCalls > 1 ? [$this->row()] : []);
        });
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        Http::assertSentCount(3);
        $this->travel(60)->seconds();
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        Http::assertSentCount(3); // A new command still shares the bounded five-minute empty response.
        $this->travel(241)->seconds();
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('已判=1')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['source_type' => 'assignment', 'source_id' => 3, 'result_state' => 1]);
        self::assertSame(2, $closedDayCalls);
        Http::assertSentCount(6);
    }

    public function test_legacy_thirty_day_empty_entry_is_ignored_without_evicting_completed_days(): void
    {
        Cache::put('ppb:auto-judge:scores:v1:FTB:2026-12-22', ['rows' => []], 30 * 86400);
        Cache::put('ppb:auto-judge:scores:v1:FTB:2026-12-21', ['rows' => [$this->row(['time' => '2026-12-21T04:00'])]], 30 * 86400);
        Http::fake(fn () => Http::response([$this->row()]));
        $day = (new JbotScoresClient)->day('FTB', '2026-12-22', false, true);
        self::assertSame('Final', $day['rows'][0]['status']);
        Http::assertSentCount(1);
        $retained = (new JbotScoresClient)->day('FTB', '2026-12-21', false, true);
        self::assertSame('2026-12-21T04:00', $retained['rows'][0]['time']);
        Http::assertSentCount(1);
    }

    public function test_non_final_day_refreshes_after_five_minutes_then_retains_final_for_thirty_days(): void
    {
        $date = '2026-12-22';
        Http::fakeSequence()->push([$this->row(['status' => 'Live'])])->push([$this->row()])->push([$this->row()]);
        self::assertSame('Live', (new JbotScoresClient)->day('FTB', $date, false, true)['rows'][0]['status']);
        $this->travel(60)->seconds();
        self::assertSame('Live', (new JbotScoresClient)->day('FTB', $date, false, true)['rows'][0]['status']);
        Http::assertSentCount(1);
        $this->travel(301)->seconds();
        self::assertSame('Final', (new JbotScoresClient)->day('FTB', $date, false, true)['rows'][0]['status']);
        Http::assertSentCount(2);
        $this->travel(29)->days();
        (new JbotScoresClient)->day('FTB', $date, false, true);
        Http::assertSentCount(2);
        $this->travel(2)->days();
        (new JbotScoresClient)->day('FTB', $date, false, true);
        Http::assertSentCount(3);
    }

    public function test_error_days_are_not_absence_and_are_retried_after_taipei_midnight(): void
    {
        Http::fakeSequence()->push([], 500)->push([$this->row()]);
        $first = (new JbotScoresClient)->day('FTB', '2026-12-22', false, true);
        self::assertSame('JBOT HTTP 500', $first['error']);
        self::assertArrayNotHasKey('rows', $first);
        $this->travel(1)->hours();
        self::assertSame($first, (new JbotScoresClient)->day('FTB', '2026-12-22', false, true));
        Http::assertSentCount(1);
        $this->travelTo(now('Asia/Taipei')->toImmutable()->addDay()->startOfDay());
        self::assertArrayHasKey('rows', (new JbotScoresClient)->day('FTB', '2026-12-22', false, true));
        Http::assertSentCount(2);
    }

    public static function paidDayErrors(): array
    {
        return [['invalid'], ['http'], ['timeout']];
    }

    #[DataProvider('paidDayErrors')]
    public function test_paid_errors_survive_next_hour_and_never_turn_into_an_empty_success(string $case): void
    {
        DB::table('ppb_games')->update(['recommended_at' => '2026-12-22 00:00:00']);
        Http::fake(function () use ($case) {
            if ($case === 'timeout') {
                throw new ConnectionException('synthetic error 28');
            }

            return $case === 'http' ? Http::response([], 503) : Http::response(['unexpected' => 'envelope']);
        });
        $first = (new JbotScoresClient)->day('FTB', '2026-12-22', false, true);
        self::assertTrue($first['service_error']);
        self::assertArrayNotHasKey('rows', $first);
        $used = Cache::get('ppb:jbot:daily:2026-12-23');
        self::assertSame(1, $used);
        $this->travel(1)->hours();
        self::assertSame($first, (new JbotScoresClient)->day('FTB', '2026-12-22', false, true));
        self::assertSame($first, (new JbotScoresClient)->day('FTB', '2026-12-22')); // Bound lookup cannot re-buy the same failure.
        self::assertSame($used, Cache::get('ppb:jbot:daily:2026-12-23'));
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('手動比對服務異常=1')->assertFailed();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        self::assertSame(1, Cache::get('ppb:jbot:daily:2026-12-23'));
    }

    public function test_file_cache_keeps_typed_failure_across_fresh_cache_store_instances(): void
    {
        $old = Cache::getDefaultDriver();
        $path = storage_path('framework/testing/auto-judge-errors-'.uniqid());
        config(['cache.stores.auto_judge_file' => ['driver' => 'file', 'path' => $path, 'lock_path' => $path]]);
        Http::fake(fn () => Http::response(['unexpected' => 'envelope']));
        try {
            Cache::setDefaultDriver('auto_judge_file');
            $first = (new JbotScoresClient)->day('FTB', '2026-12-22', false, true);
            self::assertSame('invalid JBOT response', $first['error']);
            Cache::purge('auto_judge_file');
            $this->travel(1)->hours();
            self::assertSame($first, (new JbotScoresClient)->day('FTB', '2026-12-22', false, true));
            Http::assertSentCount(1);
            self::assertSame(1, Cache::get('ppb:jbot:daily:2026-12-23'));
        } finally {
            Cache::setDefaultDriver($old);
            Cache::purge('auto_judge_file');
            File::deleteDirectory($path);
        }
        self::assertDirectoryDoesNotExist($path);
    }

    public function test_old_recommendation_is_unproven_not_inferred_expired_even_if_a_recent_match_exists(): void
    {
        $recommended = CarbonImmutable::parse('2026-05-01 01:00:00', 'UTC');
        // A partial recent-day cache is also insufficient; do not reinterpret its one row as unique.
        Cache::put('ppb:auto-judge:scores:v1:FTB:2026-12-22', ['rows' => [$this->row()]], 86400);
        // Neither the old match nor a recent rematch may be used without the complete history proof.
        $this->fakeRows(['2026-05-02' => [$this->row(['time' => '2026-05-02T04:00'])], '2026-12-22' => [$this->row()]]);
        foreach ([null, CarbonImmutable::parse('2026-12-22T04:00', 'Asia/Taipei')] as $explicit) {
            self::assertSame('manual history uniqueness unproven before judging window', (new JbotScoresClient)->manual($this->remoteIdentity(), $recommended, $explicit)['error']);
        }
        $this->travel(1)->hours();
        self::assertArrayHasKey('error', (new JbotScoresClient)->manual($this->remoteIdentity(), $recommended, null));
        Http::assertNothingSent();
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_cold_old_history_never_spends_quota_even_when_all_historical_days_would_fail(): void
    {
        $recommended = now('UTC')->toImmutable()->subDays(310);
        Http::fake(fn () => Http::response(['unexpected' => 'invalid scores envelope']));
        self::assertSame('manual history uniqueness unproven before judging window', (new JbotScoresClient)->manual($this->remoteIdentity(), $recommended, null)['error']);
        $this->travel(1)->days();
        self::assertArrayHasKey('error', (new JbotScoresClient)->manual($this->remoteIdentity(), $recommended, null));
        Http::assertNothingSent();
        self::assertNull(Cache::get('ppb:jbot:daily:2026-12-23'));
        self::assertNull(Cache::get('ppb:jbot:daily:2026-12-24'));
    }

    public function test_next_hour_command_can_settle_previously_non_final_game(): void
    {
        $calls = 0;
        Http::fake(function ($request) use (&$calls) {
            return Http::response($request['date'] === '2026-12-22'
                ? [$this->row(['status' => ++$calls === 1 ? 'Live' : 'Final'])] : []);
        });
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        $this->travel(1)->hours();
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 1]);
        self::assertSame(2, $calls);
        Http::assertSentCount(6);
    }

    public static function localFirstCases(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('localFirstCases')]
    public function test_bound_or_resolvable_local_game_is_settled_before_any_remote_history_discovery(bool $bound): void
    {
        $game = (array) DB::table('ppb_games')->first();
        $game['id'] = 2;
        $game['fixture_id'] = $bound ? 1 : null;
        $game['matchup_mode'] = $bound ? 'fixture' : 'manual';
        $game['away_team'] = 'other away';
        $game['home_team'] = 'other home';
        $game['matchup_text'] = '義大利超級盃 other away@other home';
        DB::table('ppb_sport_fixtures')->where('id', 1)->update(['starts_at' => '2026-12-22 01:00:00']);
        DB::table('ppb_games')->insert($game);
        DB::table('ppb_assignments')->insert(['id' => 4, 'game_id' => 2, 'current_analyst_id' => 7, 'kind' => 'pick', 'slot_no' => 1, 'status' => 'active']);
        DB::table('ppb_submissions')->insert(['id' => 4, 'assignment_id' => 4, 'game_id' => 2, 'submitted_analyst_id' => 7, 'kind' => 'pick', 'status' => 'submitted', 'recommend_pick' => '推 兩隊是否都進球，是']);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 2) {
                $this->assertDatabaseHas('ppb_pick_results', ['game_id' => 2, 'result_state' => 1]);
            }

            return Http::response([$this->row(['away' => 'other away', 'home' => 'other home'])]);
        });
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['game_id' => 2, 'result_state' => 1]);
    }

    public static function concurrentChanges(): array
    {
        return [['binding'], ['fixture'], ['sport'], ['recommendation'], ['number'], ['reset'], ['cancelled']];
    }

    #[DataProvider('concurrentChanges')]
    public function test_manual_write_does_not_overwrite_changed_identity_or_manual_result(string $change): void
    {
        $this->fakeRows(['2026-12-22' => [$this->row()]]);
        $slots = app(JudgingSlots::class);
        $snapshot = $slots->snapshot(1)[3];
        $before = count(Http::recorded());
        if ($change === 'binding') {
            DB::table('ppb_games')->update(['fixture_id' => 1]);
        }
        if ($change === 'fixture') {
            DB::table('ppb_sport_fixtures')->update(['league' => '義大利超級盃', 'away_team' => '拉齊歐', 'home_team' => '國際米蘭', 'starts_at' => $snapshot['context']['start']]);
        }
        if ($change === 'sport') {
            DB::table('ppb_sport_fixtures')->update(['sport' => '籃球']);
        }
        if ($change === 'recommendation') {
            DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => '推 讓分1：0 國際米蘭1：0']);
        }
        if ($change === 'number') {
            DB::table('ppb_games')->update(['notes' => '{"lottery_no":"1061"}']);
        }
        if ($change === 'reset') {
            DB::table('ppb_pick_results')->insert(['game_id' => 1, 'source_type' => 'assignment', 'source_id' => 3, 'result_state' => 0]);
        }
        if ($change === 'cancelled') {
            DB::table('ppb_games')->update(['status' => 'cancelled']);
        }
        self::assertFalse($slots->store(1, 3, $snapshot, 1));
        self::assertCount($before, Http::recorded());
        $this->assertDatabaseCount('ppb_pick_results', $change === 'reset' ? 1 : 0);
    }

    public function test_cancelled_missing_or_duplicate_submissions_and_existing_reset_skip_before_paid_discovery(): void
    {
        DB::table('ppb_pick_results')->insert(['game_id' => 1, 'source_type' => 'assignment', 'source_id' => 3, 'result_state' => 0]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertNothingSent();
        DB::table('ppb_pick_results')->delete();
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => '']);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertNothingSent();
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => '推 讓分1：0 拉齊歐']);
        $row = (array) DB::table('ppb_submissions')->where('id', 3)->first();
        $row['id'] = 4;
        DB::table('ppb_submissions')->insert($row);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertNothingSent();
        DB::table('ppb_submissions')->where('id', 4)->delete();
        DB::table('ppb_games')->update(['status' => 'cancelled']);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertNothingSent();
    }
}
