<?php

namespace Tests\Feature;

use App\Services\Ppb\Schedule\FixtureIdentity;
use App\Services\Ppb\Schedule\OfficialScheduleFeed;
use App\Services\Ppb\Schedule\OfficialSchedulePlanner;
use App\Services\Ppb\Schedule\OfficialScheduleSync;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ScheduleSyncFixture;
use Tests\TestCase;

class LegacyScheduleParityTest extends TestCase
{
    use ScheduleSyncFixture;

    private function setupSync(): void
    {
        $this->scheduleDatabase();
        config(['ppb_schedule.sync_enabled' => true, 'ppb_schedule.sync_mode' => 'apply']);
    }

    private function stateSnapshot(): string
    {
        return DB::table('ppb_schedule_sync_states')->get()->toJson();
    }

    private function files(): array
    {
        $f = Storage::disk('local')->allFiles();
        sort($f);

        return $f;
    }

    private function apply(array $feed): void
    {
        Http::fake(['*' => Http::response($feed)]);
        $sync = app(OfficialScheduleSync::class);
        $r = $sync->run();
        self::assertSame('review_required', $r['result']);
        self::assertSame('applied', $sync->run(false, $r['digest'])['result']);
    }

    public function test_s01_three_mixed_offset_batches_converge_405_to_135_preserving_original_ids(): void
    {
        $this->setupSync();
        $rows = [];
        foreach (range(1, 135) as $i) {
            $rows[] = $this->row('2026-12-11 12:00:00', ['away' => 'Away'.$i]);
        }
        foreach ([5, 6, 8] as $batch => $hours) {
            foreach ($rows as $i => $row) {
                $this->fixture($batch * 135 + $i + 1, ['away_team' => $row['away'], 'starts_at' => CarbonImmutable::parse($row['game_time'], 'Asia/Taipei')->subHours($hours)->utc()->format('Y-m-d H:i:s')]);
            }
        }
        self::assertSame(405, DB::table('ppb_sport_fixtures')->count());
        $this->apply($this->feed($rows));
        $after = DB::table('ppb_sport_fixtures')->orderBy('id')->get();
        self::assertSame(range(1, 135), $after->pluck('id')->all());
        $backup = Storage::disk('local')->files('schedule-sync/backups')[0];
        self::assertSame(0600, fileperms(Storage::disk('local')->path($backup)) & 0777);
        foreach ($after as $r) {
            self::assertSame('2026-12-11 04:00:00', $r->starts_at);
            self::assertSame(1, DB::table('ppb_sport_fixtures')->where('sport', $r->sport)->where('league', $r->league)->where('away_team', $r->away_team)->where('home_team', $r->home_team)->where('starts_at', $r->starts_at)->count());
        }
    }

    public function test_s02_three_identical_reruns_are_unchanged_with_identical_ids_and_verified_keys(): void
    {
        $this->setupSync();
        $feed = $this->feed();
        $this->apply($feed);
        $before = $this->snapshot();
        $state = $this->stateSnapshot();
        $files = $this->files();
        for ($i = 0; $i < 3; $i++) {
            self::assertSame('unchanged', app(OfficialScheduleSync::class)->run()['result']);
            self::assertSame($before, $this->snapshot());
            self::assertSame($state, $this->stateSnapshot());
            self::assertSame($files, $this->files());
        }
    }

    public static function mutationSteps(): array
    {
        return [['update'], ['insert'], ['delete']];
    }

    #[DataProvider('mutationSteps')]
    public function test_s03_mid_mutation_exception_rolls_back_fixtures_state_and_backup(string $step): void
    {
        $this->setupSync();
        $this->fixture(1, ['starts_at' => '2026-12-11 00:00:00']);
        $this->fixture(2, ['starts_at' => '2026-12-11 00:00:00']);
        $feed = $this->feed([$this->row('2026-12-11 13:00:00'), $this->row('2026-12-11 14:00:00', ['away' => 'New'])]);
        Http::fake(['*' => Http::response($feed)]);
        $sync = app(OfficialScheduleSync::class);
        $r = $sync->run();
        $before = [$this->snapshot(), $this->stateSnapshot(), $this->files()];
        $hits = 0;
        DB::listen(function ($q) use ($step, &$hits) {
            if (str_starts_with(strtolower($q->sql), $step) && str_contains($q->sql, 'ppb_sport_fixtures')) {
                $hits++;
                throw new \RuntimeException('private synthetic failure');
            }
        });
        $failed = $sync->run(false, $r['digest']);
        self::assertSame(1, $hits);
        self::assertSame('uncertain_commit', $failed['result']);
        self::assertSame(1, $failed['exit']);
        self::assertSame($before, [$this->snapshot(), $this->stateSnapshot(), $this->files()]);
    }

    public function test_s04_scalar_list_is_rejected_without_review_backup_or_fixture_writes(): void
    {
        $this->setupSync();
        $this->fixture();
        $feed = $this->feed();
        $feed['list'] = 'not an array';
        Http::fake(['*' => Http::response($feed)]);
        $before = [$this->snapshot(), $this->stateSnapshot(), $this->files()];
        $r = app(OfficialScheduleSync::class)->run();
        self::assertSame('OFFICIAL_LIST_INVALID', $r['result']);
        self::assertSame(1, $r['exit']);
        self::assertSame($before, [$this->snapshot(), $this->stateSnapshot(), $this->files()]);
        Http::assertSentCount(1);
    }

    public function test_s06_rejected_old_snapshot_then_fresh_feed_applies_without_review_or_backup_residue(): void
    {
        $this->setupSync();
        $fresh = $this->feed();
        $this->apply($fresh);
        $before = [$this->snapshot(), $this->stateSnapshot(), $this->files()];
        $old = $fresh;
        $old['udt'] -= 1000;
        $new = $fresh;
        $new['udt'] += 1000;
        Http::swap((new Factory)->preventStrayRequests());
        Http::fakeSequence()->push($old)->push($new);
        $r = app(OfficialScheduleSync::class)->run();
        self::assertSame('OLDER_OFFICIAL_SNAPSHOT', $r['result']);
        self::assertSame($before, [$this->snapshot(), $this->stateSnapshot(), $this->files()]);
        self::assertSame('OLDER_OFFICIAL_SNAPSHOT', DB::table('ppb_schedule_sync_runs')->orderByDesc('id')->value('result'));
        self::assertSame('applied', app(OfficialScheduleSync::class)->run()['result']);
        Http::assertSentCount(2);
    }

    public function test_s07_three_old_snapshots_exit_cleanly_release_lock_then_fourth_applies(): void
    {
        $this->setupSync();
        $fresh = $this->feed();
        $this->apply($fresh);
        $old = $fresh;
        $old['udt'] -= 1000;
        $new = $fresh;
        $new['udt'] += 1000;
        $before = [$this->snapshot(), $this->stateSnapshot(), $this->files()];
        Http::swap((new Factory)->preventStrayRequests());
        Http::fakeSequence()->push($old)->push($old)->push($old)->push($new);
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(1, Artisan::call('ppb:sync-official-schedule'));
            self::assertStringContainsString('OLDER_OFFICIAL_SNAPSHOT', Artisan::output());
            self::assertSame($before, [$this->snapshot(), $this->stateSnapshot(), $this->files()]);
            $lock = Cache::lock('ppb:official-schedule-sync', 300);
            self::assertTrue($lock->get());
            $lock->release();
        }
        self::assertSame(0, Artisan::call('ppb:sync-official-schedule'));
        self::assertStringContainsString('applied', Artisan::output());
        self::assertSame(3, DB::table('ppb_schedule_sync_runs')->where('result', 'OLDER_OFFICIAL_SNAPSHOT')->count());
        Http::assertSentCount(4);
    }

    public static function fetchErrors(): array
    {
        return [[500, '{}', 'OFFICIAL_HTTP_INVALID'], [200, 'not json', 'OFFICIAL_FETCH_INVALID'], [200, 'timeout', 'OFFICIAL_FETCH_INVALID']];
    }

    #[DataProvider('fetchErrors')]
    public function test_s08_real_http_errors_are_not_mislabeled_as_old_or_unchanged(int $status, string $body, string $code): void
    {
        $this->setupSync();
        $attempts = 0;
        Http::fake(function () use ($body, $status, &$attempts) {
            $attempts++;
            if ($body === 'timeout') {
                throw new ConnectionException('private');
            }

            return Http::response($body, $status);
        });
        $r = app(OfficialScheduleSync::class)->run();
        self::assertSame($code, $r['result']);
        self::assertSame(1, $r['exit']);
        self::assertSame(0, DB::table('ppb_sport_fixtures')->count());
        self::assertSame(1, $attempts);
    }

    public static function exceptions(): array
    {
        return [['db'], ['generic']];
    }

    #[DataProvider('exceptions')]
    public function test_s08_non_schedule_and_database_exceptions_remain_errors_and_release_lock(string $case): void
    {
        $this->setupSync();
        $feed = $this->feed();
        $fake = \Mockery::mock(OfficialScheduleFeed::class);
        $fake->shouldReceive('fetch')->once()->andReturn($feed = app(OfficialScheduleFeed::class)->validate($feed));
        $planner = \Mockery::mock(OfficialSchedulePlanner::class);
        $error = $case === 'db' ? new QueryException('synthetic', 'SELECT private', [], new \RuntimeException('private')) : new \LogicException('private generic');
        $planner->shouldReceive('plan')->once()->andThrow($error);
        $r = (new OfficialScheduleSync($fake, $planner))->run(true);
        self::assertSame('error', $r['result']);
        self::assertSame(1, $r['exit']);
        self::assertSame(0, DB::table('ppb_sport_fixtures')->count());
        $lock = Cache::lock('ppb:official-schedule-sync', 300);
        self::assertTrue($lock->get());
        $lock->release();
        Http::assertNothingSent();
    }

    public function test_s09_preview_cannot_be_combined_with_approval_and_never_fetches(): void
    {
        $this->setupSync();
        $r = app(OfficialScheduleSync::class)->run(true, str_repeat('a', 64));
        self::assertSame('APPROVAL_INVALID', $r['result']);
        self::assertSame(1, $r['exit']);
        Http::assertNothingSent();
    }

    public static function taipeiTimes(): array
    {
        return [['2026-12-10 23:30:00'], ['2026-12-11 00:30:00'], ['2026-12-11 03:10:00'], ['2027-01-01 00:30:00']];
    }

    #[DataProvider('taipeiTimes')]
    public function test_s10_kdt_taipei_wall_clock_round_trips_midnight_and_month_boundary(string $wall): void
    {
        $this->setupSync();
        $feed = $this->feed([$this->row($wall)]);
        $snapshot = app(OfficialScheduleFeed::class)->validate($feed);
        $columns = FixtureIdentity::columns($snapshot['rows'][0]);
        self::assertSame($wall, CarbonImmutable::parse($columns['starts_at'], 'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i:s'));
        self::assertSame(CarbonImmutable::parse($wall, 'Asia/Taipei')->utc()->format('Y-m-d H:i:s'), $columns['starts_at']);
        Http::assertNothingSent();
    }

    public function test_s11_exception_releases_mutex_and_busy_caller_cannot_fetch_or_write(): void
    {
        $this->setupSync();
        $lock = Cache::lock('ppb:official-schedule-sync', 300);
        self::assertTrue($lock->get());
        $r = app(OfficialScheduleSync::class)->run();
        self::assertSame('busy', $r['result']);
        Http::assertNothingSent();
        self::assertSame(0, DB::table('ppb_sport_fixtures')->count());
        $lock->release();
        Http::fake(['*' => Http::response('bad', 500)]);
        self::assertSame('OFFICIAL_HTTP_INVALID', app(OfficialScheduleSync::class)->run()['result']);
        $next = Cache::lock('ppb:official-schedule-sync', 300);
        self::assertTrue($next->get());
        $next->release();
    }

    public function test_s14_unmatched_fixture_is_absent_in_html_and_direct_post_is_rejected(): void
    {
        $this->setupSync();
        $this->staff();
        $this->fixture(1);
        $this->fixture(2, ['away_team' => 'UnverifiedAway']);
        $feed = $this->feed();
        $this->apply($feed);
        $this->get('https://v2.csdatw.xyz/admin/games/create?match_date=2026-12-10')->assertOk()->assertDontSee('UnverifiedAway');
        $f = DB::table('ppb_sport_fixtures')->where('id', 2)->first();
        $this->postJson('https://v2.csdatw.xyz/admin/games', ['short'=>[1=>11,2=>12,3=>13,4=>14,5=>15],'bonus_id'=>16,'reviewer_analyst_id'=>21]+['game_type' => 1, 'match_date' => '2026-12-10', 'match_time' => '11:00', 'matchup_mode' => 'fixture', 'fixture_id' => 2, 'fixture_stamp' => FixtureIdentity::stamp($f), 'play_type' => 5, 'manual_play' => '測試'])->assertUnprocessable()->assertJsonValidationErrors('fixture_id');
        self::assertSame(0, DB::table('ppb_games')->count());
    }
}
