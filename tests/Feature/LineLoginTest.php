<?php
namespace Tests\Feature;

use App\Models\PpbAnalyst;
use App\Services\Ppb\Line\{LineBindings, LinePolicy, LineTokens, LineAuthException};
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\{Auth, Http};
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LineLoginTest extends TestCase
{
    private const HOST='https://v2.csdatw.xyz';
    private const SUBJECT='Uaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url'=>self::HOST,'app.key'=>'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'ppb_line'=>['enabled'=>true,'mode'=>'test','provider_id'=>'100','channel_id'=>'101','channel_secret'=>'synthetic-secret',
                'liff_id'=>'101-fixture','production_provider_id'=>'200','production_channel_id'=>'201','test_analyst_ids'=>[7]]]);
        Http::swap((new Factory)->preventStrayRequests());
        // These are authentication-only fixtures; real workbench queries have separate feature tests.
        $this->mock(\App\Services\Ppb\Line\AnalystWorkbench::class)->shouldReceive('page')->andReturnUsing(fn($id,$page)=>[
            'cards'=>collect(),'page'=>$page,'pages'=>1,'analyst'=>$id,'total'=>0,'virtualTotal'=>0,'pagination'=>app(\App\Services\Ppb\PublicPages\ThinkPageWindow::class)->build(1,$page,false)]);
    }
    private function analyst(): PpbAnalyst
    {
        return (new PpbAnalyst)->forceFill(['id'=>7,'name'=>'<script>fixture</script>','status'=>'active']);
    }
    private function bindings(): void
    {
        $b=Mockery::mock(LineBindings::class);
        $b->shouldReceive('resolve')->with(self::SUBJECT)->andReturn($this->analyst());
        $b->shouldReceive('sessionAnalyst')->with(7,Mockery::type('string'))->andReturn($this->analyst());
        $b->shouldNotReceive('bindTest');$this->app->instance(LineBindings::class,$b);
    }
    private function claims(array $patch=[]): array
    {
        return array_replace(['iss'=>'https://access.line.me','aud'=>'101','iat'=>time(),'exp'=>time()+300,'nonce'=>'expected','sub'=>self::SUBJECT],$patch);
    }
    private function fake(array $access=[],array $claims=[],int $accessStatus=200,int $idStatus=200,array $profile=[],int $profileStatus=200): void
    {
        // Fresh factory for EVERY fixture. No merged/reused fake callbacks, no real HTTP.
        Http::swap((new Factory)->preventStrayRequests());
        Http::fake(function($request)use($access,$claims,$accessStatus,$idStatus,$profile,$profileStatus){
            if($request->url()==='https://api.line.me/oauth2/v2.1/token')return Http::response(['access_token'=>'synthetic-access']);
            if(str_starts_with($request->url(),'https://api.line.me/oauth2/v2.1/verify')){
                return $request->method()==='GET'
                    ?Http::response(array_replace(['client_id'=>'101','expires_in'=>300,'scope'=>'profile'],$access),$accessStatus)
                    :Http::response($this->claims($claims),$idStatus);
            }
            if($request->url()==='https://api.line.me/v2/profile')return Http::response(array_replace(['userId'=>self::SUBJECT],$profile),$profileStatus);
            throw new \LogicException('UNEXPECTED_LINE_HTTP_REQUEST');
        });
    }
    public static function accessCases(): array
    {
        return [
            'revoked'=>[[],401,'LINE_ACCESS_REJECTED'], 'channel'=>[['client_id'=>'201'],200,'LINE_ACCESS_CHANNEL'],
            'expired'=>[['expires_in'=>0],200,'LINE_ACCESS_EXPIRED'], 'negative'=>[['expires_in'=>-1],200,'LINE_ACCESS_EXPIRED'],
            'type'=>[['expires_in'=>'300'],200,'LINE_ACCESS_EXPIRED'], 'scope'=>[['scope'=>'openid'],200,'LINE_ACCESS_SCOPE'],
        ];
    }
    #[DataProvider('accessCases')]
    public function test_access_token_rejection_has_exact_reason(array $patch,int $status,string $reason): void
    {
        $this->fake($patch,accessStatus:$status);
        try {app(LineTokens::class)->identity('synthetic-access');self::fail('Invalid access token accepted');}
        catch(LineAuthException $e){self::assertSame($reason,$e->getMessage());}
        Http::assertSentCount(1);
        Http::assertNotSent(fn($r)=>$r->url()==='https://api.line.me/v2/profile');
    }
    public static function idCases(): array
    {
        return [
            'signature'=>[[],400,'LINE_ID_REJECTED'], 'issuer'=>[['iss'=>'https://other.example'],200,'LINE_ID_ISSUER'],
            'audience'=>[['aud'=>'201'],200,'LINE_ID_AUDIENCE'], 'expiry'=>[['exp'=>0],200,'LINE_ID_EXPIRED'],
            'issued'=>[['iat'=>PHP_INT_MAX],200,'LINE_ID_ISSUED'], 'nonce'=>[['nonce'=>'wrong'],200,'LINE_ID_NONCE'],
            'subject'=>[['sub'=>'7'],200,'LINE_ID_SUBJECT'],
        ];
    }
    #[DataProvider('idCases')]
    public function test_id_token_rejection_has_exact_reason(array $patch,int $status,string $reason): void
    {
        $this->fake(claims:$patch,idStatus:$status);
        try {app(LineTokens::class)->verify('synthetic-id','expected');self::fail('Invalid ID token accepted');}
        catch(LineAuthException $e){self::assertSame($reason,$e->getMessage());}
        Http::assertSentCount(1);
        Http::assertSent(fn($r)=>$r->method()==='POST'&&$r['nonce']==='expected');
    }
    public static function profileCases(): array {return [['7',200],[null,200],['',200],[self::SUBJECT,401]];}
    #[DataProvider('profileCases')]
    public function test_profile_rejection_is_not_a_stray_request(array|string|null $subject,int $status): void
    {
        $this->fake(profile:['userId'=>$subject],profileStatus:$status);
        try {app(LineTokens::class)->identity('synthetic-access');self::fail('Invalid profile accepted');}
        catch(LineAuthException $e){self::assertSame('LINE_PROFILE_REJECTED',$e->getMessage());}
        Http::assertSentCount(2);
    }
    public function test_optional_id_token_must_match_profile(): void
    {
        $this->fake(claims:['sub'=>'U'.str_repeat('b',32)]);
        $this->expectException(LineAuthException::class);$this->expectExceptionMessage('LINE_IDENTITY_REJECTED');
        app(LineTokens::class)->identity('synthetic-access','synthetic-id','expected');
    }
    public function test_profile_only_oauth_and_liff_success_have_no_admin_authority(): void
    {
        $this->bindings();$this->fake();
        $r=$this->get(self::HOST.'/auth/line?redirect=https://other.example');$r->assertRedirect();
        parse_str(parse_url($r->headers->get('Location'),PHP_URL_QUERY),$query);$flow=session('ppb_line_oauth');
        self::assertSame('profile',$query['scope']);self::assertSame(self::HOST.'/auth/line/callback',$query['redirect_uri']);
        self::assertSame('S256',$query['code_challenge_method']);
        self::assertSame(rtrim(strtr(base64_encode(hash('sha256',$flow['verifier'],true)),'+/','-_'),'='),$query['code_challenge']);
        $this->get(self::HOST.'/auth/line/callback?'.http_build_query(['state'=>$flow['state'],'code'=>'synthetic']))->assertRedirect(self::HOST.'/analyst');
        Http::assertSentCount(3);
        Http::assertSent(fn($r)=>$r->url()==='https://api.line.me/v2/profile'&&$r->hasHeader('Authorization','Bearer synthetic-access'));
        self::assertFalse(Auth::guard('ppb')->check());self::assertFalse(Auth::guard('web')->check());
        self::assertStringNotContainsString(self::SUBJECT,json_encode(session('ppb_line_identity')));
        $this->get(self::HOST.'/analyst')->assertOk()->assertSee('&lt;script&gt;fixture&lt;/script&gt;',false);
        $this->get(self::HOST.'/admin')->assertRedirect();
    }
    public function test_optional_openid_keeps_nonce_validation(): void
    {
        config(['ppb_line.request_openid'=>true]);
        $r=$this->get(self::HOST.'/auth/line');parse_str(parse_url($r->headers->get('Location'),PHP_URL_QUERY),$q);
        self::assertSame('openid profile',$q['scope']);$this->fake(claims:['nonce'=>$q['nonce']]);
        self::assertSame(self::SUBJECT,app(LineTokens::class)->verify('synthetic-id',$q['nonce']));
        Http::assertSentCount(1);
    }
    public function test_wrong_oauth_state_consumes_flow_even_when_rejected(): void
    {
        $this->bindings();$this->fake();$this->get(self::HOST.'/auth/line');$flow=session('ppb_line_oauth');
        $this->get(self::HOST.'/auth/line/callback?state=wrong&code=synthetic')->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_STATE_MISMATCH');
        $this->get(self::HOST.'/auth/line/callback?'.http_build_query(['state'=>$flow['state'],'code'=>'synthetic']))->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_FLOW_INVALID');
        Http::assertNothingSent();
    }
    public function test_wrong_liff_challenge_leaves_other_flows_intact(): void
    {
        $this->bindings();$this->fake();$this->get(self::HOST.'/liff/analyst');$challenge=array_key_last(session('ppb_line_liff'));
        $this->postJson(self::HOST.'/auth/line/liff',['access_token'=>'synthetic-access','challenge'=>'wrong'])->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_CHALLENGE_MISMATCH');
        Http::assertNothingSent();
        $this->postJson(self::HOST.'/auth/line/liff',['access_token'=>'synthetic-access','challenge'=>$challenge])->assertRedirect(self::HOST.'/analyst');
    }
    public function test_expired_oauth_flow_does_not_exchange_code(): void
    {
        $this->bindings();$this->fake();$this->get(self::HOST.'/auth/line');$flow=session('ppb_line_oauth');$flow['issued']=time()-601;
        $this->withSession(['ppb_line_oauth'=>$flow])->get(self::HOST.'/auth/line/callback?'.http_build_query(['state'=>$flow['state'],'code'=>'synthetic']))
            ->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_FLOW_INVALID');Http::assertNothingSent();
    }
    private function identity(): array {return ['analyst_id'=>7,'user_hash'=>'synthetic-hash','context'=>app(LinePolicy::class)->context(),'expires'=>time()+3600];}
    public function test_home_expiry_is_enforced_with_valid_binding_available(): void
    {
        $this->bindings();$identity=$this->identity();$identity['expires']=time()-1;
        $this->withSession(['ppb_line_identity'=>$identity])->get(self::HOST.'/analyst')->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_SESSION_EXPIRED');
    }
    public function test_session_binding_is_reverified_on_each_request(): void
    {
        $b=Mockery::mock(LineBindings::class);$b->shouldReceive('sessionAnalyst')->times(4)->with(7,'synthetic-hash')->andReturn($this->analyst(),$this->analyst(),$this->analyst(),null);
        $this->app->instance(LineBindings::class,$b);$this->withSession(['ppb_line_identity'=>$this->identity()]);
        $this->get(self::HOST.'/analyst')->assertOk();
        $this->get(self::HOST.'/analyst')->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_SESSION_REVOKED');
    }
    public function test_context_switch_invalidates_session(): void
    {
        $this->bindings();$identity=$this->identity();config(['ppb_line.channel_id'=>'102']);
        $this->withSession(['ppb_line_identity'=>$identity])->get(self::HOST.'/analyst')->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_SESSION_CONTEXT');
    }
    public function test_liff_success_and_replay_csrf_logout(): void
    {
        $this->fake();$this->bindings();$this->get(self::HOST.'/liff/analyst')
            ->assertOk()->assertSee('LINE 登入未完成，請確認已完成帳號綁定，或重新登入。')->assertDontSee('測試名單');
        $payload=['challenge'=>array_key_last(session('ppb_line_liff')),'access_token'=>'synthetic-access','analyst_id'=>999];
        $this->postJson(self::HOST.'/auth/line/liff',$payload)->assertRedirect(self::HOST.'/analyst');
        self::assertSame(7,session('ppb_line_identity.analyst_id'));Http::assertSentCount(2);
        $this->postJson(self::HOST.'/auth/line/liff',$payload)->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_FLOW_INVALID')
            ->assertSee('LINE 登入未獲授權或已逾時，請重新登入；若尚未綁定帳號，請聯繫管理員協助綁定。')->assertDontSee('測試帳號');
        $this->post(self::HOST.'/auth/line/logout')->assertOk()->assertViewIs('ppb.line.logged-out')
            ->assertSee('已登出分析師身分。')->assertSee('重新登入')->assertSee('href="'.self::HOST.'/auth/line"', false)
            ->assertSessionMissing('ppb_line_identity');
        $this->get(self::HOST.'/analyst')->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_SESSION_MISSING');
        $this->get(self::HOST.'/liff/analyst');$this->app->instance('env','local');
        $this->postJson(self::HOST.'/auth/line/liff',['challenge'=>array_key_last(session('ppb_line_liff')),'access_token'=>'synthetic-access'])->assertStatus(419);
    }
    public function test_closed_flag_host_and_unready_allowlist(): void
    {
        config(['ppb_line.enabled'=>false]);
        foreach(['/auth/line','liff/schedule','liff/upload','liff/longtext','liff/stats'] as $path)$this->get(self::HOST.'/'.ltrim($path,'/'))->assertNotFound();
        config(['ppb_line.enabled'=>true]);$this->get('http://v2.csdatw.xyz/auth/line')->assertForbidden();
        $this->get('https://other.example/auth/line')->assertForbidden();
        config(['ppb_line.test_analyst_ids'=>[]]);$this->get(self::HOST.'/auth/line')->assertStatus(503);Http::assertNothingSent();
    }
    public function test_each_entry_has_independent_liff_id(): void
    {
        foreach(['analyst','schedule','upload','longtext','stats'] as $page)config(['ppb_line.liff_ids.'.$page=>'synthetic-'.$page]);
        foreach(['analyst','schedule','upload','longtext','stats'] as $page){$this->get(self::HOST.'/liff/'.$page)->assertOk()->assertSee('synthetic-'.$page);self::assertSame($page,collect(session('ppb_line_liff'))->last()['page']);}
        config(['ppb_line.liff_ids.schedule'=>'']);$this->get(self::HOST.'/liff/schedule')->assertStatus(503);
    }
    public function test_production_second_allowlist_default_and_restrictive(): void
    {
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201']);$p=app(LinePolicy::class);
        self::assertTrue($p->ready());self::assertTrue($p->allowed(7));self::assertTrue($p->allowed(8));$context=$p->context();
        config(['ppb_line.production_analyst_ids'=>[7]]);self::assertTrue($p->allowed(7));self::assertFalse($p->allowed(8));self::assertNotSame($context,$p->context());
        config(['ppb_line.production_analyst_ids'=>[],'ppb_line.production_allowlist_configured'=>true]);self::assertFalse($p->allowed(7));
    }
    public function test_unbound_verified_identity_has_explicit_binding_denial(): void
    {
        $this->fake();$b=Mockery::mock(LineBindings::class);$b->shouldReceive('resolve')->once()->with(self::SUBJECT)->andReturnNull();
        $this->app->instance(LineBindings::class,$b);$this->get(self::HOST.'/liff/analyst');
        $this->postJson(self::HOST.'/auth/line/liff',['challenge'=>array_key_last(session('ppb_line_liff')),'access_token'=>'synthetic-access'])
            ->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_BINDING_DENIED');Http::assertSentCount(2);
    }
    public function test_unexpected_http_exception_cannot_impersonate_a_known_rejection(): void
    {
        Http::fake(fn()=>throw new \LogicException('synthetic-private-token'));
        $this->get(self::HOST.'/liff/analyst');
        $this->postJson(self::HOST.'/auth/line/liff',['challenge'=>array_key_last(session('ppb_line_liff')),'access_token'=>'synthetic-access'])
            ->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_AUTH_UNAVAILABLE')->assertDontSee('synthetic-private-token');
        self::assertNull(session('ppb_line_identity'));
    }

    public static function destinations(): array
    {
        return [
            ['longtext','pick_id=42&month=2026-12&next=https://external.invalid','?pick_id=42&month=2026-12'],
            ['longtext','mode=standalone&redirect=https://external.invalid','?mode=standalone'],
            ['upload','pick_id=3&mode=standalone','?pick_id=3'],
            ['schedule','month=2027-01&url=https://external.invalid','?month=2027-01'],
            ['longtext','pick_id=-4&month=2026-13&mode=external',''],
            ['longtext','pick_id[]=4&month[]=2026-01&mode[]=standalone',''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('destinations')]
    public function test_liff_login_preserves_only_valid_local_parameters(string $page,string $input,string $suffix): void
    {
        $this->bindings();
        $this->fake();
        config(['ppb_line.liff_ids.'.$page=>'synthetic']);
        $endpoint=self::HOST.'/liff/'.$page;
        $start=$this->get($endpoint.'?'.$input)->assertOk()->assertViewHas('liffEndpoint',$endpoint.$suffix);
        $this->postJson(self::HOST.'/auth/line/liff',['challenge'=>$start->viewData('challenge'),
            'access_token'=>'synthetic-access','redirect'=>'https://external.invalid','pick_id'=>99])
            ->assertRedirect($endpoint.$suffix);
    }

    public function test_liff_challenges_verify_independently_in_reverse_order_and_only_once(): void
    {
        $this->bindings();
        $this->fake();
        config(['ppb_line.liff_ids.schedule'=>'schedule','ppb_line.liff_ids.stats'=>'stats']);
        $first = $this->get(self::HOST.'/liff/schedule')->assertOk()->viewData('challenge');
        $second = $this->get(self::HOST.'/liff/stats')->assertOk()->viewData('challenge');
        $csrf = csrf_token();
        foreach ([$second=>'stats', $first=>'schedule'] as $challenge=>$page) {
            self::assertSame($csrf, csrf_token());
            $payload = ['challenge'=>$challenge, 'access_token'=>'synthetic-access'];
            $this->postJson(self::HOST.'/auth/line/liff', $payload)->assertRedirect(self::HOST.'/liff/'.$page);
            $this->postJson(self::HOST.'/auth/line/liff', $payload)->assertForbidden();
        }
        Http::assertSentCount(4);
    }

    public function test_liff_caps_pending_challenges_and_prunes_expired_entries(): void
    {
        for ($i=0; $i<11; $i++) {
            $keys[] = $this->get(self::HOST.'/liff/analyst')->assertOk()->viewData('challenge');
        }
        self::assertCount(10, session('ppb_line_liff'));
        self::assertArrayNotHasKey($keys[0], session('ppb_line_liff'));
        session()->put('ppb_line_liff.'.$keys[5].'.issued', time()-601);
        $this->postJson(self::HOST.'/auth/line/liff',['challenge'=>$keys[5],'access_token'=>'synthetic-access'])->assertForbidden();
        self::assertCount(9, session('ppb_line_liff'));
        Http::assertNothingSent();
    }
}
