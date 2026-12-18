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

    public function test_list_and_detail_use_only_local_profiles(): void
    {
        $this->actor();
        $this->app->bind(LegacyReader::class,fn()=>throw new \RuntimeException('offline'));
        DB::table('ppb_analysts')->insert(['id'=>904,'name'=>'Local author','user_type'=>0]);
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>904,'analyst_id'=>904,'source'=>'fixture']);
        $this->get(self::HOST.'/admin/analyst-list/page?month=2026-11')->assertOk()->assertSee('Local author');
        $this->get(self::HOST.'/admin/evaluations/legacy/904?month=2026-11')->assertOk()->assertSee('Local author');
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
