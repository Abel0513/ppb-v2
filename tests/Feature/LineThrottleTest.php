<?php
namespace Tests\Feature;

use App\Http\Controllers\Ppb\LinePortalController;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Support\LineSqliteFixture;
use Tests\TestCase;

class LineThrottleTest extends TestCase
{
    use LineSqliteFixture;
    private function fakeBusiness(): void
    {
        $portal=Mockery::mock(LinePortalController::class)->makePartial();
        $portal->shouldReceive('page')->andReturnUsing(fn()=>response('portal-ok'));
        $portal->shouldReceive('submit')->andReturnUsing(fn()=>response('upload-ok'));
        $portal->shouldReceive('content')->andReturnUsing(fn()=>response('content-ok'));
        $this->app->instance(LinePortalController::class,$portal);
    }
    public function test_verified_actor_budget_is_shared_by_portal_routes_and_separate_from_auth_ip(): void
    {
        $this->lineDatabase();$this->fakeBusiness();$this->withSession(['ppb_line_identity'=>$this->lineIdentity()]);
        foreach(['analyst','schedule','upload','longtext','stats'] as $page)$this->get('https://v2.csdatw.xyz/liff/'.$page)->assertOk();
        $this->post('https://v2.csdatw.xyz/liff/upload')->assertOk();
        $this->post('https://v2.csdatw.xyz/liff/longtext')->assertOk();
        $this->get('https://v2.csdatw.xyz/liff/longtext/content/1')->assertOk();
        for($i=8;$i<120;$i++)$this->get('https://v2.csdatw.xyz/liff/analyst')->assertOk();
        $this->post('https://v2.csdatw.xyz/liff/upload')->assertStatus(429);
        // Same verified analyst, new IP: still exhausted (not keyed by IP).
        $this->withServerVariables(['REMOTE_ADDR'=>'192.0.2.2'])->get('https://v2.csdatw.xyz/liff/schedule')->assertStatus(429);
        // Different verified analyst, original/shared IP: gets an independent budget.
        $this->withServerVariables(['REMOTE_ADDR'=>'127.0.0.1'])->withSession(['ppb_line_identity'=>$this->lineIdentity(8)]);
        $this->get('https://v2.csdatw.xyz/liff/schedule')->assertOk();
        for($i=0;$i<20;$i++)$this->get('https://v2.csdatw.xyz/auth/line')->assertRedirect();
        $this->post('https://v2.csdatw.xyz/auth/line/liff')->assertStatus(429);
        // Auth bucket exhaustion does not exhaust this analyst's portal bucket.
        $this->get('https://v2.csdatw.xyz/liff/schedule')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR'=>'192.0.2.3'])->get('https://v2.csdatw.xyz/auth/line')->assertRedirect();
        Http::assertNothingSent();
    }
    public function test_auth_post_is_strictly_ip_limited_and_anonymous_portal_uses_its_own_ip_bucket(): void
    {
        $this->lineDatabase();
        for($i=0;$i<20;$i++)$this->postJson('https://v2.csdatw.xyz/auth/line/liff')->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_FLOW_INVALID');
        $this->get('https://v2.csdatw.xyz/auth/line/callback')->assertStatus(429);
        for($i=0;$i<60;$i++)$this->get('https://v2.csdatw.xyz/liff/analyst')->assertOk();
        $this->get('https://v2.csdatw.xyz/liff/schedule')->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR'=>'192.0.2.4'])->get('https://v2.csdatw.xyz/liff/analyst')->assertOk();
        Http::assertNothingSent();
    }
    public function test_forged_session_id_cannot_consume_the_verified_analyst_budget(): void
    {
        $this->lineDatabase();$this->fakeBusiness();$forged=$this->lineIdentity();$forged['user_hash']='wrong';
        for($i=0;$i<60;$i++)$this->withSession(['ppb_line_identity'=>$forged])->get('https://v2.csdatw.xyz/liff/analyst')->assertOk();
        $this->withSession(['ppb_line_identity'=>$forged])->get('https://v2.csdatw.xyz/liff/analyst')->assertStatus(429);
        $this->withSession(['ppb_line_identity'=>$this->lineIdentity()])->get('https://v2.csdatw.xyz/liff/analyst')->assertOk();
        Http::assertNothingSent();
    }
}
