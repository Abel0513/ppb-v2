<?php
namespace Tests\Feature;

use App\Models\PpbAnalyst;
use App\Services\Ppb\Line\{LineBindings, LinePolicy, LineTokens};
use Illuminate\Support\Facades\{Auth, Http};
use Mockery;
use Tests\TestCase;

class LineLoginTest extends TestCase
{
    private const HOST = 'https://v2.csdatw.xyz';
    private const SUBJECT = 'Uaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => self::HOST, 'app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'ppb_line' => ['enabled' => true, 'mode' => 'test', 'provider_id' => '100',
                'channel_id' => '101', 'channel_secret' => 'synthetic-secret', 'liff_id' => '101-fixture',
                'production_provider_id' => '200', 'production_channel_id' => '201', 'test_analyst_ids' => [7]]]);
        Http::preventStrayRequests();
    }

    private function claims(array $override = []): array
    {
        return array_replace(['iss' => 'https://access.line.me', 'aud' => '101',
            'exp' => time() + 300, 'iat' => time(), 'sub' => self::SUBJECT], $override);
    }

    private function fakeProfile(array $access = [], array $profile = []): void
    {
        Http::fake([
            'api.line.me/oauth2/v2.1/verify*' => Http::response(array_replace(['client_id' => '101', 'expires_in' => 300, 'scope' => 'profile'], $access)),
            'api.line.me/v2/profile' => Http::response(array_replace(['userId' => self::SUBJECT], $profile)),
        ]);
    }

    private function analyst(): PpbAnalyst
    {
        return (new PpbAnalyst)->forceFill(['id' => 7, 'name' => '<script>fixture</script>', 'status' => 'active']);
    }

    public function test_default_flag_and_invalid_config_do_not_call_line_or_database(): void
    {
        config(['ppb_line.enabled' => false]);
        foreach (['/auth/line', '/auth/line/callback', '/liff/analyst', '/analyst'] as $path)
            $this->get(self::HOST.$path)->assertNotFound();
        $this->post(self::HOST.'/auth/line/liff')->assertNotFound();
        config(['ppb_line.enabled' => true, 'ppb_line.provider_id' => '200']);
        $this->get(self::HOST.'/auth/line')->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_secure_host_and_closed_test_allowlist(): void
    {
        $this->get('http://v2.csdatw.xyz/auth/line')->assertForbidden();
        $this->get('https://other.example/auth/line')->assertForbidden();
        config(['ppb_line.test_analyst_ids' => []]);
        $this->get(self::HOST.'/auth/line')->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_oauth_has_pkce_nonce_fixed_redirect_and_single_use_state(): void
    {
        $result = $this->get(self::HOST.'/auth/line?analyst_id=999&redirect=https://other.example');
        $result->assertRedirect();
        parse_str(parse_url($result->headers->get('Location'), PHP_URL_QUERY), $query);
        self::assertSame(self::HOST.'/auth/line/callback', $query['redirect_uri']);
        self::assertSame('profile', $query['scope']);
        self::assertSame('S256', $query['code_challenge_method']);
        $flow = session('ppb_line_oauth');
        self::assertSame($flow['nonce'], $query['nonce']);
        self::assertSame(rtrim(strtr(base64_encode(hash('sha256', $flow['verifier'], true)), '+/', '-_'), '='), $query['code_challenge']);
        $this->get(self::HOST.'/auth/line/callback?state=wrong&code=synthetic')->assertForbidden();
        $this->get(self::HOST.'/auth/line/callback?'.http_build_query(['state' => $flow['state'], 'code' => 'synthetic']))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_successful_oauth_verifies_nonce_and_grants_no_admin_identity(): void
    {
        $this->get(self::HOST.'/auth/line');
        $flow = session('ppb_line_oauth');
        Http::fake([
            'api.line.me/oauth2/v2.1/token' => Http::response(['access_token' => 'synthetic-access', 'id_token' => 'synthetic-id-token']),
            'api.line.me/oauth2/v2.1/verify*' => fn ($r) => Http::response($r->method() === 'GET' ? ['client_id' => '101', 'expires_in' => 300, 'scope' => 'profile'] : $this->claims(['nonce' => $flow['nonce']])),
            'api.line.me/v2/profile' => Http::response(['userId' => self::SUBJECT]),
        ]);
        $bindings = Mockery::mock(LineBindings::class);
        $bindings->shouldReceive('resolve')->once()->with(self::SUBJECT)->andReturn($this->analyst());
        $bindings->shouldReceive('sessionAnalyst')->with(7, Mockery::type('string'))->andReturn($this->analyst());
        $this->app->instance(LineBindings::class, $bindings);
        $this->get(self::HOST.'/auth/line/callback?'.http_build_query(['state' => $flow['state'], 'code' => 'synthetic-code']))
            ->assertRedirect(self::HOST.'/analyst');
        Http::assertSent(fn ($r) => $r->url() === 'https://api.line.me/oauth2/v2.1/token'
            && $r['code_verifier'] === $flow['verifier'] && $r['client_id'] === '101');
        Http::assertSent(fn ($r) => $r->url() === 'https://api.line.me/oauth2/v2.1/verify' && $r['nonce'] === $flow['nonce']);
        self::assertFalse(Auth::guard('ppb')->check());
        self::assertFalse(Auth::guard('web')->check());
        self::assertStringNotContainsString(self::SUBJECT, json_encode(session('ppb_line_identity')));
        $this->get(self::HOST.'/analyst')->assertOk()->assertSee('&lt;script&gt;fixture&lt;/script&gt;', false);
        $this->get(self::HOST.'/admin')->assertRedirect();
        config(['ppb_line.channel_id' => '102']);
        $this->get(self::HOST.'/analyst')->assertForbidden();
    }

    public function test_oauth_error_expiry_and_channel_switch_fail_before_exchange(): void
    {
        $this->get(self::HOST.'/auth/line');
        $flow = session('ppb_line_oauth');
        $flow['issued'] = time() - 601;
        $this->withSession(['ppb_line_oauth' => $flow])->get(self::HOST.'/auth/line/callback?'.http_build_query(['state' => $flow['state'], 'code' => 'synthetic']))->assertForbidden();
        $this->get(self::HOST.'/auth/line');
        $flow = session('ppb_line_oauth');
        config(['ppb_line.channel_id' => '102']);
        $this->get(self::HOST.'/auth/line/callback?'.http_build_query(['state' => $flow['state'], 'code' => 'synthetic']))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_liff_has_session_challenge_no_token_query_or_auto_binding(): void
    {
        $this->get(self::HOST.'/liff/analyst')->assertOk()->assertSee('liff.getIDToken()', false);
        $challenge = session('ppb_line_liff.state');
        $this->fakeProfile();
        $bindings = Mockery::mock(LineBindings::class);
        $bindings->shouldReceive('resolve')->once()->with(self::SUBJECT)->andReturn($this->analyst());
        $bindings->shouldNotReceive('bindTest');
        $this->app->instance(LineBindings::class, $bindings);
        $payload = ['challenge' => $challenge, 'access_token' => 'synthetic-token', 'analyst_id' => 999];
        $this->postJson(self::HOST.'/auth/line/liff', $payload)->assertRedirect(self::HOST.'/analyst');
        self::assertSame(7, session('ppb_line_identity.analyst_id'));
        $this->postJson(self::HOST.'/auth/line/liff', $payload)->assertForbidden();
        Http::assertSentCount(2);
        $this->post(self::HOST.'/auth/line/logout')->assertOk();
        $this->get(self::HOST.'/analyst')->assertForbidden();
    }

    public function test_liff_missing_or_wrong_challenge_cannot_verify_any_token(): void
    {
        $this->get(self::HOST.'/liff/analyst');
        $this->postJson(self::HOST.'/auth/line/liff', ['access_token' => 'synthetic-token', 'challenge' => 'wrong'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_liff_post_requires_framework_csrf_outside_unit_test_bypass(): void
    {
        $this->get(self::HOST.'/liff/analyst');
        $challenge = session('ppb_line_liff.state');
        $this->app->instance('env', 'local');
        $this->postJson(self::HOST.'/auth/line/liff', ['challenge' => $challenge, 'access_token' => 'synthetic-token'])->assertStatus(419);
        Http::assertNothingSent();
    }

    public function test_verify_rejects_signature_failure_expiry_audience_issuer_nonce_and_subject(): void
    {
        $bad = [
            [[], 400], [['aud' => '201'], 200], [['iss' => 'https://other.example'], 200],
            [['exp' => time() - 1], 200], [['iat' => time() + 600], 200],
            [['nonce' => 'wrong'], 200], [['sub' => '7'], 200],
        ];
        foreach ($bad as [$override, $status]) {
            Http::fake(['api.line.me/oauth2/v2.1/verify' => Http::response($this->claims($override), $status)]);
            try { app(LineTokens::class)->verify('synthetic-token', 'expected-nonce'); self::fail('Untrusted token accepted'); }
            catch (\RuntimeException $e) { self::assertSame('LINE_IDENTITY_REJECTED', $e->getMessage()); }
        }
    }

    public function test_unbound_identity_and_private_http_errors_are_never_exposed(): void
    {
        $this->get(self::HOST.'/liff/analyst');
        $this->fakeProfile();
        $bindings = Mockery::mock(LineBindings::class);
        $bindings->shouldReceive('resolve')->once()->andThrow(new \RuntimeException('synthetic-private-token-and-query'));
        $this->app->instance(LineBindings::class, $bindings);
        $this->postJson(self::HOST.'/auth/line/liff', ['challenge' => session('ppb_line_liff.state'), 'access_token' => 'synthetic-token'])
            ->assertForbidden()->assertDontSee('synthetic-private-token-and-query');
        self::assertNull(session('ppb_line_identity'));
    }

    public function test_production_pins_and_test_hashes_are_realm_specific(): void
    {
        $policy = app(LinePolicy::class);
        self::assertTrue($policy->ready());
        self::assertFalse($policy->allowed(8));
        $hash = $policy->userHash(self::SUBJECT);
        config(['ppb_line.channel_id' => '102']);
        self::assertNotSame($hash, $policy->userHash(self::SUBJECT));
        config(['ppb_line.mode' => 'production']);
        self::assertFalse($policy->ready());
        config(['ppb_line.provider_id' => '200', 'ppb_line.channel_id' => '201']);
        self::assertTrue($policy->ready());
    }

    public function test_profile_only_oauth_needs_no_openid_or_id_token(): void
    {
        $this->get(self::HOST.'/auth/line');
        $flow = session('ppb_line_oauth');
        Http::fake([
            'api.line.me/oauth2/v2.1/token' => Http::response(['access_token' => 'synthetic-access']),
            'api.line.me/oauth2/v2.1/verify*' => Http::response(['client_id' => '101', 'expires_in' => 300, 'scope' => 'profile']),
            'api.line.me/v2/profile' => Http::response(['userId' => self::SUBJECT]),
        ]);
        $bindings = Mockery::mock(LineBindings::class);
        $bindings->shouldReceive('resolve')->once()->with(self::SUBJECT)->andReturn($this->analyst());
        $this->app->instance(LineBindings::class, $bindings);
        $this->get(self::HOST.'/auth/line/callback?'.http_build_query(['state' => $flow['state'], 'code' => 'synthetic']))
            ->assertRedirect(self::HOST.'/analyst');
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://api.line.me/oauth2/v2.1/verify?') && $r->method() === 'GET');
        Http::assertSent(fn ($r) => $r->url() === 'https://api.line.me/v2/profile'
            && $r->hasHeader('Authorization', 'Bearer synthetic-access'));
        Http::assertNotSent(fn ($r) => $r->url() === 'https://api.line.me/oauth2/v2.1/verify' && $r->method() === 'POST');
        Http::assertSentCount(3);
    }

    public function test_invalid_access_tokens_never_reach_profile_or_bindings(): void
    {
        foreach ([['client_id' => '201'], ['expires_in' => 0], ['expires_in' => -1], ['expires_in' => '300'], ['scope' => 'openid']] as $bad) {
            $this->fakeProfile($bad);
            try { app(LineTokens::class)->identity('synthetic-access'); self::fail('Access token accepted'); }
            catch (\RuntimeException $e) { self::assertSame('LINE_ACCESS_TOKEN_REJECTED', $e->getMessage()); }
            Http::assertNotSent(fn ($r) => $r->url() === 'https://api.line.me/v2/profile');
        }
        Http::fake(['api.line.me/oauth2/v2.1/verify*' => Http::response(['private' => 'synthetic'], 401)]);
        try { app(LineTokens::class)->identity('synthetic-access'); self::fail('Revoked token accepted'); }
        catch (\RuntimeException $e) { self::assertSame('LINE_ACCESS_TOKEN_REJECTED', $e->getMessage()); }
    }

    public function test_optional_id_token_must_match_verified_profile(): void
    {
        Http::fake([
            'api.line.me/oauth2/v2.1/verify*' => fn ($r) => Http::response($r->method() === 'GET'
                ? ['client_id' => '101', 'expires_in' => 300, 'scope' => 'profile openid']
                : $this->claims(['sub' => 'U'.str_repeat('b', 32)])),
            'api.line.me/v2/profile' => Http::response(['userId' => self::SUBJECT]),
        ]);
        try { app(LineTokens::class)->identity('synthetic-access', 'synthetic-id-token'); self::fail('Mismatched identities accepted'); }
        catch (\RuntimeException $e) { self::assertSame('LINE_IDENTITY_REJECTED', $e->getMessage()); }
    }

    public function test_profile_identity_and_http_failure_are_rejected(): void
    {
        foreach ([null, '7', ''] as $subject) {
            $this->fakeProfile([], ['userId' => $subject]);
            try { app(LineTokens::class)->identity('synthetic-access'); self::fail('Invalid profile accepted'); }
            catch (\RuntimeException $e) { self::assertSame('LINE_PROFILE_REJECTED', $e->getMessage()); }
        }
        Http::fake([
            'api.line.me/oauth2/v2.1/verify*' => Http::response(['client_id' => '101', 'expires_in' => 300, 'scope' => 'profile']),
            'api.line.me/v2/profile' => Http::response(['private' => 'synthetic'], 401),
        ]);
        try { app(LineTokens::class)->identity('synthetic-access'); self::fail('Failed profile accepted'); }
        catch (\RuntimeException $e) { self::assertSame('LINE_PROFILE_REJECTED', $e->getMessage()); }
    }

    public function test_each_liff_entry_uses_its_own_configured_id_and_return_path(): void
    {
        foreach (['analyst', 'schedule', 'upload', 'longtext', 'stats'] as $page) {
            config(['ppb_line.liff_ids.'.$page => 'synthetic-'.$page]);
        }
        foreach (['analyst', 'schedule', 'upload', 'longtext', 'stats'] as $page) {
            $response = $this->get(self::HOST.'/liff/'.$page)->assertOk()->assertSee('synthetic-'.$page);
            $response->assertSee(str_replace('/', '\\/', self::HOST.'/liff/'.$page), false);
            self::assertSame($page, session('ppb_line_liff.page'));
        }
        config(['ppb_line.liff_ids.schedule' => '']);
        $this->get(self::HOST.'/liff/schedule')->assertStatus(503);
        Http::assertNothingSent();
    }
}
