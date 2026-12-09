<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\{LineBindings, LinePolicy};
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\DisposableMysql57;
use Tests\TestCase;

class LineBindingsMysql57Test extends TestCase
{
    public function test_real_mysql_test_realms_unique_bindings_and_unchanged_production_fields(): void
    {
        $container = new DisposableMysql57;
        try {
            $pdo = $container->pdo();
            config(['app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                'ppb_line' => ['enabled' => true, 'mode' => 'test', 'provider_id' => '100', 'channel_id' => '101',
                    'channel_secret' => 'synthetic-secret', 'liff_id' => '101-fixture',
                    'production_provider_id' => '200', 'production_channel_id' => '201', 'test_analyst_ids' => [7, 8, 9]],
                'database.connections.mysql' => ['driver' => 'mysql', 'database' => 'mysql', 'username' => 'root',
                    'password' => '', 'unix_socket' => $container->socket(), 'charset' => 'utf8mb4',
                    'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true]]);
            DB::purge('mysql'); DB::setDefaultConnection('mysql'); DB::connection()->setPdo($pdo);
            $migration = require base_path('database/migrations/2026_12_05_000020_create_ppb_line_bindings.php');
            $plan = DB::connection()->pretend(fn () => $migration->up());
            $sqlPlan = implode("\n", array_column($plan, 'query'));
            self::assertStringContainsString('create table `ppb_line_bindings`', $sqlPlan);
            self::assertStringContainsString('references `ppb_analysts`', $sqlPlan);
            self::assertStringContainsString('ppb_line_realm_user_uq', $sqlPlan);
            self::assertStringContainsString('ppb_line_realm_analyst_uq', $sqlPlan);
            self::assertStringNotContainsString('alter table `ppb_analysts`', $sqlPlan);
            try { $migration->down(); self::fail('Bindings must not be automatically dropped'); }
            catch (\RuntimeException $e) { self::assertSame('PPB_LINE_BINDINGS_REQUIRE_REVIEWED_RECOVERY', $e->getMessage()); }
            // Session TEMPORARY tables only, no CREATE DATABASE or persistent fixture table.
            DB::statement('CREATE TEMPORARY TABLE ppb_analysts (id BIGINT UNSIGNED PRIMARY KEY, name VARCHAR(100), status VARCHAR(16), line_id VARCHAR(255) NULL, line_name VARCHAR(255) NULL, account_id BIGINT NULL) ENGINE=InnoDB');
            DB::statement('CREATE TEMPORARY TABLE ppb_line_bindings (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, provider_id VARCHAR(32) COLLATE utf8mb4_bin, channel_id VARCHAR(32) COLLATE utf8mb4_bin, user_hash CHAR(64) COLLATE utf8mb4_bin, analyst_id BIGINT UNSIGNED, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL, UNIQUE KEY ppb_line_realm_user_uq(provider_id,channel_id,user_hash), UNIQUE KEY ppb_line_realm_analyst_uq(provider_id,channel_id,analyst_id)) ENGINE=InnoDB');
            $production = 'U'.str_repeat('a', 32); $test = 'U'.str_repeat('b', 32); $other = 'U'.str_repeat('c', 32);
            foreach ([7, 8, 9, 10] as $id) DB::table('ppb_analysts')->insert([
                'id' => $id, 'name' => 'Synthetic analyst', 'status' => $id === 9 ? 'inactive' : 'active',
                'line_id' => $id === 7 ? $production : null, 'line_name' => 'Synthetic formal label', 'account_id' => null,
            ]);
            $before = DB::table('ppb_analysts')->orderBy('id')->get()->toJson();
            $writes = [];
            DB::listen(function ($query) use (&$writes) { if (preg_match('/^\s*(insert|update|delete)/i', $query->sql)) $writes[] = $query->sql; });
            $bindings = app(LineBindings::class); $policy = app(LinePolicy::class);
            $bindings->bindTest(7, $test);
            self::assertNull($bindings->resolve($production), 'Test login must not consult production line_id.');
            self::assertSame(7, (int) $bindings->resolve($test)?->id);
            self::assertSame(7, (int) $bindings->sessionAnalyst(7, $policy->userHash($test))?->id);
            foreach ([[8, $test], [7, $other]] as [$id, $subject]) {
                try { $bindings->bindTest($id, $subject); self::fail('Reassignment must be rejected'); }
                catch (QueryException $e) { self::assertSame('23000', $e->getCode()); }
            }
            foreach ([9, 10] as $id) {
                try { $bindings->bindTest($id, $other); self::fail('Inactive or unallowlisted analyst accepted'); }
                catch (\RuntimeException $e) { self::assertSame('LINE_TEST_BINDING_DENIED', $e->getMessage()); }
            }
            config(['ppb_line.channel_id' => '102']);
            self::assertNull($bindings->resolve($test));
            $bindings->bindTest(8, $test);
            self::assertSame(8, (int) $bindings->resolve($test)?->id);
            config(['ppb_line.provider_id' => '300']);
            self::assertNull($bindings->resolve($test), 'Same user text in another Provider cannot alias.');
            config(['ppb_line.provider_id' => '100', 'ppb_line.channel_id' => '101', 'ppb_line.test_analyst_ids' => [8]]);
            self::assertNull($bindings->resolve($test), 'Revoking allowlist revokes an existing binding.');
            self::assertNull($bindings->sessionAnalyst(7, $policy->userHash($test)));
            config(['ppb_line.mode' => 'production', 'ppb_line.provider_id' => '200', 'ppb_line.channel_id' => '201']);
            self::assertSame(7, (int) $bindings->resolve($production)?->id, 'Production reuses original binding, no rebinding.');
            self::assertNull($bindings->resolve($test));
            self::assertSame($before, DB::table('ppb_analysts')->orderBy('id')->get()->toJson());
            foreach ($writes as $sql) self::assertStringContainsString('insert into `ppb_line_bindings`', $sql);
            // Duplicate production identities are not arbitrarily assigned to the first analyst.
            DB::table('ppb_analysts')->where('id', 8)->update(['line_id' => $production]);
            self::assertNull($bindings->resolve($production));
            self::assertSame(0, (int) DB::selectOne("SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA='mysql' AND TABLE_NAME='ppb_line_bindings'")->n);
        } finally {
            DB::disconnect('mysql'); DB::purge('mysql'); $container->destroy();
            self::assertFalse(is_dir($container->directory));
        }
    }
}
