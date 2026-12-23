<?php

namespace Tests\Feature;

use App\Services\Ppb\Evaluation\LegacyReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class LegacySnapshotRefreshTest extends TestCase
{
    use \Tests\Support\CutoverSourceFixture;
    private const MIGRATION = '2026_11_26_000015_import_legacy_snapshot_20261126.php';
    private string $fixtureDirectory;
    private array $fixture;
    private mixed $oldRelease;

    protected function setUp(): void
    {
        parent::setUp();
        $this->oldRelease = $_SERVER['PPB_V2_RELEASE_COMMIT'] ?? null;
        $_SERVER['PPB_V2_RELEASE_COMMIT'] = str_repeat('a', 40);
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        $this->app->instance(LegacyReader::class, Mockery::mock(LegacyReader::class));

        // Exercise the actual V2 foreign keys and unique constraints. The
        // MySQL-only username migration is unrelated to these tables' writes.
        foreach ([
            '2026_11_03_000001_create_ppb_security_tables.php',
            '2026_11_03_000003_create_ppb_operations_tables.php',
            '2026_11_04_000004_expand_ppb_schedule.php',
            '2026_11_05_000006_create_ppb_legacy_pick_contents.php',
            '2026_11_05_000007_create_ppb_legacy_wp_articles.php',
            '2026_11_06_000008_add_ppb_publication_lineage.php',
            '2026_11_06_000009_add_ppb_submission_source.php',
            '2026_11_06_000010_add_ppb_submission_workflow.php',
            '2026_11_14_000011_create_ppb_evaluation_tables.php',
            '2026_11_26_000014_add_ppb_evaluation_video_staff_fields.php',
            '2026_12_11_000024_create_ppb_game_expert_publications.php',
            '2026_12_14_000026_add_legacy_pick_game_code.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

        $this->fixtureDirectory = sys_get_temp_dir().'/ppb-legacy-import-test-'.Str::uuid();
        File::makeDirectory($this->fixtureDirectory);
        $this->fixture = [
            'games' => [[
                'id' => 8100, 'game_type' => 2, 'game_number' => 17,
                'recommended_time' => '2026-11-08 11:00:00', 'lottery_no' => '0008',
                'matchup' => 'TestLeague Away@Home', 'league' => 'TestLeague', 'away' => 'Away', 'home' => 'Home',
                'prediction' => '推 讓分 -1.5', 'play_type' => 1, 'play_value' => '-1.5', 'market_type' => 1,
                'reviewer_id' => 51, 'cancelled' => false, 'has_long' => true,
            ]],
            'picks' => [
                [
                    'id' => 11001, 'game_id' => 8100, 'kind' => 'short', 'slot' => 1,
                    'analyst_id' => 51, 'is_substitute' => 55, 'is_win' => 1,
                    'recommend' => 'First pick', 'analysis' => 'First analysis', 'long_url' => null,
                ],
                [
                    'id' => 11002, 'game_id' => 8100, 'kind' => 'long', 'slot' => 1,
                    'analyst_id' => 55, 'is_substitute' => 0, 'is_win' => null,
                    'recommend' => null, 'analysis' => null, 'long_url' => 'https://csdatw.com/synthetic-test/',
                ],
            ],
            'analysts' => [['id' => 51, 'name' => 'Sample Analyst'], ['id' => 55, 'name' => 'Unmapped Analyst']],
            'videos' => [[
                'id' => 700, 'month' => '2026-11', 'date' => '2026-11-08', 'week_label' => '第一周',
                'sport_tag' => 'TestSport', 'host' => 'Test Host', 'guest1' => 'Sample Analyst',
                'guest2' => 'Unmapped Analyst', 'guest3' => null, 'editor' => 'Test Editor',
            ]],
            'fixtures' => [[
                'id' => 2301, 'game_time' => '2026-11-08 19:00:00', 'sport' => 'TestSport',
                'league' => 'TestLeague', 'away' => 'Away', 'home' => 'Home',
            ]],
        ];
        DB::table('ppb_analysts')->insert(['id' => 7, 'name' => 'Internal Label', 'display_name' => 'Sample Analyst']);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixtureDirectory)) {
            File::deleteDirectory($this->fixtureDirectory);
        }
        if ($this->oldRelease === null) unset($_SERVER['PPB_V2_RELEASE_COMMIT']); else $_SERVER['PPB_V2_RELEASE_COMMIT'] = $this->oldRelease;
        parent::tearDown();
    }

    private function writeSnapshot(): void
    {
        $manifest = [];
        foreach ($this->fixture as $name => $rows) {
            $bytes = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            file_put_contents($this->fixtureDirectory.'/'.$name.'.json', $bytes);
            $manifest[$name.'.json'] = ['rows' => count($rows), 'sha256' => hash('sha256', $bytes)];
        }
        file_put_contents($this->fixtureDirectory.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    private function backup(): string
    {
        // Synthetic private backup fixture, never production credentials or data.
        $dump = $this->fixtureDirectory.'/v2-backup.sql';
        file_put_contents($dump, 'SYNTHETIC TEST BACKUP'); chmod($dump, 0600);
        $receipt = $this->fixtureDirectory.'/receipt.json';
        file_put_contents($receipt, json_encode(['file' => basename($dump), 'database' => DB::connection()->getDatabaseName(),
            'commit' => str_repeat('a', 40), 'created_at' => time(), 'sha256' => hash_file('sha256', $dump)]));
        chmod($receipt, 0600);
        return $receipt;
    }

    private function refresh(bool $apply = false, bool $updateVideos = false): array
    {
        $this->writeSnapshot();
        return app(\App\Services\Ppb\LegacySnapshot\SnapshotRefresh::class)->run($this->fixtureDirectory, $apply, $apply ? $this->backup() : null, $apply, $updateVideos);
    }

    public function test_import_binds_the_next_day_fixture_after_recommendation(): void
    {
        $this->fixture['games'][0]['recommended_time'] = '2026-12-23 16:00:00';
        $this->fixture['fixtures'][0]['game_time'] = '2026-12-24 09:00:00';
        $this->fixture['fixtures'][] = ['id'=>2302, 'game_time'=>'2026-12-23 16:00:00'] + $this->fixture['fixtures'][0];
        $this->refresh(true);
        $game = DB::table('ppb_games')->where('id', 8100)->first();
        self::assertSame('fixture', $game->matchup_mode);
        self::assertSame('2026-12-24 01:00:00', $game->starts_at);
        self::assertSame('2301', (string) DB::table('ppb_sport_fixtures')->where('id', $game->fixture_id)->value('source_id'));
    }

    public function test_reimport_preserves_manual_game_but_resolves_cross_day_time_without_binding(): void
    {
        $this->fixture['games'][0]['recommended_time'] = '2026-12-23 16:00:00';
        $fixture = $this->fixture['fixtures'][0];
        $this->fixture['fixtures'] = [];
        $this->refresh(true);
        $this->fixture['fixtures'][] = ['game_time'=>'2026-12-24 11:30:00'] + $fixture;
        $this->refresh(true);
        $game = \App\Models\PpbGame::findOrFail(8100);
        self::assertSame('12月24日 11:30', app(\App\Services\Ppb\GameStartTime::class)->articleTime($game));
        self::assertNull($game->fresh()->fixture_id);
        self::assertNull($game->fresh()->starts_at);
    }

    public function test_dry_run_reports_inserts_but_never_writes_to_v2_even_temporarily(): void
    {
        $writes = [];
        DB::listen(function ($event) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|create|alter|drop|replace)\b/i', $event->sql)) $writes[] = $event->sql;
        });
        $result = $this->refresh();
        self::assertSame(1, $result['tables']['ppb_games']['inserted']);
        self::assertSame(2, $result['tables']['ppb_submissions']['inserted']);
        self::assertSame([], $writes);
        self::assertSame(0, DB::table('ppb_games')->count());
        self::assertSame(0, DB::table('ppb_schedule_scopes')->count());
    }

    public function test_apply_is_idempotent_and_refreshes_source_results_without_changing_v2_edits(): void
    {
        $preview = $this->refresh();
        $first = $this->refresh(true);
        self::assertSame($preview, $first);
        $before = DB::table('ppb_submissions')->get()->toJson();
        $second = $this->refresh(true);
        self::assertSame(0, $second['tables']['ppb_submissions']['inserted']);
        self::assertSame($before, DB::table('ppb_submissions')->get()->toJson());
        $this->fixture['picks'][0]['is_win'] = 2;
        $this->refresh(true);
        self::assertSame(2, DB::table('ppb_legacy_pick_contents')->where('source_pick_id', 11001)->value('legacy_is_win'));
        DB::table('ppb_submissions')->where('legacy_source_pick_id', 11001)->update(['status' => 'submitted', 'analysis_text' => 'V2 NEW CONTENT']);
        $this->fixture['picks'][0]['analysis'] = 'SOURCE CHANGE';
        $conflicts = $this->refresh(true);
        self::assertSame(1, $conflicts['conflicts']['picks_skipped_lineage']);
        self::assertSame('V2 NEW CONTENT', DB::table('ppb_submissions')->where('legacy_source_pick_id', 11001)->value('analysis_text'));
        self::assertSame('First analysis', DB::table('ppb_legacy_pick_contents')->where('source_pick_id', 11001)->value('short_analysis'));
    }

    public function test_apply_requires_a_confirmed_fresh_matching_private_backup_and_integrity(): void
    {
        $this->writeSnapshot();
        $this->artisan('ppb:import-legacy-snapshot', ['dir' => $this->fixtureDirectory, '--apply' => true])
            ->expectsOutputToContain('V2_BACKUP_CONFIRMATION_REQUIRED')->assertFailed();
        $receipt = $this->backup(); file_put_contents($this->fixtureDirectory.'/v2-backup.sql', 'TAMPERED');
        $this->artisan('ppb:import-legacy-snapshot', ['dir' => $this->fixtureDirectory, '--apply' => true, '--confirm-v2-backup' => true, '--backup-receipt' => $receipt])
            ->expectsOutputToContain('V2_BACKUP_RECEIPT_INVALID')->assertFailed();
        file_put_contents($this->fixtureDirectory.'/picks.json', '[]');
        $this->artisan('ppb:import-legacy-snapshot', ['dir' => $this->fixtureDirectory])->assertFailed();
        self::assertSame(0, DB::table('ppb_games')->count());
    }

    public function test_july_through_december_import_populates_the_public_performance_months(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-12 12:00', 'Asia/Taipei'));
        $game = $this->fixture['games'][0]; $pick = $this->fixture['picks'][0];
        $this->fixture['games'] = $this->fixture['picks'] = $this->fixture['videos'] = $this->fixture['fixtures'] = [];
        foreach (range(7, 12) as $month) {
            $this->fixture['games'][] = array_replace($game, ['id' => 8100 + $month, 'recommended_time' => sprintf('2026-%02d-08 11:00:00', $month)]);
            $this->fixture['picks'][] = array_replace($pick, ['id' => 11000 + $month, 'game_id' => 8100 + $month, 'is_substitute' => 0]);
        }
        $this->mock(\App\Services\Ppb\Evaluation\EvaluationSubjects::class, function ($mock) {
            $mock->shouldReceive('mappings')->andReturn([51 => 7]);
            $mock->shouldReceive('all')->andReturn([['type'=>'v2','id'=>7,'user_type' => 0, 'native_id' => 7, 'label' => 'Synthetic Analyst', 'sort' => 1]]);
        });
        \Illuminate\Support\Facades\Schema::create('ppb_line_manuscript_states', fn ($t) => [$t->id(), $t->integer('assignment_id'), $t->boolean('open_substitute')]);
        $this->refresh(true);
        $this->get('/analysts/performance')->assertOk();
        $this->getJson('/analysts/performance/months')->assertOk()->assertJsonPath('data.5.label','2026/7月')->assertJsonPath('data.3.label','2026/9月');
        self::assertSame(['2026-12','2026-11','2026-10','2026-09','2026-08','2026-07'], $this->get('/analysts/performance')->viewData('months')->all());
    }
    private function legacySource(): \PDO { return $this->sourcePDO(); }

    public function test_builtin_source_selects_include_future_games_and_their_picks_without_a_contract(): void
    {
        $pdo = $this->legacySource();
        foreach ([1=>'2026-06-30 23:59:59',2=>'2026-07-01 00:00:00',3=>'2027-01-01 11:00:00'] as $id=>$time) {
            $this->sourceInsert($pdo, 'pay_schedule', $this->sourceGame(['id'=>$id,'recommended_time'=>$time]));
            $this->sourceInsert($pdo, 'pay_analyst_pick', $this->sourcePick(['id'=>10+$id,'gid'=>$id]));
        }
        $rows = \CutoverSnapshotExport::read($pdo);
        self::assertSame([2,3], array_column($rows['games'], 'id'));
        self::assertSame([12,13], array_column($rows['picks'], 'id'));
        foreach (\CutoverSnapshotExport::queries() as $sql) {
            self::assertStringStartsWith('SELECT ', $sql);
            self::assertStringNotContainsString('line_id', $sql);
            \CutoverSnapshotExport::query($sql);
        }
        self::assertSame(2, \CutoverSnapshotExport::export($pdo, $this->fixtureDirectory.'/future-export')['games.json']);
    }

    public function test_direct_source_exports_are_private_and_july_videos_are_exportable(): void
    {
        $pdo = $this->legacySource();
        $directory = $this->fixtureDirectory.'/export';
        self::assertSame(0, \CutoverSnapshotExport::export($pdo, $directory)['analysts.json']);
        self::assertSame(0600, fileperms($directory.'/analysts.json') & 0777);
        self::assertSame(0700, fileperms($directory) & 0777);
        self::assertStringNotContainsString('DO_NOT_EXPORT', file_get_contents($directory.'/analysts.json'));
        $manifest = json_decode(file_get_contents($directory.'/manifest.json'), true);
        self::assertSame(hash_file('sha256', $directory.'/analysts.json'), $manifest['analysts.json']['sha256']);
        \Illuminate\Support\Facades\Schema::create('ppb_legacy_analyst_profiles', function ($t) { $t->unsignedBigInteger('legacy_analyst_id')->primary(); $t->string('line_name')->nullable(); $t->timestamps(); });
        self::assertSame(0, app(\App\Services\Ppb\LegacySnapshot\SnapshotRefresh::class)->run($directory)['tables']['ppb_games']['inserted']);
        $pdo->exec("INSERT INTO pay_video_schedule(id,schedule_date) VALUES(7,'2026-07-01 00:00:00')");
        self::assertSame(1, \CutoverSnapshotExport::export($pdo, $this->fixtureDirectory.'/july-video')['videos.json']);
        foreach (['DELETE FROM x','SELECT SLEEP(1)','SELECT 1; SELECT 2','SELECT * FROM pay_analyst_profiles'] as $sql) {
            try { \CutoverSnapshotExport::query($sql); self::fail('Caller SQL accepted'); }
            catch (RuntimeException $e) { self::assertSame('EXPORT_SELECT_NOT_BUILT_IN', $e->getMessage()); }
        }
    }

    public function test_explicit_000018_mapping_and_display_name_refresh_never_write_formal_line_binding(): void
    {
        \Illuminate\Support\Facades\Schema::table('ppb_analysts', function ($t) { $t->string('line_name')->nullable(); $t->string('line_id')->nullable(); });
        \Illuminate\Support\Facades\Schema::create('ppb_legacy_analyst_profiles', function ($t) { $t->unsignedBigInteger('legacy_analyst_id')->primary(); $t->string('line_name')->nullable(); $t->timestamps(); });
        \Illuminate\Support\Facades\Schema::create('ppb_legacy_analyst_links', function ($t) { $t->unsignedBigInteger('legacy_analyst_id')->primary(); $t->unsignedBigInteger('analyst_id')->unique(); });
        DB::table('ppb_analysts')->insert(['id' => 8, 'name' => 'Explicit Target', 'line_id' => 'SYNTHETIC_PROTECTED']);
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id' => 51, 'analyst_id' => 8]);
        $this->fixture['analyst_line_names'] = [['legacy_analyst_id' => 51, 'line_name' => 'Synthetic LINE Name']];
        // Sidecar uses legacy_analyst_id instead of id; count/hash still enforced.
        $this->refresh(true);
        self::assertSame(8, DB::table('ppb_submissions')->where('legacy_source_pick_id', 11001)->value('submitted_analyst_id'));
        self::assertSame('Synthetic LINE Name', DB::table('ppb_analysts')->where('id', 8)->value('line_name'));
        self::assertNull(DB::table('ppb_analysts')->where('id', 7)->value('line_name'));
        DB::table('ppb_analysts')->where('id', 8)->update(['line_name' => 'V2 Edited Name']);
        $this->fixture['analyst_line_names'][0]['line_name'] = 'Source Changed';
        $this->refresh(true);
        self::assertSame('V2 Edited Name', DB::table('ppb_analysts')->where('id', 8)->value('line_name'));
        self::assertSame('SYNTHETIC_PROTECTED', DB::table('ppb_analysts')->where('id', 8)->value('line_id'));
        self::assertSame(1, DB::table('ppb_legacy_analyst_links')->count());
    }

    public function test_000016_000017_verified_reassignment_is_idempotent_without_recreating_slots(): void
    {
        DB::table('ppb_analysts')->insert(['id' => 8, 'name' => 'Synthetic Replacement']);
        $this->fixture['analysts'] = [['id' => 24, 'name' => 'Sample Analyst'], ['id' => 15, 'name' => 'Synthetic Replacement']];
        $this->fixture['picks'] = [array_replace($this->fixture['picks'][0], ['id' => 3988, 'analyst_id' => 24, 'slot' => 4, 'is_substitute' => 0])];
        $this->mock(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->shouldReceive('mappings')->andReturn([24 => 7, 15 => 8]);
        $this->refresh(true);
        $this->fixture['picks'][0]['analyst_id'] = 15;
        $this->refresh(true); $this->refresh(true);
        self::assertSame(15, DB::table('ppb_legacy_pick_contents')->where('source_pick_id', 3988)->value('legacy_analyst_id'));
        self::assertSame(8, DB::table('ppb_submissions')->where('legacy_source_pick_id', 3988)->value('submitted_analyst_id'));
        self::assertSame(8, DB::table('ppb_assignments')->where('slot_no', 4)->value('current_analyst_id'));
        self::assertSame(1, DB::table('ppb_assignments')->count());
    }

    public function test_video_source_id_survives_a_date_change_and_preserves_later_v2_edits(): void
    {
        $this->refresh(true);
        $id = DB::table('ppb_evaluation_videos')->value('id');
        $this->fixture['videos'][0]['date'] = '2026-11-15';
        self::assertSame(1, $this->refresh(true)['conflicts']['videos']);
        $this->refresh(true, true); $this->refresh(true);
        self::assertSame(1, DB::table('ppb_evaluation_videos')->count());
        self::assertSame($id, DB::table('ppb_evaluation_videos')->value('id'));
        self::assertSame('2026-11-14 16:00:00', DB::table('ppb_evaluation_videos')->value('scheduled_at'));
        DB::table('ppb_evaluation_videos')->where('id', $id)->update(['host_name' => 'V2 edit']);
        $this->fixture['videos'][0]['host'] = 'Source edit';
        self::assertSame(1, $this->refresh(true)['conflicts']['videos']);
        self::assertSame('V2 edit', DB::table('ppb_evaluation_videos')->value('host_name'));
    }

    public function test_a_native_primary_id_collision_is_preserved_and_legacy_lineage_is_stable(): void
    {
        DB::table('ppb_games')->insert(['id' => 8100, 'month_key' => '2026-12', 'game_type' => 1, 'game_number' => 1, 'active_number' => 1,
            'recommended_at' => '2026-12-01 03:00:00', 'status' => 'scheduled', 'sport' => 'other', 'home_team' => 'H', 'away_team' => 'A', 'matchup_text' => 'NATIVE']);
        $this->refresh(true); $this->refresh(true);
        self::assertSame(2, DB::table('ppb_games')->count());
        self::assertSame('NATIVE', DB::table('ppb_games')->where('id', 8100)->value('matchup_text'));
        self::assertNotSame(8100, DB::table('ppb_submissions')->value('game_id'));
        self::assertSame(2, DB::table('ppb_submissions')->count());
    }

    public function test_v2_removed_legacy_picks_are_not_resurrected_and_pre_july_is_rejected(): void
    {
        DB::table('ppb_schedule_events')->insert(['game_id' => 8100, 'event' => 'manuscript.legacy_removed',
            'detail_json' => json_encode(['source_pick_ids' => [11001,11002]]), 'created_at' => now()]);
        self::assertSame(1, $this->refresh(true)['conflicts']['games_removed_in_v2']);
        self::assertSame(0, DB::table('ppb_games')->count());
        self::assertSame(0, DB::table('ppb_submissions')->count());
        $this->fixture['games'][0]['recommended_time'] = '2026-06-30 23:59:59';
        $this->writeSnapshot();
        $this->artisan('ppb:import-legacy-snapshot', ['dir' => $this->fixtureDirectory])
            ->expectsOutputToContain('V2_SNAPSHOT_DATE_OUTSIDE_OWNER_SCOPE')->assertFailed();
    }

    public function test_stale_wrong_database_and_public_backup_receipts_are_rejected_without_writes(): void
    {
        $this->writeSnapshot();
        foreach (['stale','wrong_database','public','missing_backup'] as $case) {
            $receipt = $this->backup(); $body = json_decode(file_get_contents($receipt), true);
            if ($case === 'stale') $body['created_at'] = time() - 3601;
            if ($case === 'wrong_database') $body['database'] = 'NOT_THE_V2_DATABASE';
            if ($case === 'public') chmod($receipt, 0644);
            if ($case === 'missing_backup') $body['file'] = 'missing.sql';
            file_put_contents($receipt, json_encode($body));
            $this->artisan('ppb:import-legacy-snapshot', ['dir' => $this->fixtureDirectory, '--apply' => true, '--confirm-v2-backup' => true, '--backup-receipt' => $receipt])
                ->expectsOutputToContain('V2_BACKUP_RECEIPT_INVALID')->assertFailed();
            self::assertSame(0, DB::table('ppb_games')->count());
        }
    }

    public function test_000017_preserves_unlinked_disposition_while_repairing_the_verified_slot(): void
    {
        DB::table('ppb_analysts')->insert(['id' => 8, 'name' => 'Synthetic Replacement']);
        $this->fixture['analysts'] = [['id' => 24, 'name' => 'Sample Analyst'], ['id' => 15, 'name' => 'Synthetic Replacement']];
        $this->fixture['picks'] = [array_replace($this->fixture['picks'][0], ['id' => 3988, 'analyst_id' => 24, 'slot' => 4, 'is_substitute' => 0])];
        $this->mock(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->shouldReceive('mappings')->andReturn([24 => 7, 15 => 8]);
        $this->refresh(true);
        DB::table('ppb_submissions')->update(['assignment_id' => null]);
        $this->fixture['picks'][0]['analyst_id'] = 15;
        $this->refresh(true); $this->refresh(true);
        self::assertNull(DB::table('ppb_submissions')->value('assignment_id'));
        self::assertSame(8, DB::table('ppb_assignments')->where('slot_no', 4)->value('current_analyst_id'));
        self::assertSame(8, DB::table('ppb_submissions')->value('submitted_analyst_id'));
    }

    public function test_000017_name_fallback_cannot_steal_an_already_mapped_native_identity(): void
    {
        \Illuminate\Support\Facades\Schema::table('ppb_analysts', fn ($t) => $t->string('line_name')->nullable());
        \Illuminate\Support\Facades\Schema::create('ppb_legacy_analyst_profiles', function ($t) { $t->unsignedBigInteger('legacy_analyst_id')->primary(); $t->string('line_name')->nullable(); $t->timestamps(); });
        $this->mock(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->shouldReceive('mappings')->andReturn([51 => 7]);
        $this->fixture['analysts'][1]['name'] = 'Internal Label';
        $this->fixture['analyst_line_names'] = [['legacy_analyst_id' => 55, 'line_name' => 'Must Not Steal']];
        $this->refresh(true);
        self::assertNull(DB::table('ppb_analysts')->where('id', 7)->value('line_name'));
    }

    public function test_backup_commit_must_match_the_deployed_runtime_commit_and_missing_runtime_is_rejected(): void
    {
        $this->writeSnapshot(); $receipt = $this->backup();
        $_SERVER['PPB_V2_RELEASE_COMMIT'] = str_repeat('b', 40);
        $args = ['dir' => $this->fixtureDirectory, '--apply' => true, '--confirm-v2-backup' => true, '--backup-receipt' => $receipt];
        $this->artisan('ppb:import-legacy-snapshot', $args)->expectsOutputToContain('V2_BACKUP_RECEIPT_INVALID')->assertFailed();
        $_SERVER['PPB_V2_RELEASE_COMMIT'] = '';
        $this->artisan('ppb:import-legacy-snapshot', $args)->expectsOutputToContain('V2_DEPLOYED_COMMIT_REQUIRED')->assertFailed();
        self::assertSame(0, DB::table('ppb_games')->count());
        $_SERVER['PPB_V2_RELEASE_COMMIT'] = str_repeat('a', 40);
        $this->artisan('ppb:import-legacy-snapshot', $args)->assertSuccessful();
    }

    public function test_changed_videos_report_ids_week_and_field_names_and_require_explicit_update_option(): void
    {
        $this->refresh(true);
        DB::table('ppb_schedule_events')->where('event', 'snapshot.video_link')->delete();
        DB::table('ppb_evaluation_videos')->update(['host_name' => 'V2 PRIVATE HOST']);
        $preview = $this->refresh();
        self::assertSame([['source_id' => 700, 'week_no' => 1, 'fields' => ['host_name'], 'local_revision_changed' => false]], $preview['video_differences']);
        self::assertStringNotContainsString('V2 PRIVATE HOST', json_encode($preview));
        $this->refresh(true);
        self::assertSame('V2 PRIVATE HOST', DB::table('ppb_evaluation_videos')->value('host_name'));
        $this->artisan('ppb:import-legacy-snapshot', ['dir' => $this->fixtureDirectory, '--update-changed-videos' => true])->assertSuccessful();
        self::assertSame('V2 PRIVATE HOST', DB::table('ppb_evaluation_videos')->value('host_name'));
        $receipt = $this->backup();
        $this->artisan('ppb:import-legacy-snapshot', ['dir' => $this->fixtureDirectory, '--apply' => true, '--confirm-v2-backup' => true, '--backup-receipt' => $receipt, '--update-changed-videos' => true])->assertSuccessful();
        self::assertSame('Test Host', DB::table('ppb_evaluation_videos')->value('host_name'));
        self::assertSame(1, DB::table('ppb_evaluation_videos')->count());
    }

    public function test_dry_run_copies_non_id_primary_keys_and_unique_indexes_before_import(): void
    {
        \Illuminate\Support\Facades\Schema::table('ppb_submissions', fn ($t) => $t->unique('kind', 'synthetic_unique_kind'));
        $this->fixture['picks'][] = array_replace($this->fixture['picks'][0], ['id' => 11003, 'slot' => 2]);
        $this->writeSnapshot();
        $this->artisan('ppb:import-legacy-snapshot', ['dir' => $this->fixtureDirectory])->assertFailed();
        self::assertSame(0, DB::table('ppb_games')->count());
        $this->artisan('ppb:import-legacy-snapshot', ['dir' => $this->fixtureDirectory, '--apply' => true, '--confirm-v2-backup' => true, '--backup-receipt' => $this->backup()])->assertFailed();
        self::assertSame(0, DB::table('ppb_submissions')->count());
    }

    public function test_string_typed_source_export_import_and_reimport_have_zero_author_conflicts(): void
    {
        $pdo = $this->sourcePDO();
        $this->sourceInsert($pdo, 'pay_schedule', $this->sourceGame());
        $this->sourceInsert($pdo, 'pay_analyst_pick', $this->sourcePick());
        $this->sourceInsert($pdo, 'pay_analyst_profiles', ['id'=>51,'analyst_name'=>'Sample Analyst','line_name'=>' Synthetic Display ','user_type'=>0]);
        self::assertIsString($pdo->query('SELECT analyst_name FROM pay_analyst_pick')->fetchColumn());
        $directory = $this->fixtureDirectory.'/string-export';
        \CutoverSnapshotExport::export($pdo, $directory);
        $pick = json_decode(file_get_contents($directory.'/picks.json'),true)[0];
        $game = json_decode(file_get_contents($directory.'/games.json'),true)[0];
        foreach (['id','game_id','slot','analyst_id','is_substitute','is_win'] as $field) self::assertIsInt($pick[$field]);
        foreach (['id','game_type','game_number','play_type','market_type','reviewer_id'] as $field) self::assertIsInt($game[$field]);
        self::assertIsBool($game['has_long']);self::assertFalse($game['cancelled']);self::assertSame('0123',$game['lottery_no']);
        \Illuminate\Support\Facades\Schema::table('ppb_analysts',fn($t)=>$t->string('line_name')->nullable());
        \Illuminate\Support\Facades\Schema::create('ppb_legacy_analyst_profiles',function($t){$t->unsignedBigInteger('legacy_analyst_id')->primary();$t->string('line_name')->nullable();$t->timestamps();});
        $refresh = app(\App\Services\Ppb\LegacySnapshot\SnapshotRefresh::class);
        self::assertSame([], $refresh->run($directory,true,$this->backup(),true)['conflicts']);
        $second=$refresh->run($directory,true,$this->backup(),true);
        self::assertSame([], $second['conflicts']);
        self::assertSame(0,$second['tables']['ppb_submissions']['inserted']);
        self::assertSame(0,$second['tables']['ppb_legacy_pick_contents']['updated']);
    }

    public function test_video_datetime_projection_preserves_date_and_default_excludes_pre_july_rows(): void
    {
        $pdo=$this->sourcePDO();
        $this->sourceInsert($pdo,'pay_video_schedule',['id'=>7,'schedule_date'=>'2026-06-09 00:00:00','matchup'=>'NBA ','schedule_week'=>'第一周']);
        self::assertSame([],\CutoverSnapshotExport::read($pdo)['videos']);
        self::assertSame('2026-06-09',\CutoverSnapshotExport::read($pdo,[],'2026-06')['videos'][0]['date']);
        self::assertSame(0,\CutoverSnapshotExport::export($pdo,$this->fixtureDirectory.'/video')['videos.json']);
    }

    public function test_export_normalization_rejects_invalid_types_and_dates_without_guessing_values(): void
    {
        $this->legacySource();
        foreach ([['games',['play_type'=>'1.5']], ['picks',['analyst_id'=>'not-an-id']],
            ['games',['has_long'=>'false']], ['games',['cancelled'=>null]], ['picks',['is_win'=>'9999999999999999999999999']],
            ['videos',['date'=>'2026-02-30 00:00:00']], ['videos',['date'=>'2026-06-09 junk']]] as [$name,$row]) {
            try { \CutoverSnapshotExport::normalizeRows($name, [$row]); self::fail('Malformed source accepted'); }
            catch (RuntimeException $e) { self::assertStringStartsWith('EXPORT_', $e->getMessage()); }
        }
    }

    public function test_legacy_import_cannot_create_cancelled_games_but_preserves_existing_cancelled_history(): void
    {
        $this->fixture['games'][0]['cancelled']=true;
        $this->refresh(true);
        $game=DB::table('ppb_games')->first();self::assertNotSame('cancelled',$game->status);self::assertNotNull($game->active_number);
        DB::table('ppb_games')->where('id',$game->id)->update(['status'=>'cancelled']);
        $this->refresh(true);
        self::assertSame('cancelled',DB::table('ppb_games')->where('id',$game->id)->value('status'));
    }

    private function expertRefresh(bool $apply=false,bool $confirmed=false):array
    {
        $this->writeSnapshot();
        return app(\App\Services\Ppb\LegacySnapshot\SnapshotRefresh::class)->run($this->fixtureDirectory,$apply,$apply?$this->backup():null,$apply,false,true,$confirmed);
    }
    public function test_expert_ids_export_uses_verified_schedule_field_and_normalizes_pdo_strings():void
    {
        $pdo=$this->sourcePDO();$this->sourceInsert($pdo,'pay_schedule',$this->sourceGame(['expert_id'=>'30847']));
        $rows=\CutoverSnapshotExport::read($pdo)['games'];self::assertSame(30847,$rows[0]['expert_id']);
        self::assertStringContainsString('s.expert_id',\CutoverSnapshotExport::queries()['games']);
        foreach([null,'',0,'0'] as $empty){$row=\CutoverSnapshotExport::normalizeRows('games',[['expert_id'=>$empty]])[0];self::assertTrue(in_array($row['expert_id'],[null,0],true));}
    }
    public function test_expert_identity_dry_run_is_zero_v2_writes_and_reports_planned_insert():void
    {
        $this->fixture['games'][0]['expert_id']=30847;$writes=[];
        DB::listen(function($event)use(&$writes){if(preg_match('/^\s*(insert|update|delete|create|alter|drop|replace)\b/i',$event->sql))$writes[]=$event->sql;});
        $result=$this->expertRefresh();self::assertSame(['inserted'=>1,'updated'=>0,'skipped'=>0],$result['expert_ids']['counts']);
        self::assertSame([],$writes);self::assertSame(0,DB::table('ppb_game_expert_publications')->count());self::assertSame(0,DB::table('ppb_games')->count());
    }
    public function test_expert_identity_apply_requires_explicit_option_confirmation_and_existing_backup_gate():void
    {
        $this->fixture['games'][0]['expert_id']=30847;$this->writeSnapshot();
        $base=['dir'=>$this->fixtureDirectory,'--apply'=>true,'--import-expert-ids'=>true];
        $this->artisan('ppb:import-legacy-snapshot',$base)->expectsOutputToContain('V2_EXPERT_ID_CONFIRMATION_REQUIRED')->assertFailed();
        $this->artisan('ppb:import-legacy-snapshot',$base+['--confirm-expert-ids'=>true])->expectsOutputToContain('V2_BACKUP_CONFIRMATION_REQUIRED')->assertFailed();
        $this->artisan('ppb:import-legacy-snapshot',['dir'=>$this->fixtureDirectory,'--confirm-expert-ids'=>true])->expectsOutputToContain('V2_EXPERT_ID_OPTION_REQUIRED')->assertFailed();
        self::assertSame(0,DB::table('ppb_game_expert_publications')->count());self::assertSame(0,DB::table('ppb_games')->count());
        $this->artisan('ppb:import-legacy-snapshot',$base+['--confirm-expert-ids'=>true,'--confirm-v2-backup'=>true,'--backup-receipt'=>$this->backup()])->assertSuccessful();
        $row=DB::table('ppb_game_expert_publications')->sole();self::assertSame('published',$row->status);self::assertSame(30847,$row->wp_expert_id);self::assertSame('https://csdatw.com',$row->wp_site);
    }
    public function test_expert_import_flag_off_is_unchanged_and_repeat_is_idempotent_without_wp_or_gpt():void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();$this->fixture['games'][0]['expert_id']=30847;
        $this->refresh(true);self::assertSame(0,DB::table('ppb_game_expert_publications')->count());
        $first=$this->expertRefresh(true,true);self::assertSame(1,$first['expert_ids']['counts']['inserted']);$row=(array)DB::table('ppb_game_expert_publications')->sole();
        $dry=$this->expertRefresh();$again=$this->expertRefresh(true,true);
        self::assertSame($dry['expert_ids'],$again['expert_ids']);self::assertSame(['existing_row'=>1],$again['expert_ids']['skipped_reasons']);self::assertSame($row,(array)DB::table('ppb_game_expert_publications')->sole());
        self::assertSame(0,DB::table('ppb_publications')->count());self::assertNull(DB::table('ppb_games')->sole()->wp_locked_at);\Illuminate\Support\Facades\Http::assertNothingSent();
    }
    public function test_expert_identity_resolves_same_cutover_game_mapping_not_equal_primary_keys():void
    {
        // A native game occupies the legacy id. The existing importer must allocate a different V2 id.
        DB::table('ppb_games')->insert(['id'=>8100,'month_key'=>'2026-12','game_type'=>1,'game_number'=>99,'active_number'=>99,'recommended_at'=>'2026-12-20 03:00:00','sport'=>'TestSport','league'=>'NativeLeague','away_team'=>'NativeAway','home_team'=>'NativeHome']);
        $this->fixture['games'][0]['expert_id']=30847;$this->expertRefresh(true,true);
        $row=DB::table('ppb_game_expert_publications')->sole();self::assertNotSame(8100,$row->game_id);
        self::assertSame(8100,json_decode(DB::table('ppb_games')->where('id',$row->game_id)->value('notes'),true)['legacy_source_schedule_id']);
    }
    public static function existingExpertRows():array{return [['pending',null],['processing',30840],['uncertain',null],['published',30840]];}
    #[\PHPUnit\Framework\Attributes\DataProvider('existingExpertRows')]
    public function test_all_existing_expert_rows_are_preserved_byte_for_byte(string $status,?int $id):void
    {
        $this->refresh(true);DB::table('ppb_game_expert_publications')->insert(['game_id'=>8100,'wp_site'=>'https://csdatw.com','wp_expert_id'=>$id,'status'=>$status,'wp_request_id'=>'synthetic-request','payload_sha256'=>str_repeat('b',64),'created_at'=>'2026-01-01 00:00:00','updated_at'=>'2026-01-02 00:00:00']);
        $before=(array)DB::table('ppb_game_expert_publications')->sole();$this->fixture['games'][0]['expert_id']=30847;
        $result=$this->expertRefresh(true,true);self::assertSame(['existing_row'=>1],$result['expert_ids']['skipped_reasons']);self::assertSame($before,(array)DB::table('ppb_game_expert_publications')->sole());
    }
    public static function emptyExpertIds():array{return [['missing'],[null],[''],[0],['0']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('emptyExpertIds')]
    public function test_empty_zero_or_old_snapshot_missing_expert_field_is_skipped(mixed $value):void
    {
        if($value!=='missing')$this->fixture['games'][0]['expert_id']=$value;
        $dry=$this->expertRefresh();$apply=$this->expertRefresh(true,true);self::assertSame($dry['expert_ids'],$apply['expert_ids']);
        self::assertSame(1,$apply['expert_ids']['counts']['skipped']);self::assertSame([$value==='missing'?'field_missing':'empty_or_zero'=>1],$apply['expert_ids']['skipped_reasons']);self::assertSame(0,DB::table('ppb_game_expert_publications')->count());
    }
    public function test_duplicate_expert_source_ids_reject_entire_batch_and_cli_lists_numeric_owners():void
    {
        $this->fixture['games'][0]['expert_id']=30847;$other=$this->fixture['games'][0];$other['id']=8101;$other['game_number']=18;$this->fixture['games'][]=$other;$this->writeSnapshot();
        $this->artisan('ppb:import-legacy-snapshot',['dir'=>$this->fixtureDirectory,'--import-expert-ids'=>true])->expectsOutputToContain('"expert_id":30847,"source_schedule_ids":[8100,8101]')->assertFailed();
        $this->artisan('ppb:import-legacy-snapshot',['dir'=>$this->fixtureDirectory,'--apply'=>true,'--import-expert-ids'=>true,'--confirm-expert-ids'=>true,'--confirm-v2-backup'=>true,'--backup-receipt'=>$this->backup()])->expectsOutputToContain('duplicate_source_expert_id')->assertFailed();
        self::assertSame(0,DB::table('ppb_games')->count());self::assertSame(0,DB::table('ppb_game_expert_publications')->count());
    }
    public function test_expert_already_owned_by_another_v2_game_rejects_and_rolls_back_snapshot_changes():void
    {
        DB::table('ppb_games')->insert(['id'=>9100,'month_key'=>'2026-12','game_type'=>1,'game_number'=>99,'active_number'=>99,'recommended_at'=>'2026-12-20 03:00:00','sport'=>'TestSport','league'=>'NativeLeague','away_team'=>'NativeAway','home_team'=>'NativeHome']);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>9100,'wp_site'=>'https://csdatw.com','wp_expert_id'=>30847,'status'=>'published']);
        $this->fixture['games'][0]['expert_id']=30847;$this->writeSnapshot();
        foreach([false,true] as $apply){
            $args=['dir'=>$this->fixtureDirectory,'--import-expert-ids'=>true];if($apply)$args+=['--apply'=>true,'--confirm-expert-ids'=>true,'--confirm-v2-backup'=>true,'--backup-receipt'=>$this->backup()];
            $this->artisan('ppb:import-legacy-snapshot',$args)->expectsOutputToContain('"existing_game_id":9100')->assertFailed();
            self::assertFalse(DB::table('ppb_games')->where('id',8100)->exists());self::assertSame(1,DB::table('ppb_game_expert_publications')->count());self::assertSame(0,DB::table('ppb_submissions')->count());
        }
    }

    public function test_expert_step_cannot_attach_to_a_conflicting_or_reassigned_source_game():void
    {
        $this->refresh(true);DB::table('ppb_games')->where('id',8100)->update(['recommended_at'=>'2026-11-08 05:00:00']);
        $this->fixture['games'][0]['expert_id']=30847;$result=$this->expertRefresh(true,true);
        self::assertSame(['game_mapping_conflict'=>1],$result['expert_ids']['skipped_reasons']);self::assertSame(0,DB::table('ppb_game_expert_publications')->count());
    }
    public function test_expert_schema_is_required_only_for_opted_in_step_and_never_created_by_import():void
    {
        DB::statement('DROP TABLE ppb_game_expert_publications');$this->fixture['games'][0]['expert_id']=30847;$this->writeSnapshot();
        $this->artisan('ppb:import-legacy-snapshot',['dir'=>$this->fixtureDirectory,'--import-expert-ids'=>true])->expectsOutputToContain('V2_EXPERT_ID_SCHEMA_REQUIRED')->assertFailed();
        $this->refresh(true);self::assertFalse(DB::getSchemaBuilder()->hasTable('ppb_game_expert_publications'));
    }
    public static function invalidExpertIds():array{return [[-1],['12A'],[1.5],[false],[['private'=>'not printed']]];}
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidExpertIds')]
    public function test_invalid_expert_identity_is_fail_closed_without_printing_values(mixed $id):void
    {
        $this->fixture['games'][0]['expert_id']=$id;$this->writeSnapshot();
        $this->artisan('ppb:import-legacy-snapshot',['dir'=>$this->fixtureDirectory,'--import-expert-ids'=>true])->expectsOutputToContain('V2_EXPERT_SOURCE_ID_INVALID')->assertFailed();
        self::assertSame(0,DB::table('ppb_games')->count());self::assertSame(0,DB::table('ppb_game_expert_publications')->count());
    }

    public function test_stored_pick_game_code_is_raw_nullable_gated_and_refresh_idempotent():void
    {
        $migration=require database_path('migrations/2026_12_14_000026_add_legacy_pick_game_code.php');$migration->up();$migration->up();
        $this->fixture['picks'][0]['pick_game_code']='G123';$this->writeSnapshot();
        $before=DB::table('ppb_legacy_pick_contents')->count();$this->refresh(false);self::assertSame($before,DB::table('ppb_legacy_pick_contents')->count());
        $this->refresh(true);$id=$this->fixture['picks'][0]['id'];self::assertSame('G123',DB::table('ppb_legacy_pick_contents')->where('source_pick_id',$id)->value('legacy_pick_game_code'));
        $again=$this->refresh(true);self::assertSame(0,$again['tables']['ppb_legacy_pick_contents']['updated']);
        $migration->down();self::assertFalse(DB::getSchemaBuilder()->hasColumn('ppb_legacy_pick_contents','legacy_pick_game_code'));
    }


    public function test_batch3a_attendance_dry_run_apply_idempotence_deleted_and_unmapped_rows():void {
        (require database_path('migrations/2026_11_27_000019_create_ppb_attendance_deletions.php'))->up();
        $this->fixture['attendance']=[['id'=>1,'gid'=>8100,'uid'=>55,'attendance_status'=>2],['id'=>2,'gid'=>99999,'uid'=>51,'attendance_status'=>1]];$this->writeSnapshot();
        $refresh=app(\App\Services\Ppb\LegacySnapshot\SnapshotRefresh::class);
        $preview=$refresh->run($this->fixtureDirectory,importAttendance:true);self::assertSame(1,$preview['tables']['ppb_evaluation_attendance']['inserted']);self::assertSame(1,$preview['tables']['ppb_evaluation_attendance']['unmapped_game']);self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());
        $importer=new \App\Services\Ppb\LegacySnapshot\SnapshotImporter(DB::connection(),importAttendance:true);
        $importer->importSnapshot($this->fixtureDirectory);$importer->importSnapshot($this->fixtureDirectory);self::assertSame(1,DB::table('ppb_evaluation_attendance')->count());
        self::assertSame(2,(int)DB::table('ppb_evaluation_attendance')->value('attendance_status'));
    }
    public function test_batch3a_duplicate_attendance_blocks_whole_preview_with_counts():void {
        (require database_path('migrations/2026_11_27_000019_create_ppb_attendance_deletions.php'))->up();
        $this->fixture['attendance']=[['id'=>1,'gid'=>8100,'uid'=>55,'attendance_status'=>2],['id'=>2,'gid'=>8100,'uid'=>55,'attendance_status'=>1]];$this->writeSnapshot();
        try{app(\App\Services\Ppb\LegacySnapshot\SnapshotRefresh::class)->run($this->fixtureDirectory,importAttendance:true);self::fail('Duplicates must block');}catch(\App\Services\Ppb\LegacySnapshot\SnapshotAttendanceConflict $e){self::assertSame(1,$e->counts['duplicates']);}
        self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());self::assertSame(0,DB::table('ppb_games')->count());
    }

    public function test_batch3a_cutover_preserves_existing_corrections_and_deleted_tombstones():void {
        (require database_path('migrations/2026_11_27_000019_create_ppb_attendance_deletions.php'))->up();
        $this->fixture['attendance']=[['id'=>1,'gid'=>8100,'uid'=>55,'attendance_status'=>2],['id'=>2,'gid'=>8100,'uid'=>51,'attendance_status'=>2]];$this->writeSnapshot();
        (new \App\Services\Ppb\LegacySnapshot\SnapshotImporter(DB::connection()))->importSnapshot($this->fixtureDirectory);
        $game=DB::table('ppb_games')->value('id');DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'legacy','subject_id'=>51,'game_id'=>$game,'attendance_status'=>1,'revision'=>9]);
        DB::table('ppb_attendance_deletions')->insert(['legacy_record_id'=>1,'legacy_gid'=>8100,'subject_type'=>'legacy','subject_id'=>55,'attendance_status'=>2,'recommended_time'=>'2026-11-08 11:00:00','request_id'=>(string)Str::uuid(),'deleted_at'=>now()]);
        $tombstones=DB::table('ppb_attendance_deletions')->get()->toJson();
        $out=(new \App\Services\Ppb\LegacySnapshot\SnapshotImporter(DB::connection(),importAttendance:true))->importSnapshot($this->fixtureDirectory);
        self::assertSame(1,$out['tables']['ppb_evaluation_attendance']['deleted']);self::assertSame(1,$out['tables']['ppb_evaluation_attendance']['existing']);
        self::assertSame(1,DB::table('ppb_evaluation_attendance')->count());self::assertSame(9,(int)DB::table('ppb_evaluation_attendance')->value('revision'));self::assertSame($tombstones,DB::table('ppb_attendance_deletions')->get()->toJson());
    }

    private function prepareFullHistorySchema(): void
    {
        foreach (['000012','000013','000019','000023','000027','000028','000029','000032'] as $number) {
            (require glob(database_path("migrations/*_{$number}_*.php"))[0])->up();
        }
        (require glob(database_path('migrations/*_000018_*.php'))[0])->createTable();
        (require glob(database_path('migrations/*_000016_*.php'))[0])->createTables();
    }

    private function fullHistorySource(): \PDO
    {
        $pdo = $this->sourcePDO();
        foreach (['author_id','wp_photo','rating_level','analyst_level','sort_id','background','color'] as $field) {
            $pdo->exec("ALTER TABLE pay_analyst_profiles ADD COLUMN $field TEXT");
        }
        $manual = app(\App\Services\Ppb\Evaluation\EvaluationReport::class)->defaults('2026-05');
        $pdo->exec('CREATE TABLE pay_analyst_monthly_evaluation(id INTEGER,analyst_id INTEGER,eval_month TEXT,updated_at TEXT,'.implode(',',array_keys($manual)).')');
        $pdo->exec('CREATE TABLE pay_analyst_monthly_rating(analyst_id INTEGER,rating_month TEXT,rating_level INTEGER)');
        $scores = array_fill_keys(\App\Services\Ppb\Evaluation\LegacyScheduleCalculator::RATING_FIELDS, 10);
        foreach (['recommended_time',...array_keys($scores)] as $field) $pdo->exec("ALTER TABLE pay_analyst_pick ADD COLUMN $field TEXT");
        return $pdo;
    }

    public function test_full_history_skips_deleted_profiles_only_for_monthly_history(): void
    {
        $this->prepareFullHistorySchema();
        $pdo = $this->fullHistorySource();
        $this->sourceInsert($pdo, 'pay_analyst_profiles', ['id'=>20, 'analyst_name'=>'Sample Analyst', 'user_type'=>0]);
        $manual = app(\App\Services\Ppb\Evaluation\EvaluationReport::class)->defaults('2026-05');
        $id = 0;
        foreach ([23=>6, 30=>7, 43=>1, 50=>3, 51=>1, 60=>1, 20=>1] as $analyst => $months) {
            foreach (range(1, $months) as $month) {
                $this->sourceInsert($pdo, 'pay_analyst_monthly_evaluation', ['id'=>++$id, 'analyst_id'=>$analyst,
                    'eval_month'=>sprintf('2026-%02d', $month)] + $manual);
            }
        }
        foreach ([23=>9, 30=>9, 50=>2, 51=>1, 20=>1] as $analyst => $months) {
            foreach (range(1, $months) as $month) {
                $this->sourceInsert($pdo, 'pay_analyst_monthly_rating', ['analyst_id'=>$analyst,
                    'rating_month'=>sprintf('2026-%02d', $month), 'rating_level'=>2]);
            }
        }
        $dir = $this->fixtureDirectory.'/history';
        \CutoverSnapshotExport::export($pdo, $dir, full:true);
        $refresh = app(\App\Services\Ppb\LegacySnapshot\SnapshotRefresh::class);
        foreach ([false, true, true] as $step => $apply) {
            $report = $refresh->run($dir, $apply, $apply ? $this->backup() : null, $apply,
                importExpertIds:true, confirmExpertIds:$apply, importAttendance:true, confirmAttendance:$apply, full:true);
            self::assertSame([], $report['conflicts']);
            foreach (['evaluations'=>19, 'monthly'=>21] as $set => $orphans) {
                $counts = $report['tables'][$set];
                self::assertSame($orphans, $counts['orphan_profile']);
                self::assertSame($orphans, $counts['skipped']);
                self::assertSame($step === 2 ? 0 : 1, $counts['inserted']);
                self::assertSame($step === 2 ? 1 : 0, $counts['existing']);
            }
            $this->assertDatabaseCount('ppb_analysts', 1);
            foreach (['ppb_evaluations', 'ppb_evaluation_ratings'] as $table) {
                $this->assertDatabaseCount($table, $apply ? 1 : 0);
                if ($apply) $this->assertDatabaseHas($table, ['subject_type'=>'legacy', 'subject_id'=>20]);
            }
        }
    }

    public function test_full_history_rejects_a_score_without_a_profile(): void
    {
        $this->prepareFullHistorySchema();
        $pdo = $this->fullHistorySource();
        $this->sourceInsert($pdo, 'pay_analyst_profiles', ['id'=>20, 'analyst_name'=>'Sample Analyst', 'user_type'=>0]);
        $this->sourceInsert($pdo, 'pay_schedule', $this->sourceGame(['reviewer'=>20]));
        $this->sourceInsert($pdo, 'pay_analyst_pick', $this->sourcePick(['analyst_name'=>20, 'recommended_time'=>'2026-11-08 11:00:00']));
        $this->fixture = \CutoverSnapshotExport::read($pdo, full:true);
        $this->fixture['scores'][0]['analyst_id'] = 23;
        foreach ([20, 23] as $pickAuthor) {
            $this->fixture['picks'][0]['analyst_id'] = $pickAuthor;
            $this->writeSnapshot();
            $this->artisan('ppb:import-legacy-snapshot', ['dir'=>$this->fixtureDirectory, '--full-history'=>true,
                '--import-attendance'=>true, '--import-expert-ids'=>true])
                ->expectsOutputToContain('V2_HISTORY_PROFILE_MISSING')->assertFailed();
        }
    }

    public function test_full_history_skips_only_attendance_for_games_absent_from_the_snapshot(): void
    {
        $this->prepareFullHistorySchema();
        $pdo = $this->fullHistorySource();
        $this->sourceInsert($pdo, 'pay_analyst_profiles', ['id'=>20, 'analyst_name'=>'Sample Analyst', 'user_type'=>0]);
        $this->sourceInsert($pdo, 'pay_schedule', $this->sourceGame(['id'=>8100, 'reviewer'=>20]));
        $this->sourceInsert($pdo, 'pay_attendance_record', ['id'=>25, 'gid'=>17, 'uid'=>20, 'attendance_status'=>2]);
        $this->sourceInsert($pdo, 'pay_attendance_record', ['id'=>26, 'gid'=>8100, 'uid'=>20, 'attendance_status'=>1]);
        $dir = $this->fixtureDirectory.'/history';
        \CutoverSnapshotExport::export($pdo, $dir, full:true);

        // Check both counters independently of the importer's overall game count guard.
        $rows = json_decode(file_get_contents($dir.'/attendance.json'), true, 512, JSON_THROW_ON_ERROR);
        $report = (new \App\Services\Ppb\LegacySnapshot\SnapshotAttendance(DB::connection()))->import($rows, [], [8100=>true]);
        self::assertSame(1, $report['orphan_game']);
        self::assertSame(1, $report['unmapped_game']);

        // A coincidentally matching V2 primary key must never receive the orphan.
        DB::table('ppb_games')->insert(['id'=>17, 'month_key'=>'2026-12', 'game_type'=>1, 'game_number'=>1,
            'active_number'=>1, 'recommended_at'=>'2026-12-01 03:00:00', 'sport'=>'other',
            'league'=>'Synthetic', 'home_team'=>'Home', 'away_team'=>'Away']);
        $options = ['dir'=>$dir, '--full-history'=>true, '--import-attendance'=>true, '--import-expert-ids'=>true];
        $apply = ['--apply'=>true, '--backup-receipt'=>$this->backup(), '--confirm-v2-backup'=>true,
            '--confirm-attendance'=>true, '--confirm-expert-ids'=>true];
        foreach ([[], $apply, $apply] as $step => $flags) {
            $this->artisan('ppb:import-legacy-snapshot', $options + $flags)
                ->expectsOutputToContain('"orphan_game":1')->assertSuccessful();
            $this->assertDatabaseCount('ppb_evaluation_attendance', $step === 0 ? 0 : 1);
        }
        $this->assertDatabaseHas('ppb_evaluation_attendance', ['legacy_record_id'=>26, 'game_id'=>8100]);

        // Two V2 rows claiming the same included schedule make its mapping ambiguous.
        DB::table('ppb_games')->where('id', 17)->update(['notes'=>'{"_ppb_legacy_game_v1":true,"legacy_source_schedule_id":8100}']);
        foreach ([[], $apply] as $flags) {
            $this->artisan('ppb:import-legacy-snapshot', $options + $flags)
                ->expectsOutputToContain('V2_HISTORY_COVERAGE_INCOMPLETE')->assertFailed();
        }
    }

    public static function authorChanges(): array
    {
        return [
            'earlier incremental import' => [false, false, false],
            'prior full import with scores' => [true, false, false],
            'target origin already reserved' => [false, true, false],
            'unlinked imported submission' => [false, false, true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('authorChanges')]
    public function test_full_history_syncs_changed_pick_author_and_evaluation(bool $priorFull, bool $occupied, bool $unlinked): void
    {
        $this->prepareFullHistorySchema();
        DB::table('ppb_analysts')->insert(['id'=>9, 'name'=>'Replacement']);
        $pdo = $this->fullHistorySource();
        foreach ([13=>'Sample Analyst', 15=>'Replacement'] as $id=>$name) {
            $this->sourceInsert($pdo, 'pay_analyst_profiles', ['id'=>$id, 'analyst_name'=>$name, 'user_type'=>0]);
        }
        $this->sourceInsert($pdo, 'pay_schedule', $this->sourceGame(['reviewer'=>13]));
        $scores = array_fill_keys(\App\Services\Ppb\Evaluation\LegacyScheduleCalculator::RATING_FIELDS, 10);
        $this->sourceInsert($pdo, 'pay_analyst_pick', $this->sourcePick(['id'=>4352, 'analyst_name'=>13,
            'recommended_time'=>'2026-11-08 11:00:00'] + $scores));
        $refresh = app(\App\Services\Ppb\LegacySnapshot\SnapshotRefresh::class);
        $run = fn($dir, $apply, $full=true) => $refresh->run($dir, $apply, $apply ? $this->backup() : null, $apply,
            importExpertIds:$full, confirmExpertIds:$full && $apply, importAttendance:$full, confirmAttendance:$full && $apply, full:$full);
        $initial = $this->fixtureDirectory.'/initial';
        \CutoverSnapshotExport::export($pdo, $initial, full:$priorFull);
        $run($initial, true, $priorFull);
        $slot = DB::table('ppb_assignments')->sole();
        $body = ['_ppb_legacy_pick_v1'=>true, 'recommend_pick'=>'Synthetic Pick', 'short_analysis'=>'Synthetic Analysis',
            'is_win'=>1, 'is_substitute'=>0, 'legacy_analyst_label'=>'Sample Analyst'];
        DB::table('ppb_submissions')->update(['content_body'=>json_encode($body), 'assignment_id'=>$unlinked ? null : $slot->id]);
        if ($occupied) {
            DB::table('ppb_assignments')->insert(['game_id'=>$slot->game_id, 'kind'=>'pick', 'slot_no'=>2,
                'original_analyst_id'=>9, 'current_analyst_id'=>9, 'status'=>'active']);
        }
        $pdo->exec("UPDATE pay_analyst_pick SET analyst_name=15, is_win=2, is_substitute=1, recommend_pick='Latest',
            short_analysis='Latest analysis', recommended_time='2026-11-08 12:00:00', score_delivery_time=60");
        $incremental = $this->fixtureDirectory.'/incremental';
        \CutoverSnapshotExport::export($pdo, $incremental);
        self::assertSame(1, $run($incremental, true, false)['conflicts']['picks_reconciled_author']);
        $this->assertDatabaseHas('ppb_submissions', ['legacy_source_pick_id'=>4352, 'submitted_analyst_id'=>7]);
        $this->assertDatabaseHas('ppb_assignments', ['id'=>$slot->id, 'current_analyst_id'=>7]);
        $oldHash = DB::table('ppb_legacy_pick_contents')->value('source_sha256');
        $dir = $this->fixtureDirectory.'/changed';
        \CutoverSnapshotExport::export($pdo, $dir, full:true);
        if ($priorFull) {
            DB::table('ppb_evaluation_ratings')->update(['revision'=>2]);
            try {
                $run($dir, true);
                self::fail('An edited V2 rating must block reassignment.');
            } catch (RuntimeException $e) {
                self::assertSame('V2_HISTORY_CONFLICT', $e->getMessage());
            }
            $this->assertDatabaseHas('ppb_assignments', ['id'=>$slot->id, 'current_analyst_id'=>7]);
            $this->assertDatabaseHas('ppb_submissions', ['legacy_source_pick_id'=>4352, 'submitted_analyst_id'=>7]);
            DB::table('ppb_evaluation_ratings')->update(['revision'=>1]);
        }
        $preview = $run($dir, false);
        self::assertSame([], $preview['conflicts']);
        self::assertSame(1, $preview['tables']['picks_author_synced']);
        self::assertSame(['from'=>13, 'to'=>15], $preview['tables']['picks_author_changes'][4352]);
        $this->assertDatabaseHas('ppb_legacy_pick_contents', ['source_pick_id'=>4352, 'legacy_analyst_id'=>13]);
        self::assertSame($preview, $run($dir, true));
        $this->assertDatabaseHas('ppb_legacy_pick_contents', ['source_pick_id'=>4352, 'legacy_analyst_id'=>15,
            'legacy_is_win'=>2, 'legacy_is_substitute'=>1, 'legacy_recommended_time'=>'2026-11-08 12:00:00',
            'recommend_pick'=>'Latest', 'short_analysis'=>'Latest analysis']);
        $hash = DB::table('ppb_legacy_pick_contents')->value('source_sha256');
        self::assertNotSame($oldHash, $hash);
        $synced = json_decode(DB::table('ppb_submissions')->value('content_body'), true);
        self::assertSame(['Latest','Latest analysis',2,1,'Replacement'], [$synced['recommend_pick'],
            $synced['short_analysis'], $synced['is_win'], $synced['is_substitute'], $synced['legacy_analyst_label']]);
        $this->assertDatabaseHas('ppb_submissions', ['legacy_source_pick_id'=>4352, 'submitted_analyst_id'=>9,
            'assignment_id'=>$slot->id, 'status'=>'legacy_imported']);
        $this->assertDatabaseHas('ppb_assignments', ['id'=>$slot->id, 'slot_no'=>1, 'current_analyst_id'=>9, 'original_analyst_id'=>$occupied ? 7 : 9]);
        $this->assertDatabaseCount('ppb_assignments', $occupied ? 2 : 1);
        $this->assertDatabaseHas('ppb_evaluation_ratings', ['source_type'=>'legacy', 'source_id'=>4352, 'subject_id'=>15, 'score_delivery_time'=>60]);
        $subjects = app(\App\Services\Ppb\Evaluation\EvaluationSubjects::class);
        $service = app(\App\Services\Ppb\Evaluation\EvaluationService::class);
        $records = fn($id) => $service->load($subjects->get('legacy', $id), '2026-11')['current']['selected']['records'];
        self::assertSame([], $records(13));
        self::assertSame([4352], array_column($records(15), '_source_id'));
        self::assertSame(2, $records(15)[0]['is_win']);
        $again = $run($dir, true);
        self::assertSame([], $again['conflicts']);
        self::assertSame(0, $again['tables']['picks_author_synced']);
        foreach (['ppb_assignments','ppb_submissions','ppb_legacy_pick_contents'] as $table) {
            self::assertSame(0, $again['tables'][$table]['updated']);
        }
        self::assertSame($hash, DB::table('ppb_legacy_pick_contents')->value('source_sha256'));
    }

    public function test_full_history_keeps_all_duplicate_schedule_numbers_and_their_own_children(): void
    {
        $this->prepareFullHistorySchema();
        (require glob(database_path('migrations/*_000021_*.php'))[0])->up();
        $pdo = $this->fullHistorySource();
        $this->sourceInsert($pdo, 'pay_analyst_profiles', ['id'=>51, 'analyst_name'=>'Sample Analyst', 'user_type'=>0]);
        // 34 repeated labels, including one triple, with both different and identical times.
        $numbers = [52=>1, 53=>1, 65=>7, 66=>7, 108=>40, 110=>40, 111=>40];
        foreach (range(0, 30) as $i) $numbers[200+2*$i] = $numbers[201+2*$i] = 41+$i;
        $scores = array_fill_keys(\App\Services\Ppb\Evaluation\LegacyScheduleCalculator::RATING_FIELDS, 10);
        $expected = [];
        foreach (range(1, 704) as $id) {
            $number = $numbers[$id] ?? 100+$id;
            $time = match ($id) {
                52 => '2026-05-01 11:00:00', 53 => '2026-05-01 16:00:00',
                108 => '2026-05-17 11:00:00', 110,111 => '2026-05-16 16:00:00',
                default => '2026-05-03 16:00:00',
            };
            $this->sourceInsert($pdo, 'pay_schedule', $this->sourceGame(['id'=>$id, 'game_type'=>1,
                'game_id'=>$number, 'recommended_time'=>$time, 'expert_id'=>20000+$id]));
            $this->sourceInsert($pdo, 'pay_analyst_pick', $this->sourcePick(['id'=>30000+$id, 'gid'=>$id,
                'game_id'=>$number, 'recommended_time'=>$time] + $scores));
            $this->sourceInsert($pdo, 'pay_attendance_record', ['id'=>40000+$id, 'gid'=>$id, 'uid'=>51, 'attendance_status'=>1]);
            $expected[$id] = [$number, 30000+$id, 30000+$id, 40000+$id, 20000+$id];
        }
        $dir = $this->fixtureDirectory.'/history';
        \CutoverSnapshotExport::export($pdo, $dir, full:true);
        $refresh = app(\App\Services\Ppb\LegacySnapshot\SnapshotRefresh::class);
        foreach ([false, true, false, true] as $step => $apply) {
            $report = $refresh->run($dir, $apply, $apply ? $this->backup() : null, $apply,
                importExpertIds:true, confirmExpertIds:$apply, importAttendance:true, confirmAttendance:$apply, full:true);
            self::assertSame([], $report['conflicts']);
            $games = $report['tables']['ppb_games'];
            self::assertSame(35, $games['duplicate_slot_games_without_active_number']);
            self::assertSame($step < 2 ? 704 : 0, $games['inserted']);
            self::assertSame(0, $games['updated']);
            $this->assertDatabaseCount('ppb_games', $step === 0 ? 0 : 704);
            if (!$apply) continue;

            $rows = DB::table('ppb_games as g')
                ->join('ppb_legacy_pick_contents as p', 'p.game_id', '=', 'g.id')
                ->join('ppb_submissions as s', 's.game_id', '=', 'g.id')
                ->join('ppb_evaluation_attendance as a', 'a.game_id', '=', 'g.id')
                ->join('ppb_game_expert_publications as e', 'e.game_id', '=', 'g.id')
                ->get(['g.notes','g.game_number','p.source_pick_id','s.legacy_source_pick_id','a.legacy_record_id','e.wp_expert_id']);
            self::assertCount(704, $rows);
            $actual = $rows->mapWithKeys(fn ($r) => [json_decode($r->notes, true)['legacy_source_schedule_id'] =>
                [$r->game_number, $r->source_pick_id, $r->legacy_source_pick_id, $r->legacy_record_id, $r->wp_expert_id]]);
            self::assertSame($expected, $actual->sortKeys()->all());
            self::assertSame(35, DB::table('ppb_games')->whereNull('active_number')->count());
        }
        $rotation = app(\App\Services\Ppb\PublicPages\AnalystRotation::class)->page(['match_no'=>'G40']);
        self::assertSame(['G40','G40','G40'], $rotation['cards']->pluck('game.display_code')->all());
        $records = app(\App\Services\Ppb\Evaluation\LocalEvaluationData::class)->records();
        self::assertCount(704, $records);
        self::assertCount(2, $records->where('_display_code', 'G7'));
        $subject = app(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->get('legacy', 51);
        $evaluation = app(\App\Services\Ppb\Evaluation\EvaluationService::class)->load($subject, '2026-05');
        self::assertSame(704, $evaluation['current']['performance']['month']['wins']);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-05-31', 'Asia/Taipei'), function () {
            $ranking = app(\App\Services\Ppb\PublicPages\AnalystResults::class)->page('2026-05');
            self::assertSame(704, $ranking['analysts'][0]['month']['wins']);
        });
    }

    public function test_incremental_refresh_adopts_only_unlinked_legacy_rows_and_still_rejects_occupied_slots(): void
    {
        $data = ['month_key'=>'2026-11','game_type'=>2,'game_number'=>17,'recommended_at'=>'2026-11-08 03:00:00',
            'sport'=>'other','league'=>'Synthetic','home_team'=>'Home','away_team'=>'Away'];
        DB::table('ppb_games')->insert($data + ['id'=>12, 'active_number'=>17,
            'notes'=>'{"_ppb_legacy_game_v1":true,"legacy_source_schedule_id":99}']);
        self::assertSame(1, $this->refresh(true)['conflicts']['games']);
        DB::table('ppb_games')->insert($data + ['id'=>13, 'active_number'=>null, 'notes'=>'{"_ppb_legacy_game_v1":true}']);
        self::assertSame([], $this->refresh(true)['conflicts']);
        self::assertSame([], $this->refresh(true)['conflicts']);
        $this->assertDatabaseHas('ppb_legacy_pick_contents', ['source_pick_id'=>11001,'game_id'=>13]);
        $this->assertDatabaseCount('ppb_games', 2);
    }

    public function test_schedule_append_and_insert_respect_history_without_an_active_number(): void
    {
        $data = ['month_key'=>'2026-05','game_type'=>1,'recommended_at'=>'2026-05-01 03:00:00',
            'sport'=>'other','league'=>'Synthetic','home_team'=>'Home','away_team'=>'Away'];
        DB::table('ppb_games')->insert($data + ['game_number'=>2,'active_number'=>null,'status'=>'completed']);
        $manager = app(\App\Services\Ppb\ScheduleManager::class);
        $appended = $manager->create($data, []);
        self::assertSame(3, $appended->game_number);
        $owner = \App\Models\PpbGame::create($data + ['game_number'=>2,'active_number'=>2,'status'=>'scheduled']);
        $manager->delete($owner->fresh());
        self::assertSame(3, $appended->fresh()->game_number);
        $anchor = DB::table('ppb_games')->insertGetId($data + ['game_number'=>1,'active_number'=>1,'status'=>'scheduled']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $manager->create($data, [], 'after', $anchor);
    }

    public function test_full_history_skips_only_the_line_id_owned_by_another_analyst(): void
    {
        $this->prepareFullHistorySchema();
        $shared = 'synthetic-shared-line-id';
        DB::table('ppb_analysts')->insert(['id' => 42, 'name' => 'Existing Owner', 'line_id' => $shared]);
        $fields = ['wp_photo' => 15950, 'author_id' => 73, 'rating_level' => 0, 'analyst_level' => 1,
            'background' => '#010203', 'color' => '#aabbcc', 'sort_id' => 0, 'line_name' => 'Sample LINE name'];
        $this->fixture = array_fill_keys(['games', 'picks', 'scores', 'videos', 'fixtures', 'attendance', 'evaluations', 'monthly'], []);
        $this->fixture['analysts'] = [['id' => 3, 'name' => 'Existing Owner'], ['id' => 18, 'name' => 'Sample Analyst']];
        $this->fixture['profiles'] = [
            ['id' => 3, 'user_type' => 0, 'line_id' => $shared] + array_fill_keys(array_keys($fields), null),
            ['id' => 18, 'user_type' => 0, 'line_id' => $shared] + $fields,
        ];
        $this->writeSnapshot();
        $options = ['dir' => $this->fixtureDirectory, '--full-history' => true, '--import-attendance' => true, '--import-expert-ids' => true];
        $apply = ['--apply' => true, '--backup-receipt' => $this->backup(), '--confirm-v2-backup' => true,
            '--confirm-attendance' => true, '--confirm-expert-ids' => true];

        foreach ([[], $apply, $apply] as $flags) {
            $exit = \Illuminate\Support\Facades\Artisan::call('ppb:import-legacy-snapshot', $options + $flags);
            $json = \Illuminate\Support\Facades\Artisan::output();
            self::assertSame(0, $exit, $json);
            self::assertStringNotContainsString($shared, $json);
            $counts = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['tables']['ppb_analysts'];
            self::assertSame(1, $counts['duplicate_line_ids_skipped']);
            self::assertSame([['legacy_analyst_id' => 18, 'analyst_id' => 7]], $counts['duplicate_line_id_analysts']);
            $this->assertDatabaseHas('ppb_analysts', ['id' => 42, 'line_id' => $shared]);
            $this->assertDatabaseHas('ppb_analysts', ['id' => 7, 'line_id' => null] + ($flags ? $fields : ['wp_photo' => null]));
        }
    }

    public function test_full_history_round_trip_and_offline_operations(): void
    {
        $this->app->bind(LegacyReader::class,fn()=>throw new RuntimeException('socket offline'));
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        config(['ppb_line.enabled'=>false,'ppb_line.gpt_api_key'=>null,'ppb_line.standalone_author_picker_analyst_ids'=>[18]]);
        $this->prepareFullHistorySchema();
        $pdo = $this->fullHistorySource();
        $manual = app(\App\Services\Ppb\Evaluation\EvaluationReport::class)->defaults('2026-05');
        $manual['score_extra_adjustment'] = -5;
        $scores = array_fill_keys(\App\Services\Ppb\Evaluation\LegacyScheduleCalculator::RATING_FIELDS, 10);
        $fields=['author_id'=>73,'wp_photo'=>15950,'rating_level'=>0,'analyst_level'=>1,'background'=>'#010203',
            'color'=>'#aabbcc','sort_id'=>0,'line_id'=>'synthetic-id','line_name'=>'synthetic-name'];
        $this->sourceInsert($pdo,'pay_analyst_profiles',$fields+['id'=>18,'analyst_name'=>'Sample Analyst','user_type'=>0]);
        $at='2026-05-01 00:05:00';
        $this->sourceInsert($pdo,'pay_schedule',$this->sourceGame(['recommended_time'=>'2026-04-30 23:55:00','expert_id'=>76543,'reviewer'=>18]));
        $this->sourceInsert($pdo,'pay_analyst_pick',$this->sourcePick(['analyst_name'=>18,'recommended_time'=>$at])+$scores);
        $this->sourceInsert($pdo,'pay_attendance_record',['id'=>17,'gid'=>8100,'uid'=>18,'attendance_status'=>1]);
        $this->sourceInsert($pdo,'pay_analyst_monthly_evaluation',['id'=>9,'analyst_id'=>18,'eval_month'=>'2026-05','updated_at'=>'2026-05-31 20:00:00']+$manual);
        $this->sourceInsert($pdo,'pay_analyst_monthly_rating',['analyst_id'=>18,'rating_month'=>'2026-05','rating_level'=>3]);
        $dir=$this->fixtureDirectory.'/full';
        \CutoverSnapshotExport::export($pdo,$dir,full:true);
        $refresh=app(\App\Services\Ppb\LegacySnapshot\SnapshotRefresh::class);
        $run=fn($apply)=>$refresh->run($dir,$apply,$apply?$this->backup():null,$apply,false,true,true,true,true,true);
        $flags=['dir'=>$dir,'--full-history'=>true,'--import-expert-ids'=>true,'--import-attendance'=>true];
        $this->artisan('ppb:import-legacy-snapshot',$flags)->assertSuccessful();
        $this->artisan('ppb:import-legacy-snapshot',$flags+['--apply'=>true])->assertFailed();
        $this->assertDatabaseCount('ppb_evaluations',0);
        $this->artisan('ppb:import-legacy-snapshot',$flags+['--apply'=>true,'--backup-receipt'=>$this->backup(),
            '--confirm-v2-backup'=>true,'--confirm-attendance'=>true,'--confirm-expert-ids'=>true])->assertSuccessful();
        $this->assertDatabaseHas('ppb_analysts',['id'=>7]+$fields);
        DB::table('ppb_analysts')->where('id',7)->update(['line_name'=>'V2']);
        $run(true);
        $this->assertDatabaseHas('ppb_analysts',['id'=>7,'line_name'=>'V2']);
        $this->assertDatabaseCount('ppb_evaluation_ratings',2);
        $this->assertDatabaseHas('ppb_evaluations',['subject_id'=>18,'month'=>'2026-05','score_extra_adjustment'=>-5,'legacy_updated_at'=>'2026-05-31 20:00:00']);
        $this->assertDatabaseHas('ppb_evaluation_attendance',['subject_id'=>18,'legacy_record_id'=>17]);
        $game=\App\Models\PpbGame::sole();
        $publisher=app(\App\Services\Ppb\Line\ExpertPublisher::class);
        self::assertNotNull($game->wp_locked_at);
        self::assertSame(76543,$publisher->existing($game));
        self::assertSame('15950',$publisher->payload($game)['fields']['分析師1照片']);
        $posts=app(\App\Services\Ppb\Line\StandalonePosts::class);
        self::assertTrue($posts->mayChooseAuthor(7));
        self::assertSame(73,$posts->authors()->sole()->author_id);
        $post=$posts->submit(7,['category'=>376,'author_analyst_id'=>7,'request_id'=>(string)Str::uuid()],"Title\nBody","Title\nBody");
        self::assertSame(73,\App\Models\PpbAnalyst::findOrFail($post->author_analyst_id)->author_id);
        $subject=app(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->get('legacy',18);
        $report=app(\App\Services\Ppb\Evaluation\EvaluationService::class)->load($subject,'2026-05');
        self::assertSame(3,$report['current']['level']);
        self::assertSame($at,$report['current']['selected']['records'][0]['recommended_time']);
        self::assertEmpty($report['history']['2026-04']['selected']['records']);
        self::assertSame(10,$report['current']['selected']['records'][0]['score_delivery_time']);
        $this->artisan('ppb:allocate-public-analyst-ids',['--confirm'=>true])->assertSuccessful();
        $this->artisan('ppb:rating-export',['--months'=>'2026-05'])->assertSuccessful();
        DB::table('ppb_evaluation_attendance')->delete();
        DB::table('ppb_schedule_events')->insert(['event'=>'attendance_deleted','game_id'=>$game->id,'detail_json'=>json_encode(['legacy_record_id'=>17]),'created_at'=>now()]);
        $run(true);
        $this->assertDatabaseCount('ppb_evaluation_attendance',0);
        DB::table('ppb_evaluations')->update(['score_extra_adjustment'=>7]);
        DB::table('ppb_analysts')->where('id',7)->update(['color'=>null]);
        try {
            $run(true);
            self::fail('Conflicting monthly history must roll back all changes');
        } catch (RuntimeException $e) {
            self::assertSame('V2_HISTORY_CONFLICT',$e->getMessage());
        }
        $this->assertDatabaseHas('ppb_analysts',['id'=>7,'color'=>null]);
    }
}
