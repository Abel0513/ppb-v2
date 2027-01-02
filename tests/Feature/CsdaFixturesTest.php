<?php

namespace Tests\Feature;

use App\Services\Ppb\Fixtures\FixtureImport;
use App\Services\Ppb\Fixtures\SettlementWindow;
use App\Services\Ppb\Judging\FinalScoreJudge;
use App\Services\Ppb\Judging\JbotScoresClient;
use App\Services\Ppb\Substitute\Form;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

final class CsdaFixturesTest extends TestCase
{
    use LineBusinessFixture;

    private const URL = '/api/csda/fixtures?date=2026-12-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->businessDatabase();
        Sleep::fake(true, true);
        Http::preventStrayRequests();
        DB::statement('ALTER TABLE ppb_games ADD COLUMN fixture_id INTEGER');
        DB::statement('ALTER TABLE ppb_games ADD COLUMN matchup_mode TEXT');
        DB::statement('ALTER TABLE ppb_games ADD COLUMN league TEXT');
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INTEGER PRIMARY KEY,starts_at DATETIME,sport TEXT,league TEXT,away_team TEXT,home_team TEXT,updated_at DATETIME)');
        DB::statement('CREATE TABLE ppb_evaluation_ratings (id INTEGER PRIMARY KEY,source_type TEXT,source_id INTEGER,result_state INTEGER)');
        DB::statement('CREATE TABLE IF NOT EXISTS ppb_accounts (id INTEGER PRIMARY KEY)');
        (require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        (require database_path('migrations/2027_01_02_000048_create_ppb_fixture_results.php'))->up();
        config(['ppb_csda.token' => 'synthetic', 'ppb_csda.ips' => [], 'ppb_schedule.jbot_token' => 'fake', 'cache.default' => 'array']);
        DB::table('ppb_games')->update(['fixture_id' => 1, 'notes' => '{"lottery_no":"1060"}']);
        DB::table('ppb_sport_fixtures')->insert(['id' => 1, 'starts_at' => '2026-12-31 10:00:00', 'sport' => '足球', 'league' => '英超', 'away_team' => '里茲聯', 'home_team' => '利物浦', 'updated_at' => '2026-12-30 00:00:00']);
        DB::table('ppb_submissions')->where('id', 3)->update(['status' => 'submitted', 'recommend_pick' => '推 不讓分 利物浦']);
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        parent::tearDown();
    }

    private function row(int $home = 2): array
    {
        return ['time' => '2026-12-31T10:00:00Z', 'league' => '英超', 'away' => '里茲聯', 'home' => '利物浦',
            'status' => 'Final', 'result' => ['away' => ['score' => 1], 'home' => ['score' => $home]]];
    }

    public function test_fixture_commands_skip_concurrent_runs_and_release_their_own_lock(): void
    {
        Http::fake();
        foreach (['ppb:csda-fixtures', 'ppb:jbot-recheck-finals', 'ppb:csda-fixtures-backfill'] as $command) {
            $key = 'ppb:command:'.$command;
            $running = Cache::lock($key, 60);
            $this->assertTrue($running->get());
            $this->artisan($command)->expectsOutputToContain('略過重複執行')->assertSuccessful();
            $this->assertTrue($running->release());
        }
        $this->artisan('ppb:csda-fixtures-backfill --cache-only')->assertSuccessful();
        $this->assertTrue(Cache::lock('ppb:command:ppb:csda-fixtures-backfill', 60)->get());
        Http::assertNothingSent();
    }

    public function test_only_local_bearer_can_read_and_reads_never_fetch(): void
    {
        Http::fake();
        DB::table('ppb_games')->update(['notes' => '{"lottery_no":8888}']);
        $this->getJson(self::URL)->assertForbidden();
        $this->withToken('wrong')->getJson(self::URL)->assertForbidden();
        config(['ppb_csda.token' => '']);
        $this->withToken('synthetic')->getJson(self::URL)->assertForbidden();
        config(['ppb_csda.token' => 'synthetic']);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->withHeader('X-Forwarded-For', '127.0.0.1')->getJson(self::URL)->assertForbidden();
        config(['ppb_csda.ips' => ['192.0.2.1']]);
        $this->getJson(self::URL)->assertOk()->assertJsonCount(1, 'fixtures')->assertJsonPath('fixtures.0.lottery_no', null);
        $this->getJson(self::URL.'&updated_since=2027-01-01T00:00:00Z')->assertJsonCount(0, 'fixtures');
        $this->getJson('/api/csda/fixtures?date=2026-02-31')->assertUnprocessable();
        $this->getJson(self::URL.'&updated_since=now')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_fresh_day_corrects_each_pick_with_audit_without_touching_manual_override(): void
    {
        foreach ([4 => '推 不讓分 里茲聯', 5 => '推 大2.5', 6 => '推 大1'] as $id => $text) {
            $kind = $id === 4 ? 'bonus' : 'pick';
            DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => 1, 'current_analyst_id' => 8, 'kind' => $kind, 'slot_no' => $id === 4 ? 1 : $id - 3, 'status' => 'active']);
            DB::table('ppb_submissions')->insert(['id' => $id, 'game_id' => 1, 'assignment_id' => $id, 'submitted_analyst_id' => 8, 'kind' => $kind, 'status' => 'submitted', 'recommend_pick' => $text]);
        }
        Http::fakeSequence()->push([$this->row()])->push([$this->row(0)])->push([$this->row(0)]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_fixture_decisions', 4);
        $this->assertDatabaseCount('ppb_fixture_results', 1);
        DB::table('ppb_pick_results')->where('source_id', 5)->update(['revision' => 2, 'result_state' => 0]);
        $this->travel(1)->minutes();
        foreach ([1, 2] as $i) {
            (new JbotScoresClient)->fetch('FTB', '2026-12-31', history: true);
        }
        $this->assertDatabaseCount('ppb_fixture_results', 2);
        $this->assertDatabaseCount('ppb_fixture_decisions', 7);
        $this->assertDatabaseHas('ppb_fixture_decisions', ['assignment_id' => 3, 'before_state' => 1, 'after_state' => 2]);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 4, 'result_state' => 1]);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 5, 'result_state' => 0, 'revision' => 2]);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 6, 'result_state' => 0]);
        $this->withToken('synthetic')->getJson('/api/csda/fixtures?updated_since=2026-12-31T15:00:00Z')
            ->assertOk()->assertJsonPath('fixtures.0.result_version', 2)->assertJsonPath('fixtures.0.score.home', 0);
        $this->getJson('/api/csda/fixtures?fixture_ids=f:1')->assertJsonCount(1, 'fixtures');
        Http::assertSentCount(3);
    }

    public function test_report_pages_use_loopback_and_fetch_one_day_for_report_only_fixtures_at_four_hours(): void
    {
        $url = 'https://csdatw.xyz/index.php/Internal/Csda/report-fixtures';
        config(['ppb_csda.report_url' => $url, 'ppb_csda.report_token' => 'synthetic', 'ppb_csda.report_resolve' => '127.0.0.1']);
        $event = ['event_key' => 'event-v2-1087', 'sport' => '籃球', 'league' => '韓國職籃', 'away_team' => 'KCC宙斯',
            'home_team' => '高陽天槍', 'starts_at' => '2027-01-02T05:00:00Z', 'updated_at' => '2027-01-01T00:00:00Z'];
        $other = ['event_key' => 'second', 'away_team' => '甲', 'home_team' => '乙'] + $event;
        $calls = [];
        Http::fake(function ($request, $options) use (&$calls, $url, $event, $other) {
            if (str_starts_with($request->url(), $url.'?')) {
                $calls[] = [$request, $options];
                return Http::response(isset($request['cursor'])
                    ? ['items' => [$other], 'next_cursor' => null, 'through' => '2027-01-02T09:00:00Z']
                    : ['items' => [$event], 'next_cursor' => 'a+b/=', 'through' => '2027-01-02T09:00:00Z']);
            }
            $row = ['league' => '韓國職籃', 'away' => 'KCC宙斯', 'home' => '高陽天槍', 'time' => '13:00'] + $this->row();
            return Http::response([$row, ['away' => '甲', 'home' => '乙'] + $row]);
        });
        $this->travelTo(now()->parse('2027-01-02T08:59:59Z'));
        $cmd = 'ppb:csda-fixtures --date=2027-01-02 --updated-since=2027-01-01T00:00:00Z';
        $this->artisan($cmd)->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('ppb_fixture_events', 2);
        foreach ($calls as $index => [$request, $options]) {
            $query = ['date' => '2027-01-02', 'limit' => '100', 'updated_since' => '2027-01-01T00:00:00Z'];
            if ($index) {
                $query['cursor'] = 'a+b/=';
            }
            self::assertEquals($query, $request->data());
            self::assertTrue($request->hasHeader('Host', 'csdatw.xyz'));
            self::assertTrue($request->hasHeader('Authorization', 'Bearer synthetic'));
            self::assertSame(['csdatw.xyz:443:127.0.0.1'], $options['curl'][CURLOPT_RESOLVE]);
            self::assertTrue($options['verify']);
            self::assertFalse($options['allow_redirects']);
        }
        $this->travel(1)->seconds();
        $this->artisan($cmd)->assertSuccessful();
        $this->artisan($cmd)->assertSuccessful();
        Http::assertSentCount(7);
        Http::assertSent(fn ($request) => ($request['sport'] ?? null) === 'BSK' && $request['date'] === '2027-01-02');
        $this->assertDatabaseCount('ppb_games', 1);
        $this->assertDatabaseCount('ppb_sport_fixtures', 1);
        $this->assertDatabaseCount('ppb_fixture_results', 4);
        $this->withToken('synthetic')->getJson('/api/csda/fixtures?date=2027-01-02')->assertOk()
            ->assertJsonCount(2, 'fixtures')->assertJsonFragment(['event_keys' => ['event-v2-1087']])
            ->assertJsonPath('fixtures.0.status', 'finished')->assertJsonPath('fixtures.1.status', 'finished')
            ->assertJsonPath('fixtures.0.final_score.home', 2);
    }

    public function test_report_rejects_public_resolve_and_never_imports_incomplete_pages(): void
    {
        config(['ppb_csda.report_url' => 'https://internal.example:8443/feed', 'ppb_csda.report_token' => 'synthetic',
            'ppb_csda.report_resolve' => '192.0.2.1']);
        $optionsSeen = [];
        Http::fake(function ($request, $options) use (&$optionsSeen) {
            $optionsSeen[] = $options;
            return Http::response(['items' => [['event_key' => 'test-key', 'sport' => '籃球', 'league' => '韓國職籃',
                'away_team' => '甲', 'home_team' => '乙', 'starts_at' => '2027-01-02T05:00:00Z']], 'next_cursor' => '0']);
        });
        $cmd = 'ppb:csda-fixtures --date=2027-01-02';
        $this->artisan($cmd)->assertExitCode(2);
        Http::assertNothingSent();
        config(['ppb_csda.report_resolve' => '::1']);
        $this->artisan($cmd)->assertFailed();
        Http::assertSentCount(2);
        self::assertSame(['internal.example:8443:[::1]'], $optionsSeen[1]['curl'][CURLOPT_RESOLVE]);
        $this->assertDatabaseCount('ppb_fixture_events', 0);
        $this->assertDatabaseCount('ppb_fixture_results', 0);
    }

    public function test_hourly_sync_also_checks_previous_imports_without_polling_an_incomplete_day_twice(): void
    {
        $this->travelTo(now()->parse('2027-01-02T09:00:00Z'));
        $event = ['event_key' => 'event-v2-1087', 'sport' => '籃球', 'league' => '韓國職籃', 'away_team' => 'KCC宙斯',
            'home_team' => '高陽天槍', 'starts_at' => '2027-01-02T05:00:00Z', 'updated_at' => '2027-01-01T00:00:00Z'];
        config(['ppb_csda.report_url' => 'https://internal.example/report', 'ppb_csda.report_token' => 'local']);
        Http::fakeSequence()->push([$event])->push([])->push(['data' => []])->push(['items' => [], 'next_cursor' => null])
            ->push([['league' => '韓國職籃', 'away' => 'KCC宙斯', 'home' => '高陽天槍', 'time' => '13:00'] + $this->row()]);
        $cmd = 'ppb:csda-fixtures --date=2027-01-02';
        $this->artisan($cmd)->assertSuccessful();
        $this->travel(1)->hours();
        $this->artisan($cmd)->assertSuccessful();
        Http::assertSentCount(3);
        $this->travel(1)->days();
        $this->artisan($cmd)->assertSuccessful();
        Http::assertSentCount(5);
        $this->withToken('synthetic')->getJson('/api/csda/fixtures?date=2027-01-02')
            ->assertJsonPath('fixtures.0.status', 'finished');
    }

    private function reportGame(string $key, string $away, string $time): array
    {
        return ['event_key' => $key, 'sport' => '籃球', 'league' => '韓國職籃', 'away_team' => $away, 'home_team' => '高陽天槍',
            'starts_at' => $time, 'updated_at' => '2027-01-01T00:00:00Z'];
    }

    public function test_report_odds_fill_both_unscheduled_and_fixture_only_and_reach_incremental_api(): void
    {
        config(['ppb_schedule.jbot_enabled' => true]);
        $this->travelTo(now()->parse('2027-01-01T05:10:00Z'));
        DB::table('ppb_sport_fixtures')->insert(['id' => 1087, 'starts_at' => '2027-01-02 05:00:00', 'sport' => '籃球',
            'league' => '韓國職籃', 'away_team' => 'KCC宙斯', 'home_team' => '高陽天槍']);
        $import = app(FixtureImport::class);
        $import->batch(null, '2027-01-02', [
            $this->reportGame('event-v2-1087', 'KCC宙斯', '2027-01-02T05:00:00Z'),
            $this->reportGame('independent', '客隊乙', '2027-01-02T06:00:00Z'),
            $this->reportGame('existing', '客隊丙', '2027-01-02T07:00:00Z'),
        ]);
        $row = ['league' => '韓國職籃', 'away' => 'KCC宙斯', 'home' => '高陽天槍', 'time' => '13:00', 'id' => 123];
        $existing = ['away' => '客隊丙', 'time' => '15:00', 'id' => 456] + $row;
        $import->batch('BSK', '2027-01-02', [$existing], odds: true);
        $api = '/api/csda/fixtures?date=2027-01-02';
        $this->withToken('synthetic')->getJson($api)->assertJsonPath('fixtures.0.lottery_no', null)
            ->assertJsonPath('fixtures.2.lottery_no', '456');
        $this->travel(5)->minutes();
        Http::fakeSequence()->push(['data' => [$row, ['away' => '客隊乙', 'time' => '14:00', 'id' => 234] + $row,
            ['id' => 789] + $existing]]);
        $this->artisan('ppb:backfill-lottery-numbers')->expectsOutputToContain('協會賽事報另查 2 場，補號 2 場')->assertSuccessful();
        $this->getJson('/api/csda/fixtures?updated_since=2027-01-01T05:11:00Z')->assertOk()
            ->assertJsonCount(2, 'fixtures')->assertJsonPath('fixtures.0.fixture_id', 'f:1087')
            ->assertJsonPath('fixtures.0.lottery_no', '123')->assertJsonPath('fixtures.1.lottery_no', '234')
            ->assertJsonPath('fixtures.0.updated_at', '2027-01-01T05:15:00.000000Z');
        $import->batch('BSK', '2027-01-02', [['id' => 789] + $existing], odds: true);
        $this->getJson($api)->assertJsonPath('fixtures.2.lottery_no', '456');
        $this->travel(30)->minutes();
        $this->artisan('ppb:backfill-lottery-numbers')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v2/odds?') && $r['mode'] === 'close' && $r['sport'] === 'BSK' && $r['date'] === '2027-01-02');
        $this->assertDatabaseCount('ppb_games', 1);
        $this->assertDatabaseCount('ppb_sport_fixtures', 2);
    }

    public function test_report_final_can_gain_a_cached_number_without_changing_score_or_decisions(): void
    {
        config(['ppb_schedule.jbot_enabled' => true]);
        Http::fake();
        $this->travelTo(now()->parse('2027-01-03T05:10:00Z'));
        $import = app(FixtureImport::class);
        $import->batch(null, '2027-01-02', [$this->reportGame('finished', '甲', '2027-01-02T05:00:00Z')]);
        $row = ['league' => '韓國職籃', 'away' => '甲', 'home' => '高陽天槍', 'time' => '13:00'];
        $import->batch('BSK', '2027-01-02', [$row + $this->row()]);
        $this->travel(1)->minutes();
        Cache::put('ppb:jbot:v1:BSK:2027-01-02', ['status' => 'data', 'rows' => [$row + ['id' => 873]]]);
        $this->artisan('ppb:backfill-lottery-numbers')->assertSuccessful();
        $this->withToken('synthetic')->getJson('/api/csda/fixtures?updated_since=2027-01-03T05:10:30Z')
            ->assertJsonCount(1, 'fixtures')->assertJsonPath('fixtures.0.lottery_no', '873')
            ->assertJsonPath('fixtures.0.result_version', 2)->assertJsonPath('fixtures.0.status', 'finished')
            ->assertJsonPath('fixtures.0.final_score.home', 2);
        $this->assertDatabaseCount('ppb_fixture_decisions', 0);
        Http::assertNothingSent();
    }

    public function test_report_odds_apply_rolling_window_and_log_post_start_misses_once(): void
    {
        config(['ppb_schedule.jbot_enabled' => true]);
        $this->travelTo(now()->parse('2027-01-05T05:10:00Z'));
        $import = app(FixtureImport::class);
        foreach (['2027-01-01', '2027-01-02', '2027-01-07', '2027-01-08'] as $date) {
            $import->batch(null, $date, [$this->reportGame('event-'.$date, '甲', $date.'T05:10:00Z')]);
        }
        \Illuminate\Support\Facades\Log::spy();
        Http::fakeSequence()->push([])->push([]);
        $this->artisan('ppb:backfill-lottery-numbers')->assertSuccessful();
        $this->travel(30)->minutes();
        $this->artisan('ppb:backfill-lottery-numbers')->assertSuccessful();
        Http::assertSentCount(2);
        foreach (['2027-01-02', '2027-01-07'] as $date) {
            Http::assertSent(fn ($r) => $r['date'] === $date);
        }
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->withArgs(fn ($event, $data) =>
            $event === 'ppb.csda.lottery_missing' && $data['date'] === '2027-01-02' && $data['reason'] === 'empty')->once();
    }

    public function test_report_placeholder_numbers_are_replaceable_but_ambiguous_odds_are_not_used(): void
    {
        config(['ppb_schedule.jbot_enabled' => true]);
        $this->travelTo(now()->parse('2027-01-02T12:10:00Z'));
        $import = app(FixtureImport::class);
        $rows = [];
        foreach (['甲' => '8888', '乙' => '尚未開盤', '丙' => ''] as $away => $placeholder) {
            $import->batch(null, '2027-01-02', [$this->reportGame('event-'.$away, $away, '2027-01-02T05:00:00Z')]);
            $key = DB::table('ppb_fixture_events')->where('event_key', 'event-'.$away)->value('fixture_key');
            DB::table('ppb_fixture_results')->where('fixture_key', $key)->update([
                'score_json' => json_encode(['status' => 'Scheduled', 'lottery_no' => $placeholder]),
            ]);
            $rows[] = ['league' => '韓國職籃', 'away' => $away, 'home' => '高陽天槍', 'time' => '13:00', 'id' => 301 + count($rows)];
        }
        $rows[] = ['id' => 304] + $rows[2];
        Http::fakeSequence()->push(['data' => $rows]);
        $this->artisan('ppb:backfill-lottery-numbers')->assertSuccessful();
        $fixtures = $this->withToken('synthetic')->getJson('/api/csda/fixtures?date=2027-01-02')->assertOk()->json('fixtures');
        $numbers = array_column($fixtures, 'lottery_no', 'away_team');
        self::assertSame('301', $numbers['甲']);
        self::assertSame('302', $numbers['乙']);
        self::assertNull($numbers['丙']);
        $this->travel(1)->hours();
        $this->artisan('ppb:backfill-lottery-numbers')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_report_keys_share_cached_non_scheduled_match_and_scoped_alias(): void
    {
        $event = ['event_key' => 'edition1', 'sport' => '籃球', 'league' => '韓國職籃', 'away_team' => 'KCC宙斯', 'home_team' => '高陽天檜',
            'starts_at' => '2027-01-02T05:00:00Z', 'updated_at' => '2027-01-01T00:00:00Z'];
        DB::table('ppb_fixture_aliases')->insert(['sport' => 'BSK', 'league' => '韓國職籃', 'alias' => '高陽天檜', 'canonical' => '高陽天槍']);
        $row = ['league' => '韓國職籃', 'away' => 'KCC宙斯', 'home' => '高陽天槍', 'time' => '2027-01-02 13:15:00'];
        Cache::put('ppb:jbot:v1:BSK:2027-01-02', ['rows' => [$row + ['id' => 987]]]);
        Cache::put('ppb:auto-judge:scores:v1:BSK:2027-01-02', ['rows' => [$row + $this->row()]]);
        config(['ppb_csda.report_token' => 'local', 'ppb_csda.report_url' => 'https://internal.example/internal/csda/report-fixtures']);
        Http::fake(['internal.example/*' => Http::response(['fixtures' => [$event, ['event_key' => 'edition2'] + $event]])]);
        $this->artisan('ppb:csda-fixtures --date=2027-01-02')->assertSuccessful();
        $this->withToken('synthetic')->getJson('/api/csda/fixtures?date=2027-01-02')->assertOk()
            ->assertJsonCount(1, 'fixtures')->assertJsonCount(2, 'fixtures.0.event_keys')->assertJsonPath('fixtures.0.lottery_no', '987')
            ->assertJsonPath('fixtures.0.status', 'finished')->assertJsonPath('fixtures.0.settlement_status', null);
        $this->assertDatabaseCount('ppb_games', 1);
        Http::assertSentCount(1);
    }

    public function test_regulation_and_extra_time_and_periods(): void
    {
        $judge = new FinalScoreJudge;
        $pick = ['market' => '不讓分', 'period' => '全場', 'side' => 'home', 'choice' => '主隊', 'line' => null];
        $score = ['status' => 'Final', 'result' => ['home' => ['score' => 3, 'box' => [1, 1, 0, 1]], 'away' => ['score' => 2, 'box' => [0, 1, 1, 0]]]];
        self::assertSame(2, $judge->judge($pick, 'ICE', $score)['state']);
        self::assertSame(1, $judge->judge($pick, 'BSK', $score)['state']);
        $pick['period'] = '第二節';
        self::assertSame(2, $judge->judge($pick, 'BSK', $score)['state']);
        $pick['period'] = '第三局';
        self::assertSame(2, $judge->judge($pick, 'MLB', $score)['state']);
        $pick['period'] = '全場';
        self::assertSame(2, $judge->judge($pick, 'FTB', ['status' => 'Final', 'result' => ['home' => ['score' => 2, 'box' => [1, 0, 1]], 'away' => ['score' => 1, 'box' => [0, 1, 0]]]])['state']);
    }

    public function test_ambiguous_matches_and_wrong_time_never_attach_to_local_fixture(): void
    {
        $row = $this->row();
        FixtureImport::observe('FTB', '2026-12-31', [$row, $row]);
        $this->assertDatabaseCount('ppb_fixture_results', 0);
        $this->assertDatabaseHas('ppb_fixture_events', ['reason' => '場次或隊名不唯一', 'fixture_key' => null]);
        FixtureImport::observe('FTB', '2026-12-31', [['time' => '2026-12-31T10:31Z'] + $row]);
        $this->assertDatabaseMissing('ppb_fixture_results', ['fixture_key' => 'f:1']);
        FixtureImport::observe('FTB', '2026-12-31', [['time' => '2026-12-31T10:15Z'] + $row]);
        $this->assertDatabaseHas('ppb_fixture_results', ['fixture_key' => 'f:1', 'version' => 1]);
    }

    public function test_cancelled_game_reverses_auto_decision_and_missing_data_does_not_mean_loss(): void
    {
        Http::fakeSequence()->push([$this->row()]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        FixtureImport::observe('FTB', '2026-12-31', [['result' => []] + $this->row()]);
        $this->assertDatabaseCount('ppb_fixture_results', 1);
        FixtureImport::observe('FTB', '2026-12-31', [['status' => 'Cancelled'] + $this->row()]);
        $this->assertDatabaseHas('ppb_fixture_decisions', ['before_state' => 1, 'after_state' => 0, 'reason' => 'void']);
        $this->withToken('synthetic')->getJson(self::URL)->assertJsonPath('fixtures.0.status', 'cancelled')
            ->assertJsonPath('fixtures.0.final_score', null)->assertJsonPath('fixtures.0.settlement_status', null);
    }

    public function test_pending_push_can_become_win_on_correction_without_extra_poll(): void
    {
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => '推 大3']);
        Http::fakeSequence()->push([$this->row()]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        FixtureImport::observe('FTB', '2026-12-31', [$this->row(3)]);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 1]);
        Http::assertSentCount(1);
    }

    public function test_interruption_deadlines_require_local_zone_and_confirmed_resumption(): void
    {
        $rule = SettlementWindow::class;
        $start = '2027-01-02 14:00:00';
        $score = ['status' => 'Final', 'resumed_at' => '2027-01-04 14:00:00'];
        self::assertSame('ready', $rule::state('FTB', $start, $score));
        self::assertSame('void', $rule::state('FTB', $start, ['resumed_at' => '2027-01-04 14:00:01'] + $score));
        self::assertSame('pending', $rule::state('MLB', $start, $score));
        self::assertSame('void', $rule::state('NFL', $start, ['venue_timezone' => 'America/New_York'] + $score));
        self::assertSame('ready', $rule::state('NFL', $start, ['venue_timezone' => 'America/New_York', 'resumed_at' => '2027-01-04 03:00:00'] + $score));
        self::assertSame('void', $rule::state('NPB', $start, ['venue_timezone' => 'Asia/Tokyo', 'resumed_at' => '2027-01-02 15:00:00'] + $score));
    }

    public function test_synthetic_nhl_and_australian_basketball_offline_replay_and_api(): void
    {
        Http::fake();
        foreach ([['ICE', '國家冰球', 'NHL', [1, 0, 1, 1], [0, 1, 1, 0], 2], ['BSK', '澳洲職籃', '澳洲國家籃球聯賽', [20, 19, 20, 21, 8], [22, 18, 20, 20, 3], 1]] as [$sport,$league,$query,$home,$away,$state]) {
            $row = ['league' => $league, 'away' => '甲隊', 'home' => '乙隊', 'time' => '2027-01-02 13:00:00'];
            $final = $row + ['status' => 'Final', 'result' => ['home' => ['score' => array_sum($home), 'box' => $home], 'away' => ['score' => array_sum($away), 'box' => $away]]];
            Cache::put("ppb:jbot:v1:$sport:2027-01-02", ['rows' => [$row + ['id' => 9321]]]);
            Cache::put("ppb:auto-judge:scores:v1:$sport:2027-01-02", ['rows' => [$final]]);
            $this->artisan('ppb:csda-fixture-replay', ['sport' => $sport, 'league' => $query, 'pick' => '推 不讓分 乙隊', '--date' => '2027-01-02'])
                ->expectsOutputToContain('"state":'.$state)->assertSuccessful();
            FixtureImport::observe($sport, '2027-01-02', [$final]);
        }
        $rows = collect($this->withToken('synthetic')->getJson('/api/csda/fixtures?date=2027-01-02')
            ->assertOk()->assertJsonCount(2, 'fixtures')->json('fixtures'))->keyBy('sport');
        self::assertSame(2, $rows['ICE']['regulation_score']['home']);
        self::assertSame(3, $rows['ICE']['final_score']['home']);
        self::assertSame(8, $rows['BSK']['overtime']['home']);
        self::assertCount(5, $rows['BSK']['period_scores']);
        Http::assertNothingSent();
    }

    public function test_only_verified_reschedule_preserves_original_and_version(): void
    {
        $import = app(FixtureImport::class);
        $event = ['event_key' => 'kbl', 'sport' => '籃球', 'league' => '韓國職籃', 'away_team' => 'KCC宙斯', 'home_team' => '高陽天槍',
            'starts_at' => '2027-01-02T05:00:00Z', 'updated_at' => '2027-01-01T00:00:00Z'];
        $row = ['league' => '韓國職籃', 'away' => 'KCC宙斯', 'home' => '高陽天槍'];
        $import->batch(null, '2027-01-02', [$event]);
        $id = DB::table('ppb_fixture_events')->value('fixture_key');
        FixtureImport::observe('BSK', '2027-01-02', [$row + ['time' => '13:00', 'status' => 'Postponed']]);
        $import->batch(null, '2027-01-03', [['starts_at' => '2027-01-03T05:00:00Z', 'updated_at' => '2027-01-02T09:00:00Z'] + $event]);
        $import->batch(null, '2027-01-02', [$event]);
        FixtureImport::observe('BSK', '2027-01-03', [$row + ['time' => '13:00'] + $this->row()]);
        $this->withToken('synthetic')->getJson('/api/csda/fixtures?date=2027-01-03')->assertJsonCount(1, 'fixtures')
            ->assertJsonPath('fixtures.0.original_starts_at', '2027-01-02T05:00:00Z')->assertJsonPath('fixtures.0.fixture_id', $id)
            ->assertJsonPath('fixtures.0.status_reason', '補賽')->assertJsonPath('fixtures.0.result_version', 4);
        $this->getJson('/api/csda/fixtures?date=2027-01-02')->assertJsonCount(0, 'fixtures');
    }

    public function test_ice_hockey_without_regulation_evidence_is_pending(): void
    {
        $score = FixtureImport::normalize($this->row());
        $pick = ['market' => '大小', 'choice' => '大分', 'period' => '全場', 'line' => '2.5', 'side' => null];
        self::assertNull((new FinalScoreJudge)->judge($pick, 'ICE', $score)['state']);
        self::assertSame(1, (new FinalScoreJudge)->judge($pick, 'BSK', $score)['state']);
        $score['overtime'] = true;
        self::assertNull((new FinalScoreJudge)->judge($pick, 'FTB', $score)['state']);
    }

    public function test_half_corners_never_use_goals_or_full_time_corners(): void
    {
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => '上半場角球小5.5']);
        $stats = ['corners' => ['away' => 5, 'home' => 6]];
        FixtureImport::observe('FTB', '2026-12-31', [['market_stats' => $stats] + $this->row()]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        $stats['first_half_corners'] = ['away' => 2, 'home' => 1];
        FixtureImport::observe('FTB', '2026-12-31', [['market_stats' => $stats] + $this->row()]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 1]);
        Http::assertNothingSent();
    }

    public function test_old_auto_pick_and_bonus_join_corrections_but_manual_edits_stay_protected(): void
    {
        DB::table('ppb_accounts')->insert(['id' => 8]);
        foreach ([3, 4, 5, 6, 7] as $id) {
            if ($id !== 3) {
                $kind = $id === 4 ? 'bonus' : 'pick';
                DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => 1, 'current_analyst_id' => 8, 'kind' => $kind, 'slot_no' => $id === 4 ? 1 : $id - 3, 'status' => 'active']);
                DB::table('ppb_submissions')->insert(['id' => $id, 'game_id' => 1, 'assignment_id' => $id, 'submitted_analyst_id' => 8, 'kind' => $kind, 'status' => 'submitted', 'recommend_pick' => '推 不讓分 利物浦']);
            }
            DB::table('ppb_pick_results')->insert(['source_type' => 'assignment', 'source_id' => $id, 'game_id' => 1, 'result_state' => $id === 7 ? 0 : 1, 'actor_id' => $id === 5 ? 8 : null]);
        }
        DB::table('ppb_schedule_events')->insert(['game_id' => 1, 'event' => 'pick.result_toggled', 'detail_json' => '{"source_type":"assignment","source_id":6}']);
        FixtureImport::observe('FTB', '2026-12-31', [$this->row(0)]);
        foreach ([3, 4] as $id) {
            $this->assertDatabaseHas('ppb_pick_results', ['source_id' => $id, 'result_state' => 2, 'revision' => 2]);
            $this->assertDatabaseHas('ppb_fixture_decisions', ['assignment_id' => $id, 'before_state' => 1, 'after_state' => 2]);
        }
        foreach ([5, 6, 7] as $id) {
            $this->assertDatabaseHas('ppb_pick_results', ['source_id' => $id, 'result_state' => $id === 7 ? 0 : 1, 'revision' => 1]);
        }
        FixtureImport::observe('FTB', '2026-12-31', [$this->row()]);
        $this->assertDatabaseCount('ppb_fixture_decisions', 4);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 4, 'result_state' => 1, 'revision' => 3]);
        Http::assertNothingSent();
    }

    public function test_daily_recheck_bypasses_closed_day_cache_once_per_sport_and_date(): void
    {
        $this->travel(3)->days();
        $day = '2026-12-31';
        $key = "ppb:auto-judge:scores:v1:FTB:$day";
        Cache::put($key, ['rows' => [$this->row()]], 30 * 86400);
        DB::table('ppb_pick_results')->insert(['source_type' => 'assignment', 'source_id' => 3, 'game_id' => 1, 'result_state' => 1]);
        $other = ['time' => '18:00', 'league' => '英超', 'away' => '甲', 'home' => '乙'] + $this->row();
        FixtureImport::observe('FTB', $day, [$other]);
        FixtureImport::observe('BSK', $day, [['league' => '韓國職籃'] + $other]);
        Http::fake(fn ($request) => Http::response($request['sport'] === 'FTB' ? [$this->row(0), $other] : [['league' => '韓國職籃'] + $other]));
        config(['ppb_csda.recheck_days' => 2]);
        $this->artisan('ppb:jbot-recheck-finals')->assertSuccessful();
        Http::assertNothingSent();
        config(['ppb_csda.recheck_days' => 3]);
        $this->artisan('ppb:jbot-recheck-finals')->assertSuccessful();
        $this->artisan('ppb:jbot-recheck-finals')->assertSuccessful();
        Http::assertSentCount(2);
        foreach (['BSK', 'FTB'] as $sport) {
            Http::assertSent(fn ($request) => $request['sport'] === $sport && $request['date'] === $day);
        }
        self::assertSame(0, Cache::get($key)['rows'][0]['result']['home']['score']);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 2]);
        $this->travel(1)->days();
        config(['ppb_csda.recheck_days' => 4]);
        $this->artisan('ppb:jbot-recheck-finals')->assertSuccessful();
        Http::assertSentCount(4);
        $this->assertDatabaseCount('ppb_fixture_decisions', 1);
    }

    public function test_recheck_recovers_predeployment_manual_kickoff_from_verified_cache(): void
    {
        DB::table('ppb_sport_fixtures')->update(['away_team' => 'other']);
        DB::table('ppb_games')->update(['fixture_id' => null, 'matchup_mode' => 'manual', 'starts_at' => null,
            'recommended_at' => '2026-12-31 08:00:00', 'league' => '英超', 'away_team' => '里茲聯', 'home_team' => '利物浦']);
        $identity = ['league' => '英超', 'away' => '里茲聯', 'home' => '利物浦', 'sport' => 'FTB'];
        $key = 'ppb:auto-judge:expired:v1:'.hash('sha256', json_encode([$identity, '2026-12-31T08:00:00+00:00', null])).':final';
        Cache::put($key, ['start' => '2026-12-31 10:00:00', 'score' => $this->row()], 14 * 86400);
        DB::table('ppb_pick_results')->insert(['source_type' => 'assignment', 'source_id' => 3, 'game_id' => 1, 'result_state' => 1]);
        $this->travel(1)->days();
        Http::fakeSequence()->push([$this->row(0)]);
        $this->artisan('ppb:jbot-recheck-finals')->assertSuccessful();
        $this->assertDatabaseHas('ppb_fixture_results', ['fixture_key' => 'g:1']);
        $this->assertDatabaseHas('ppb_fixture_decisions', ['assignment_id' => 3, 'before_state' => 1, 'after_state' => 2]);
        Http::assertSentCount(1);
    }

    public function test_failed_recheck_keeps_the_good_cache_and_does_not_retry_that_day(): void
    {
        $this->travel(1)->days();
        $key = 'ppb:auto-judge:scores:v1:FTB:2026-12-31';
        Cache::put($key, ['rows' => [$this->row()]], 30 * 86400);
        Http::fakeSequence()->push([], 429, ['Retry-After' => '300']);
        $this->artisan('ppb:jbot-recheck-finals')->assertFailed();
        $this->travel(10)->minutes();
        $this->artisan('ppb:jbot-recheck-finals')->assertSuccessful();
        Http::assertSentCount(1);
        self::assertSame([$this->row()], Cache::get($key)['rows']);
        $this->assertDatabaseHas('ppb_fixture_results', ['fixture_key' => 'f:1', 'version' => 1]);
    }

    public function test_closed_day_cache_seeds_the_entire_day_without_regrading_or_polling(): void
    {
        DB::table('ppb_pick_results')->insert(['source_type' => 'assignment', 'source_id' => 3, 'game_id' => 1, 'result_state' => 2]);
        $other = ['away' => '甲', 'home' => '乙'] + $this->row();
        Cache::put('ppb:auto-judge:scores:v1:FTB:2026-12-31', ['rows' => [$this->row(), $other, ['away' => '丙', 'status' => 'Live'] + $other]], 30 * 86400);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_fixture_results', 2);
        $this->artisan('ppb:csda-fixtures-backfill --days=3')->assertSuccessful();
        $this->assertDatabaseCount('ppb_fixture_results', 2);
        $this->assertDatabaseCount('ppb_fixture_decisions', 0);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 2, 'revision' => 1]);
        $this->withToken('synthetic')->getJson(self::URL)->assertJsonCount(2, 'fixtures')->assertJsonPath('fixtures.0.status', 'finished');
        Http::assertNothingSent();
    }

    public function test_australian_labels_bind_on_cached_day_without_a_second_fixture(): void
    {
        // Supplied score and number. Simulated kickoff and home/away layout.
        $this->travel(1)->days();
        DB::table('ppb_sport_fixtures')->update(['league' => '國家籃球聯賽(澳洲)', 'sport' => '籃球', 'starts_at' => '2027-01-01 10:00:00', 'away_team' => '伯斯野貓', 'home_team' => '塔斯馬尼亞跳蟻']);
        DB::table('ppb_games')->update(['notes' => '{"lottery_no":"326"}']);
        $row = ['away' => '伯斯野貓', 'home' => '塔斯馬尼亞跳蟻', 'league' => '國家籃球聯賽-澳洲', 'time' => '2027-01-01T10:00Z', 'lottery_no' => 326,
            'result' => ['away' => ['score' => 96], 'home' => ['score' => 69]], 'status' => 'Final'];
        Cache::put('ppb:auto-judge:scores:v1:BSK:2027-01-01', ['rows' => [$row]], 30 * 86400);
        (new JbotScoresClient)->day('BSK', '2027-01-01');
        $this->assertDatabaseCount('ppb_fixture_results', 1);
        $this->withToken('synthetic')->getJson('/api/csda/fixtures?date=2027-01-01')->assertJsonCount(1, 'fixtures')
            ->assertJsonPath('fixtures.0.fixture_id', 'f:1')->assertJsonPath('fixtures.0.lottery_no', '326')
            ->assertJsonPath('fixtures.0.final_score.away', 96)->assertJsonPath('fixtures.0.final_score.home', 69);
        Http::assertNothingSent();
    }

    public function test_backfill_uses_history_then_fetches_only_missing_and_never_rolls_back_a_correction(): void
    {
        $this->travel(1)->days();
        Cache::put('ppb:substitute:history:BSK:2027-01-01', [['league' => '韓國職籃', 'time' => '13:00'] + $this->row()]);
        Http::fakeSequence()->push([$this->row()]);
        $this->artisan('ppb:csda-fixtures-backfill --days=2 --cache-only')->assertSuccessful();
        $this->assertDatabaseCount('ppb_fixture_results', 1);
        Http::assertNothingSent();
        $this->artisan('ppb:csda-fixtures-backfill --days=2')->assertSuccessful();
        Http::assertSent(fn ($r) => $r['sport'] === 'FTB' && $r['date'] === '2026-12-31');
        $this->assertDatabaseCount('ppb_fixture_results', 2);
        FixtureImport::observe('FTB', '2026-12-31', [$this->row(0)]);
        $this->artisan('ppb:csda-fixtures-backfill --days=2')->assertSuccessful();
        $this->assertDatabaseCount('ppb_fixture_results', 3);
        $this->withToken('synthetic')->getJson(self::URL)->assertJsonPath('fixtures.0.final_score.home', 0);
        Http::assertSentCount(1);
    }

    public function test_deleted_rater_is_not_adopted_when_a_fresh_backfill_corrects_the_score(): void
    {
        DB::table('ppb_pick_results')->insert(['source_type' => 'assignment', 'source_id' => 3, 'game_id' => 1, 'result_state' => 1]);
        DB::table('ppb_schedule_events')->insert(['game_id' => 1, 'event' => 'pick.result_rated', 'actor_id' => null,
            'detail_json' => '{"assignment_id":3,"source_type":"assignment","source_id":3,"before":0,"after":1,"revision":1}']);
        FixtureImport::cachedFinals('FTB', '2026-12-31', [$this->row()]);
        FixtureImport::observe('FTB', '2026-12-31', [$this->row(0)]);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 1, 'revision' => 1]);
        $this->assertDatabaseCount('ppb_fixture_decisions', 0);
    }

    public function test_fresh_backfill_only_regrades_a_confirmed_changed_final(): void
    {
        DB::table('ppb_pick_results')->insert(['source_type' => 'assignment', 'source_id' => 3, 'game_id' => 1, 'result_state' => 1]);
        $import = app(FixtureImport::class);
        $import->batch('FTB', '2026-12-31', [$this->row()], backfill: true);
        $this->assertDatabaseCount('ppb_fixture_decisions', 0);
        $import->batch('FTB', '2026-12-31', [$this->row(0)], backfill: true);
        $this->assertDatabaseHas('ppb_fixture_decisions', ['assignment_id' => 3, 'before_state' => 1, 'after_state' => 2]);
        $this->assertDatabaseHas('ppb_pick_results', ['source_id' => 3, 'result_state' => 2, 'revision' => 2]);
    }

    public function test_substitute_history_cache_imports_only_in_non_preview_mode(): void
    {
        $game = ['sport' => 'FTB', 'league' => '英超', 'away' => '里茲聯', 'home' => '利物浦', 'awayShort' => '里茲聯', 'homeShort' => '利物浦', 'start' => now('Asia/Taipei')->toImmutable()->addDay()];
        for ($i = 0; $i < 56; $i++) {
            $day = now('Asia/Taipei')->subDays($i)->toDateString();
            Cache::put("ppb:substitute:history:FTB:$day", $i === 0 ? [$this->row()] : []);
        }
        $form = app(Form::class);
        $form->recent($game, cacheOnly: true);
        $this->assertDatabaseCount('ppb_fixture_results', 0);
        $form->recent($game);
        $this->assertDatabaseHas('ppb_fixture_results',['fixture_key' => 'f:1', 'version' => 1]);
        Http::assertNothingSent();
    }
}
