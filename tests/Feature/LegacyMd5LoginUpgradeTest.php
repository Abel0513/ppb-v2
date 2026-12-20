<?php

namespace Tests\Feature;

use App\Models\PpbAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class LegacyMd5LoginUpgradeTest extends TestCase
{
    private const HOST = 'https://admin.example.test';
    private const LOGIN = self::HOST.'/admin/login';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => self::HOST,
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'hashing.bcrypt.verify' => true,
        ]);
        DB::purge('sqlite');
        (require database_path('migrations/2026_11_03_000001_create_ppb_security_tables.php'))->up();
        Schema::table('ppb_accounts', fn ($table) => $table->string('username', 64)->unique());
    }

    private function account(string $stored, bool $active = true): PpbAccount
    {
        // The prefixed value is already wrapped. A model assignment would hash the entire marker.
        DB::table('ppb_accounts')->insert([
            'name' => 'Fixture', 'username' => 'fixture', 'email' => 'fixture@example.test',
            'password' => $stored, 'is_active' => $active,
        ]);

        return PpbAccount::sole();
    }

    public function test_first_login_upgrades_once_and_preserves_the_normal_session_and_audit_flow(): void
    {
        $plain = bin2hex(random_bytes(12));
        $account = $this->account('legacy_md5:'.Hash::make(md5($plain)));
        (new \Database\Seeders\PpbSecuritySeeder)->run();
        $account->roles()->attach(\App\Models\PpbRole::where('code', 'owner')->value('id'));
        $credentials = ['username' => 'Fixture', 'password' => $plain];
        $this->withSession(['url.intended' => self::HOST.'/admin/accounts']);
        $sessionId = session()->getId();
        $this->post(self::LOGIN, $credentials + ['remember' => 1])
            ->assertRedirect(self::HOST.'/admin/accounts')
            ->assertCookie(auth('ppb')->getRecallerName());
        $this->assertAuthenticatedAs($account, 'ppb');
        self::assertNotSame($sessionId, session()->getId());
        $account->refresh();
        self::assertNotNull($account->last_login_at);
        $upgraded = $account->password;
        self::assertSame('bcrypt', Hash::info($upgraded)['algoName']);
        self::assertTrue(Hash::check($plain, $upgraded));
        self::assertFalse(Hash::check(md5($plain), $upgraded));

        $this->post(self::HOST.'/admin/logout')->assertRedirect(self::LOGIN);
        $this->assertGuest('ppb');
        $this->post(self::LOGIN, $credentials)->assertRedirect(self::HOST.'/admin/games');
        $this->assertAuthenticatedAs($account, 'ppb');
        self::assertSame($upgraded, $account->refresh()->password);
        self::assertSame(['login', 'logout', 'login'], DB::table('ppb_auth_audits')
            ->where('account_id', $account->id)->orderBy('id')->pluck('event')->all());
    }

    public static function failures(): array
    {
        return [['wrong'], ['digest'], ['disabled'], ['malformed'], ['ordinary']];
    }

    #[DataProvider('failures')]
    public function test_failed_login_keeps_the_password_and_returns_the_standard_error(string $case): void
    {
        $plain = bin2hex(random_bytes(12));
        $stored = match ($case) {
            'malformed' => 'legacy_md5:invalid',
            'ordinary' => Hash::make($plain),
            default => 'legacy_md5:'.Hash::make(md5($plain)),
        };
        $account = $this->account($stored, $case !== 'disabled');
        $input = match ($case) {
            'digest' => md5($plain),
            'disabled', 'malformed' => $plain,
            default => $plain.'-incorrect',
        };
        $this->from(self::LOGIN)->post(self::LOGIN, ['username' => 'fixture', 'password' => $input])
            ->assertRedirect(self::LOGIN)
            ->assertSessionHasErrors(['username' => '帳號或密碼不正確，或帳號尚未啟用。'])
            ->assertSessionMissing('_old_input.password');
        $this->assertGuest('ppb');
        self::assertSame($stored, $account->refresh()->password);
        self::assertNull($account->last_login_at);
        $this->assertDatabaseCount('ppb_auth_audits', 0);
    }

    public function test_a_password_reset_during_verification_wins_over_the_upgrade(): void
    {
        $plain = bin2hex(random_bytes(12));
        $account = $this->account('legacy_md5:'.Hash::make(md5($plain)));
        $reset = Hash::make(bin2hex(random_bytes(12)));
        // Change the database after the initial read, leaving the in-memory credential stale.
        PpbAccount::retrieved(function (PpbAccount $loaded) use ($reset) {
            if (str_starts_with($loaded->password, 'legacy_md5:')) {
                DB::table('ppb_accounts')->where('id', $loaded->id)->update(['password' => $reset]);
            }
        });

        $this->post(self::LOGIN, ['username' => 'fixture', 'password' => $plain])
            ->assertSessionHasErrors('username');
        $this->assertGuest('ppb');
        self::assertSame($reset, $account->refresh()->password);
        self::assertNull($account->last_login_at);
        $this->assertDatabaseCount('ppb_auth_audits', 0);
    }

    public function test_wrapped_logins_use_the_existing_six_attempt_limit(): void
    {
        $plain = bin2hex(random_bytes(12));
        $stored = 'legacy_md5:'.Hash::make(md5($plain));
        $account = $this->account($stored);
        for ($i = 0; $i < 6; $i++) {
            $this->post(self::LOGIN, ['username' => 'fixture', 'password' => $plain.'-incorrect'])
                ->assertSessionHasErrors('username');
        }
        $this->post(self::LOGIN, ['username' => 'fixture', 'password' => $plain])->assertTooManyRequests();
        $this->assertGuest('ppb');
        self::assertSame($stored, $account->refresh()->password);
    }
}
