<?php
namespace Tests\Feature;

use App\Models\PpbAccount;
use App\Services\Ppb\Evaluation\LegacyReader;
use App\Support\Ppb\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** Round 2: analyst list reads one snapshot per legacy analyst; repeated schema/mapping reads are memoized per request. */
class AnalystListRound2Test extends TestCase
{
    private const HOST = 'https://v2.csdatw.xyz';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => self::HOST, 'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array']);
        DB::purge();
        DB::setDefaultConnection('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction('SHA2', static fn ($text, $bits) => hash('sha256', $text), 2);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'Asia/Taipei'));
        foreach (glob(database_path('migrations/*.php')) as $file) {
            try { (require $file)->up(); } catch (\Throwable $e) { /* migrations for other drivers or already present */ }
        }
        if (!Schema::hasTable('ppb_accounts')) Schema::create('ppb_accounts', fn ($t) => $t->id());
        DB::table('ppb_accounts')->insertOrIgnore(['id' => 71]);
    }

    private function actor(): void
    {
        $actor = Mockery::mock(PpbAccount::class)->makePartial();
        $actor->forceFill(['id' => 71, 'name' => 'UI fixture', 'username' => 'fixture', 'is_active' => true]);
        $actor->shouldReceive('hasPpbPermission')->andReturn(true);
        $roles = Mockery::mock(BelongsToMany::class);
        $roles->shouldReceive('where')->andReturnSelf();
        $roles->shouldReceive('exists')->andReturn(false);
        $actor->shouldReceive('roles')->andReturn($roles);
        $this->actingAs($actor, 'ppb');
    }

    private function snapshot(int $id, string $month): array
    {
        $prior = CarbonImmutable::createFromFormat('!Y-m', $month)->subMonth()->format('Y-m');
        $cols = ['id', 'gid', 'analyst_name', 'recommended_time', 'is_win', 'is_bonus', 'is_long', 'is_substitute'];
        $p = ['format' => 'ppb-evaluation-source-v1', 'analyst_id' => $id, 'month' => $month, 'previous_month' => $prior,
            'transactional_tables_verified' => 7, 'profile' => ['id' => $id, 'sort_id' => 0, 'user_type' => 0, 'rating_level' => 2, 'analyst_level' => null],
            'pick_columns' => $cols, 'picks' => [], 'schedules' => [], 'attendance' => [], 'evaluations' => [], 'ratings' => [],
            'recent' => [], 'video_counts' => [$prior => 0, $month => 0]];
        $p['source_sha256'] = hash('sha256', json_encode($p));
        return $p;
    }

    public function test_analyst_list_reads_one_snapshot_per_legacy_analyst_and_evaluation_page_still_reads_two(): void
    {
        $this->actor();
        $months = [];
        $reader = Mockery::mock(LegacyReader::class);
        $reader->shouldReceive('availableMonths')->andReturn([])->byDefault();
        $reader->shouldReceive('ratingHistory')->andReturn([])->byDefault();
        $reader->shouldReceive('profiles')->andReturn([
            ['id' => 4, 'sort_id' => 4, 'user_type' => 0, 'rating_level' => 1, 'analyst_level' => 1],
            ['id' => 6, 'sort_id' => 6, 'user_type' => 0, 'rating_level' => 2, 'analyst_level' => 0],
        ]);
        $reader->shouldReceive('snapshot')->andReturnUsing(function ($id, $month) use (&$months) { $months[] = $month; return $this->snapshot((int) $id, $month); });
        $this->app->instance(LegacyReader::class, $reader);

        $this->get(self::HOST.'/admin/analyst-list/page?month=2026-11')->assertOk();
        self::assertSame(['2026-11', '2026-11'], $months, 'analyst list: one snapshot (the selected month) per legacy analyst');

        $months = [];
        $this->get(self::HOST.'/admin/analyst-list/page?month=2026-11')->assertOk();
        self::assertSame([], $months, 'Repeated list reuses only legacy inputs');
        $this->get(self::HOST.'/admin/evaluations/legacy/4?month=2026-11')->assertOk();
        self::assertSame(['2026-11', '2026-10'], $months, 'Evaluation verifies both months together');
        $months = [];
        $this->get(self::HOST.'/admin/evaluations/legacy/4?month=2026-11')->assertOk();
        self::assertSame([], $months, 'Repeated evaluation reuses the verified pair');
    }

    public function test_request_memo_remembers_schema_checks_within_one_request_only(): void
    {
        RequestMemo::begin(); // as RequestMemoMiddleware does at the start of an HTTP request
        $calls = 0;
        $compute = function () use (&$calls) { $calls++; return 42; };
        self::assertSame(42, RequestMemo::remember('t', $compute));
        self::assertSame(42, RequestMemo::remember('t', $compute));
        self::assertSame(1, $calls);
        self::assertTrue(RequestMemo::hasTable('ppb_accounts'));
        Schema::drop('ppb_accounts');
        // Same request: remembered answer (schema does not change mid-request in normal use).
        self::assertTrue(RequestMemo::hasTable('ppb_accounts'));
        // After the HTTP request ends, and outside HTTP requests (console, migrations,
        // test setup), nothing is remembered.
        RequestMemo::end();
        self::assertFalse(RequestMemo::hasTable('ppb_accounts'));
    }
}
