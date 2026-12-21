<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use App\Services\Ppb\PublicPages\RankingSnapshots;
use App\Services\Ppb\PublicPages\WordPressRanking;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

final class ScheduledAnalystTasksTest extends TestCase
{
    use LineBusinessFixture;

    private const CREATE = 'ppb:create-monthly-evaluations';

    private const SYNC = 'ppb:sync-analyst-ranking';

    private const WP = 'https://csdatw.com/wp-json/yl/v1/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->businessDatabase();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2027-01-01 01:30', 'Asia/Taipei'));
        DB::statement('ALTER TABLE ppb_legacy_pick_contents ADD COLUMN legacy_recommended_time DATETIME');
        DB::statement('CREATE TABLE ppb_accounts (id INTEGER PRIMARY KEY)');
        DB::statement('CREATE TABLE ppb_legacy_analyst_links (legacy_analyst_id INTEGER, analyst_id INTEGER)');
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id' => 72, 'analyst_id' => 7]);
        Schema::drop('ppb_evaluation_attendance');
        foreach (['2026_11_14_000011_create_ppb_evaluation_tables', '2026_12_16_000031_create_ppb_pick_results',
            '2026_12_17_000032_local_evaluation_history'] as $migration) {
            (require database_path("migrations/$migration.php"))->up();
        }
        DB::table('ppb_submissions')->delete();
        DB::table('ppb_analysts')->where('id', 7)->update(['display_name' => 'Alias']);
        DB::table('ppb_analysts')->where('id', 8)->update(['status' => 'inactive', 'user_type' => 1]);
        foreach ([9 => [2, 'Reviewer'], 10 => [3, 'Host'], 11 => [0, '暫存']] as $id => [$type, $name]) {
            DB::table('ppb_analysts')->insert(['id' => $id, 'user_type' => $type, 'name' => $name, 'status' => 'active']);
        }
    }

    public function test_monthly_defaults_mapped_subjects_and_untouched_manual_scores(): void
    {
        $this->artisan(self::CREATE)->expectsOutput('month=2027-01 created=3 skipped=0')->assertSuccessful();
        $this->assertDatabaseCount('ppb_evaluations', 3);
        foreach (['legacy:72', 'v2:8', 'v2:11'] as $key) {
            [$type, $id] = explode(':', $key);
            $this->assertDatabaseHas('ppb_evaluations', [
                'month' => '2027-01', 'subject_type' => $type, 'subject_id' => $id,
                'score_delivery_time' => null, 'score_compliance' => null, 'score_professionalism' => null,
                'score_interaction_w1' => 40, 'score_interaction_w2' => 40, 'score_interaction_w3' => 40,
                'score_interaction_w4' => 40, 'score_interaction_w5' => 40, 'score_interaction_avg' => 40,
                'score_interaction_feedback' => 0, 'score_initiative' => 0, 'score_winrate_bonus' => 0,
                'score_extra_adjustment' => 0, 'revision' => 1, 'actor_id' => null, 'next_rating_level' => null,
            ]);
        }
        DB::table('ppb_evaluations')->where('subject_id', 72)->update([
            'score_delivery_time' => 17, 'score_interaction_w1' => 0, 'score_extra_adjustment' => -3, 'revision' => 9,
        ]);
        $before = DB::table('ppb_evaluations')->orderBy('id')->get();
        $this->travel(2)->hours();
        $this->artisan(self::CREATE)->expectsOutput('month=2027-01 created=0 skipped=3')->assertSuccessful();
        self::assertEquals($before, DB::table('ppb_evaluations')->orderBy('id')->get());
        $this->assertDatabaseCount('ppb_evaluation_events', 3);
        $this->assertDatabaseCount('ppb_evaluation_ratings', 0);
        Http::assertNothingSent();
    }

    public function test_month_override_and_february_week_five(): void
    {
        foreach (['2027-02' => null, '2028-02' => 40, '2026-04' => 40] as $month => $score) {
            $this->artisan(self::CREATE, ['--month' => $month])->assertSuccessful();
            $this->assertDatabaseHas('ppb_evaluations', [
                'month' => $month, 'score_interaction_w5' => $score, 'score_interaction_avg' => 40,
            ]);
        }
        $this->assertDatabaseCount('ppb_evaluations', 9);
    }

    private function pick(int $id, string $time, int $result, string $kind = 'pick', bool $legacy = false): void
    {
        $at = CarbonImmutable::parse($time, 'Asia/Taipei');
        DB::table('ppb_games')->insert(['id' => $id, 'status'=>'scheduled', 'recommended_at' => $legacy ? $at->addMonth()->utc() : $at->utc()]);
        DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => $id, 'kind' => $kind, 'current_analyst_id' => 7]);
        DB::table('ppb_submissions')->insert(['id' => $id, 'game_id' => $id, 'assignment_id' => $id,
            'kind' => $kind, 'submitted_analyst_id' => 7, 'status' => $legacy ? 'legacy_imported' : 'submitted',
            'legacy_source_pick_id' => $legacy ? $id : null]);
        if ($legacy) {
            DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id' => $id, 'game_id' => $id, 'kind' => $kind,
                'legacy_analyst_id' => 72, 'legacy_is_win' => $result, 'legacy_recommended_time' => $time, 'legacy_is_substitute' => 8]);
        } else {
            DB::table('ppb_evaluation_ratings')->insert(['source_type' => 'v2', 'source_id' => $id, 'subject_type' => 'legacy',
                'subject_id' => 72, 'month' => $at->format('Y-m'), 'source_sha256' => str_repeat('a', 64), 'result_state' => $result]);
        }
    }

    private function production(): void
    {
        // Synthetic config only. LineBusinessFixture installs a fresh HTTP factory with stray requests forbidden.
        $this->app['env'] = 'production';
        config(['app.env' => 'production', 'ppb_line.mode' => 'production', 'ppb_line.wp_publish_enabled' => true,
            'ppb_line.wp_site' => 'https://csdatw.com/', 'ppb_line.wp_user' => 'synthetic', 'ppb_line.wp_app_password' => 'example']);
    }

    public function test_wordpress_order_basic_auth_taipei_rollover_and_exact_payloads(): void
    {
        $this->production();
        $this->travel(30)->minutes();
        Http::fakeSequence()->push(['success'=>true], 200)->push(['ok'=>true], 201)->push(['status'=>'ok'], 200);
        foreach (range(10, 16) as $id) {
            $this->pick($id, "2026-11-$id 12:00:00", $id === 10 ? 1 : 2);
        }
        $this->pick(20, '2026-12-01 00:01:00', 2);
        $this->pick(21, '2026-12-10 13:00:00', 1, 'pick', true);
        $this->pick(22, '2026-12-31 23:59:59', 1);
        $this->pick(23, '2027-01-01 00:01:00', 0);
        $this->pick(24, '2026-12-15 14:00:00', 1, 'long');
        $this->pick(25, '2026-12-14 11:00:00', 1, 'bonus', true);
        $this->pick(26, '2026-12-13 11:00:00', 2, 'bonus');
        $this->pick(27, '2026-12-12 11:00:00', 0, 'bonus');
        DB::table('ppb_pick_results')->insert([
            ['source_type' => 'legacy', 'source_id' => 21, 'game_id' => 21, 'result_state' => 2],
            ['source_type' => 'assignment', 'source_id' => 20, 'game_id' => 20, 'result_state' => 1],
        ]);

        $this->artisan(self::SYNC)->expectsOutput('month=2026-12 entries=2')->expectsOutput('added=2 failed=0')->assertSuccessful();
        Http::assertSentCount(3);
        foreach (Http::recorded() as $i => [$request]) {
            self::assertSame('POST', $request->method());
            self::assertSame(self::WP.($i === 0 ? 'delete-analyst-entries' : 'add-analyst'), $request->url());
            self::assertTrue($request->hasHeader('Authorization', 'Basic '.base64_encode('synthetic:example')));
        }
        self::assertSame(['analyst' => 'Synthetic 7', 'monthly_rate' => '67%', 'monthly_record' => '2-1',
            'last10_rate' => '20%', 'last10_record' => '2-7', 'bonus_rate' => '50%'], Http::recorded()[1][0]->data());
        self::assertSame(['analyst' => 'Synthetic 8', 'monthly_rate' => '0%', 'monthly_record' => '0-0',
            'last10_rate' => '未達10場', 'last10_record' => '未達10場', 'bonus_rate' => '未分析'], Http::recorded()[2][0]->data());
    }

    public function test_plugin_counts_and_ids_confirm_full_sync_and_encrypted_snapshot_restore(): void
    {
        $this->production();
        $this->pick(20, '2026-12-10 10:00:00', 1);
        $this->pick(21, '2026-12-11 10:00:00', 2, 'bonus');
        $entries = [
            7 => ['analyst' => 'Synthetic 7', 'monthly_rate' => '100%', 'monthly_record' => '1-0',
                'last10_rate' => '未達10場', 'last10_record' => '未達10場', 'bonus_rate' => '0%'],
            8 => ['analyst' => 'Synthetic 8', 'monthly_rate' => '0%', 'monthly_record' => '0-0',
                'last10_rate' => '未達10場', 'last10_record' => '未達10場', 'bonus_rate' => '未分析'],
        ];
        $sequence = Http::fakeSequence();
        foreach ([12, 0] as $deleted) {
            $sequence->push(['deleted' => $deleted], 200)
                ->push(['entry_id' => 101], 200)->push(['entry_id' => 102], 201);
        }

        $this->artisan(self::SYNC)->expectsOutput('added=2 failed=0')->assertSuccessful();
        Http::assertSentCount(3);
        $snapshots = app(RankingSnapshots::class);
        $expected = ['month' => '2026-12', 'entries' => $entries, 'count' => 2];
        self::assertStringNotContainsString('Synthetic 7', Storage::disk('local')->get(RankingSnapshots::PATH));
        self::assertSame($expected, $snapshots->read()['last-success']);

        // Changing the roster distinguishes replay from a fresh calculation.
        DB::table('ppb_analysts')->where('id', 7)->update(['name' => '新名稱']);
        $this->artisan(self::SYNC, ['--restore' => 'last-success'])->expectsOutput('added=2 failed=0')->assertSuccessful();
        self::assertSame($expected, $snapshots->read()['last-success']);
        $payloads = [[], ...array_values($entries)];
        Http::assertSentCount(2 * count($payloads));
        foreach (Http::recorded() as $i => [$request]) {
            $slot = $i % count($payloads);
            self::assertSame('POST', $request->method());
            self::assertSame(self::WP.($slot === 0 ? 'delete-analyst-entries' : 'add-analyst'), $request->url());
            self::assertSame($payloads[$slot], $request->data());
        }
    }

    public function test_plugin_accepts_positive_digit_string_ids_and_consistent_flags(): void
    {
        $this->production();
        Http::fakeSequence()->push(['deleted' => 0, 'success' => true])
            ->push(['entry_id' => '101'])->push(['entry_id' => '102', 'status' => 'success'], 201);
        $this->artisan(self::SYNC)->assertSuccessful();
    }

    public function test_dry_run_needs_no_credentials_and_nine_regular_picks_are_not_ten(): void
    {
        foreach (range(10, 18) as $id) {
            $this->pick($id, "2026-02-$id 10:00:00", $id === 18 ? 0 : 1);
        }
        $this->pick(20, '2026-02-20 10:00:00', 1);
        $this->pick(21, '2026-02-21 10:00:00', 1);
        DB::table('ppb_submissions')->where('id', 20)->update(['status'=>'draft']);
        DB::table('ppb_games')->where('id', 21)->update(['status'=>'cancelled']);
        DB::table('ppb_submissions')->where('id', 12)->update(['status'=>'changes_requested','submitted_at'=>now()]);
        $this->pick(19, '2026-02-01 10:00:00', 0, 'bonus');
        $this->artisan(self::SYNC, ['--dry-run' => true, '--month' => '2026-02'])
            ->expectsOutput('month=2026-02 entries=2')->expectsOutputToContain('"monthly_record":"8-0"')->assertSuccessful();
        $entry = app(WordPressRanking::class)->entries('2026-02')[7];
        self::assertSame('未達10場', $entry['last10_rate']);
        self::assertSame('未分析', $entry['bonus_rate']);
        $this->production();
        $this->artisan(self::SYNC, ['--dry-run' => true])->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_invalid_months_are_rejected_before_any_side_effect(): void
    {
        $this->production();
        foreach (['2026-00', '2026-13', '2026-1', '2025-01-01', 'bad'] as $month) {
            foreach ([self::SYNC, self::CREATE] as $command) {
                $this->artisan($command, ['--month' => $month])->assertExitCode(2);
            }
        }
        $this->assertDatabaseCount('ppb_evaluations', 0);
        Http::assertNothingSent();
    }

    public function test_production_gates_empty_roster_and_concurrent_run_cannot_delete(): void
    {
        $this->production();
        $this->app['env'] = 'testing';
        $this->artisan(self::SYNC)->assertFailed();
        $this->app['env'] = 'production';
        foreach (['app.env' => 'staging', 'ppb_line.mode' => 'test', 'ppb_line.wp_publish_enabled' => false,
            'ppb_line.wp_site' => 'https://example.invalid', 'ppb_line.wp_user' => '', 'ppb_line.wp_app_password' => ''] as $key => $value) {
            $before = config($key);
            config([$key => $value]);
            $this->artisan(self::SYNC)->assertFailed();
            config([$key => $before]);
        }
        Cache::lock('ppb:wp:analyst-ranking', 60)->get(function () {
            $this->artisan(self::SYNC)->assertFailed();
        });
        DB::table('ppb_analysts')->update(['user_type' => 2]);
        $this->artisan(self::SYNC)->assertFailed();
        Http::assertNothingSent();
    }

    public function test_invalid_local_profile_stops_before_deletion_and_transport_failure_releases_lock(): void
    {
        $this->production();
        DB::table('ppb_analysts')->where('id', 8)->update(['name' => ' ']);
        $this->artisan(self::SYNC)->expectsOutputToContain('WordPress untouched')->assertFailed();
        Http::assertNothingSent();
        DB::table('ppb_analysts')->where('id', 8)->update(['name' => 'Restored']);
        $attempts = 0;
        Http::fake(function ($request) use (&$attempts) {
            $attempts++;
            if ($attempts === 1) {
                throw new \RuntimeException('Must not leak credentials');
            }

            return Http::response(['status'=>'success'], 200);
        });
        $this->artisan(self::SYNC)->expectsOutput('WP delete failed: transport error')->assertFailed();
        self::assertSame(1, $attempts);
        $this->artisan(self::SYNC)->assertSuccessful();
        self::assertSame(4, $attempts);
    }

    public static function badDeletes(): array
    {
        return [[201, ['deleted' => 12]], [302, ['deleted' => 12]], [500, ['deleted' => 12]], [200, ['success' => false]]];
    }

    #[DataProvider('badDeletes')]
    public function test_failed_delete_never_adds_entries(int $status, array $body): void
    {
        $this->production();
        Http::fakeSequence()->push($body, $status);
        $this->artisan(self::SYNC)->expectsOutputToContain("delete failed: HTTP $status")->assertFailed();
        Http::assertSentCount(1);
    }

    public static function invalidPluginResults(): array
    {
        return [
            'add result on delete' => [true, ['entry_id' => 101], 200],
            'delete result on add' => [false, ['deleted' => 12], 200],
            'accepted but incomplete' => [false, ['success' => true], 202],
            'unexpected no content' => [false, ['entry_id' => 101], 204],
            'redirect' => [false, ['entry_id' => 101], 302],
        ];
    }

    #[DataProvider('invalidPluginResults')]
    public function test_invalid_plugin_result_never_promotes_snapshot(bool $deleting, array $body, int $status): void
    {
        $this->production();
        $sequence = Http::fakeSequence()->push(['ok' => true])->push(['ok' => true])->push(['ok' => true]);
        if (! $deleting) {
            $sequence->push(['deleted' => 12]);
        }
        $sequence->push($body, $status);
        $this->artisan(self::SYNC)->assertSuccessful();
        $snapshots = app(RankingSnapshots::class);
        $before = $snapshots->read()['last-success'];
        DB::table('ppb_analysts')->where('id', 7)->update(['name' => '新名稱']);
        $this->artisan(self::SYNC)->expectsOutputToContain("failed: HTTP $status")->assertFailed();
        Http::assertSentCount($deleting ? 4 : 5);
        self::assertSame($before, $snapshots->read()['last-success']);
    }

    public function test_add_failure_stops_before_remaining_analysts(): void
    {
        $this->production();
        Http::fakeSequence()->push(['success'=>true])->push(['error' => 'private'], 503);
        $this->artisan(self::SYNC)->expectsOutput('WP add analyst_id=7 failed: HTTP 503')
            ->expectsOutput('added=0 failed=1')->assertFailed();
        Http::assertSentCount(2);
    }

    public function test_failed_batch_preserves_success_and_can_replay_either_snapshot(): void
    {
        $this->production();
        Http::fakeSequence()->push(['ok'=>true])->push(['ok'=>true])->push(['ok'=>true])
            ->push(['ok'=>true])->push(['ok'=>true])->push('<html>error</html>')
            ->push(['ok'=>true])->push(['ok'=>true])->push(['ok'=>true])->push(['ok'=>true])->push(['ok'=>true])->push(['ok'=>true]);
        $this->artisan(self::SYNC)->assertSuccessful();
        DB::table('ppb_analysts')->where('id', 7)->update(['name' => 'Changed']);
        $this->artisan(self::SYNC)->expectsOutputToContain('expected=2 confirmed=1')->assertFailed();
        self::assertStringNotContainsString('Changed', Storage::disk('local')->get(RankingSnapshots::PATH));
        $this->artisan(self::SYNC, ['--restore'=>'pending', '--dry-run'=>true])->expectsOutputToContain('Changed')->assertSuccessful();
        Http::assertSentCount(6);
        $this->artisan(self::SYNC, ['--restore'=>'last-success'])->assertSuccessful();
        $this->artisan(self::SYNC, ['--restore'=>'pending'])->assertSuccessful();
        self::assertSame('Synthetic 7', Http::recorded()[7][0]['analyst']);
        self::assertSame('Changed', Http::recorded()[10][0]['analyst']);
        $this->artisan(self::SYNC, ['--restore'=>'previous', '--dry-run'=>true])->expectsOutputToContain('Synthetic 7')->assertSuccessful();
    }

    public function test_missing_or_damaged_snapshot_blocks_remote_delete(): void
    {
        $this->production();
        $this->artisan(self::SYNC, ['--restore'=>'last-success'])->assertFailed();
        $this->artisan(self::SYNC, ['--restore'=>'../bad'])->assertExitCode(2);
        Storage::disk('local')->put(RankingSnapshots::PATH, 'invalid');
        $this->artisan(self::SYNC)->assertFailed();
        Http::assertNothingSent();
    }

    public static function ambiguousResponses(): array
    {
        return [
            [['deleted' => 12, 'ok' => false]], [['deleted' => 12, 'errors' => ['失敗']]],
            [['entry_id' => 101, 'success' => 'false']], [['entry_id' => 101, 'error' => 'boom']],
            [['entry_id' => 101, 'status' => 'failed']], [['deleted' => -1]], [['deleted' => 1.5]],
            [['deleted' => true]], [['entry_id' => 0]], [['entry_id' => '0']], [['entry_id' => -1]],
            [['entry_id' => true]], [['entry_id' => '1.5']], [['entry_id' => '1e2']], ['true'],
            [['success'=>'false']], [['success'=>'0']], [['success'=>0]], [['success'=>false]],
            [['ok'=>false]], [['ok'=>true, 'success'=>'false']], [['success'=>true, 'status'=>'failed']],
            [['message'=>'unknown']], [[]], [['status'=>'error']], [['ok'=>true, 'error'=>'失敗']],
            [['status'=>'success', 'errors'=>['失敗']]], [['success'=>true, 'error'=>'0']],
        ];
    }

    #[DataProvider('ambiguousResponses')]
    public function test_ambiguous_http_200_aborts_both_operations_and_preserves_success(array|string $body): void
    {
        $this->production();
        Http::fakeSequence()->push(['ok'=>true])->push(['status'=>'ok'])->push(['success'=>true])
            ->push($body)->push(['success'=>true])->push($body);
        $this->artisan(self::SYNC)->assertSuccessful();
        $snapshots = app(RankingSnapshots::class);
        $before = $snapshots->read()['last-success'];
        DB::table('ppb_analysts')->where('id', 7)->update(['name'=>'新名稱']);
        $this->artisan(self::SYNC)->assertFailed();
        Http::assertSentCount(4);
        self::assertSame($before, $snapshots->read()['last-success']);
        $this->artisan(self::SYNC)->assertFailed();
        Http::assertSentCount(6);
        self::assertSame($before, $snapshots->read()['last-success']);
        self::assertNotSame($before, $snapshots->read()['pending']);
    }
}
