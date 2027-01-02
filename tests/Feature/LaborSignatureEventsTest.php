<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborPdf,LaborReports,SalaryDocuments};
use App\Services\Ppb\Line\LineBindings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Auth,DB,Http,Schema,Storage};
use Tests\Support\{LineAdminFixture,LaborBundleFixture};
use Tests\TestCase;

class LaborSignatureEventsTest extends TestCase
{
    use \Tests\Support\SignerFixture;
    use LineAdminFixture,LaborBundleFixture;
    private const HOST='https://v2.csdatw.xyz';
    private const ADMIN=self::HOST.'/admin/labor-reports';
    private const UA='Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1';
    private function setupEvents(): object
    {
        $this->database();$this->staff();Storage::fake('labor_private');Http::preventStrayRequests();Http::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 22:22:00','Asia/Taipei'));
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null]);
        DB::table('ppb_analysts')->where('id',8)->update(['name'=>'子乃花','display_name'=>null]);
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();$this->bundleSchemaAndSalary();
        $this->completeSigner();
        (require database_path('migrations/2026_12_29_000045_create_ppb_rating_month_completions.php'))->up();
        \App\Services\Ppb\Evaluation\RatingMonthCompletion::record(now('Asia/Taipei')->format('Y-m'), 71);
        app(SalaryDocuments::class)->create(7,71,'2026-11');return DB::table('ppb_labor_reports')->sole();
    }
    private function grant(object $r,string $char='a'): array
    {
        // Only fixture setup of an already-issued link; no LINE request needed to test request capture.
        $token=str_repeat($char,64);$hash=hash('sha256',$token);
        DB::table('ppb_labor_reports')->where('id',$r->id)->update(['token_hash'=>$hash,'sent_at'=>now(),'expires_at'=>now()->addDays(7)]);
        $this->postJson(self::HOST.'/labor-sign/open',['sign_token'=>$token])->assertOk();
        return session('ppb_labor_grant');
    }
    private function submit(string $ip='198.51.100.23',string $ua=self::UA,array $extra=[],?array $strokes=null)
    {
        return $this->withServerVariables(['REMOTE_ADDR'=>$ip])->withHeaders(['User-Agent'=>$ua,
            'X-Forwarded-For'=>'203.0.113.99','X-Real-IP'=>'203.0.113.98','Forwarded'=>'for=203.0.113.97'])
            ->postJson(self::HOST.'/labor-sign/submit',$extra+['strokes'=>$strokes??[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]]);
    }
    public function test_success_records_server_ip_user_agent_time_and_matching_files_atomically_and_ignores_spoofed_input(): void
    {
        $r=$this->setupEvents();$grant=$this->grant($r);
        $this->submit(extra:['ip_address'=>'203.0.113.1','user_agent'=>'forged body'])->assertOk()->assertJson(['ok'=>true,'message'=>'簽名已完成，謝謝。']);
        $signed=DB::table('ppb_labor_reports')->sole();$event=DB::table('ppb_labor_signature_events')->sole();
        self::assertSame('198.51.100.23',$event->ip_address);self::assertSame(self::UA,$event->user_agent);
        self::assertSame($signed->signed_at,$event->signed_at);self::assertSame((int)$signed->revision,(int)$event->report_revision);
        self::assertSame((int)$r->id,(int)$event->labor_report_id);
        foreach(['signature_path','signed_path','signature_sha256','signed_sha256'] as $field)self::assertSame($signed->$field,$event->$field);
        $disk=Storage::disk('labor_private');self::assertSame($event->signature_sha256,hash('sha256',$disk->get($event->signature_path)));self::assertSame($event->signed_sha256,hash('sha256',$disk->get($event->signed_path)));
        self::assertSame($r->template_sha256,$event->template_sha256);
        $this->withSession(['ppb_labor_grant'=>$grant]);$this->submit()->assertStatus(410);self::assertSame(1,DB::table('ppb_labor_signature_events')->count());Http::assertNothingSent();
    }
    public function test_confirmed_resend_preserves_first_event_and_resigning_appends_ipv6_device_and_new_file_references(): void
    {
        $r=$this->setupEvents();$this->grant($r);$this->submit()->assertOk();$first=DB::table('ppb_labor_signature_events')->sole();
        config(['ppb_line.enabled'=>true,'ppb_line.webhook_enabled'=>true,'ppb_line.messaging_send_enabled'=>true,'ppb_line.messaging_api_token'=>'synthetic']);
        $this->contact();app(LineBindings::class)->bindTestForOwner(7,'U'.str_repeat('d',32));Http::fake(['https://api.line.me/v2/bot/message/push'=>Http::response([],200)]);
        $current=DB::table('ppb_labor_reports')->sole();$this->travel(2)->minutes();
        $this->post(self::ADMIN.'/'.$r->id.'/send',['revision'=>$current->revision])->assertRedirect();
        $waiting=DB::table('ppb_labor_reports')->sole();self::assertNull($waiting->signed_at);self::assertSame($first->signed_path,$waiting->signed_path);self::assertEquals($first,DB::table('ppb_labor_signature_events')->sole());
        $message=Http::recorded()->last()[0]->data()['messages'][0];$token=parse_url($message['contents']['footer']['contents'][2]['action']['uri'],PHP_URL_FRAGMENT);
        $this->postJson(self::HOST.'/labor-sign/open',['sign_token'=>$token])->assertOk();
        $this->submit('2001:db8::42','Mozilla/5.0 (Linux; Android 15) Chrome/131.0.0.0 Mobile Safari/537.36',strokes:[[[40,220],[200,40],[380,220],[550,40],[740,220],[850,40]]])->assertOk();
        $events=DB::table('ppb_labor_signature_events')->orderBy('id')->get();self::assertCount(2,$events);self::assertEquals($first,$events[0]);
        self::assertSame('2001:db8::42',$events[1]->ip_address);self::assertStringContainsString('Android 15',$events[1]->user_agent);self::assertNotSame($events[0]->signed_at,$events[1]->signed_at);
        $latest=DB::table('ppb_labor_reports')->sole();self::assertSame($latest->signed_path,$events[1]->signed_path);self::assertNotSame($events[0]->signature_sha256,$events[1]->signature_sha256);
        foreach($events as $e){self::assertSame($e->signature_sha256,hash('sha256',Storage::disk('labor_private')->get($e->signature_path)));self::assertSame($e->signed_sha256,hash('sha256',Storage::disk('labor_private')->get($e->signed_path)));}
        $history=$this->getJson(self::ADMIN.'/'.$r->id.'/signatures')->assertOk()->assertJsonPath('total',2);self::assertSame($events[1]->signed_sha256,$history->json('events.0.signed_sha256'));Http::assertSentCount(1);
        $this->evidence($r);
    }
    public function test_event_insert_failure_rolls_back_signature_and_cleans_only_unrecorded_output_then_same_grant_can_retry(): void
    {
        $r=$this->setupEvents();$this->grant($r);$before=DB::table('ppb_labor_reports')->sole();
        DB::statement("CREATE TRIGGER fail_signature_event BEFORE INSERT ON ppb_labor_signature_events BEGIN SELECT RAISE(ABORT, 'fixture event failure'); END");
        $this->submit()->assertStatus(503);self::assertEquals($before,DB::table('ppb_labor_reports')->sole());self::assertSame(0,DB::table('ppb_labor_signature_events')->count());self::assertCount(0,Storage::disk('labor_private')->allFiles('signed'));
        DB::statement('DROP TRIGGER fail_signature_event');$this->submit()->assertOk();self::assertSame(1,DB::table('ppb_labor_signature_events')->count());Http::assertNothingSent();
    }
    public function test_invalid_signature_and_missing_migration_do_not_create_unaudited_success_or_consume_link(): void
    {
        $r=$this->setupEvents();$this->grant($r);$this->submit(strokes:[])->assertUnprocessable();self::assertSame(0,DB::table('ppb_labor_signature_events')->count());
        (require database_path('migrations/2026_12_27_000039_create_ppb_labor_signature_events.php'))->down();
        $this->submit()->assertStatus(503);self::assertNull(DB::table('ppb_labor_reports')->sole()->signed_at);self::assertCount(0,Storage::disk('labor_private')->allFiles('signed'));
        $this->getJson(self::ADMIN.'/'.$r->id.'/signatures')->assertOk()->assertJsonPath('ready',false)->assertJsonPath('total',0);
        (require database_path('migrations/2026_12_27_000039_create_ppb_labor_signature_events.php'))->up();$this->submit()->assertOk();Http::assertNothingSent();
    }
    public function test_owner_history_is_private_paginated_report_scoped_and_legacy_signatures_have_no_invented_events(): void
    {
        $r=$this->setupEvents();$disk=Storage::disk('labor_private');$disk->put('old-signed.pdf',app(LaborPdf::class)->template());
        $migration=require database_path('migrations/2026_12_27_000039_create_ppb_labor_signature_events.php');$migration->down();
        DB::table('ppb_labor_reports')->where('id',$r->id)->update(['signed_at'=>now(),'signed_path'=>'old-signed.pdf','signed_sha256'=>LaborPdf::SHA]);
        $migration->up(); // Existing signatures receive no fabricated event during migration.
        $url=self::ADMIN.'/'.$r->id.'/signatures';$this->getJson($url)->assertOk()->assertJsonPath('ready',true)->assertJsonPath('events',[])->assertJsonPath('total',0)->assertJsonPath('current_signed_at','2026-12-27 22:22:00');
        $this->get(self::ADMIN)->assertOk()->assertSee('簽名紀錄')->assertSee('data-labor-signatures',false);self::assertSame(0,DB::table('ppb_labor_signature_events')->count());
        // Synthetic historical events exercise pagination; never backfill production rows.
        for($i=0;$i<12;$i++)DB::table('ppb_labor_signature_events')->insert(['labor_report_id'=>$r->id,'report_revision'=>$i+2,'signed_at'=>'2026-12-27 14:22:00','ip_address'=>null,'user_agent'=>'<img src=x onerror=alert(1)>',
            'signature_path'=>'private-signature.png','signed_path'=>'old-signed.pdf','signature_sha256'=>str_repeat('a',64),'signed_sha256'=>LaborPdf::SHA,'template_sha256'=>LaborPdf::SHA]);
        $page=$this->getJson($url)->assertOk()->assertJsonPath('total',12)->assertJsonCount(10,'events')->assertJsonPath('events.0.signed_at','2026-12-27 22:22:00');
        self::assertStringContainsString('no-store',$page->headers->get('Cache-Control'));$page->assertHeader('X-Robots-Tag','noindex, nofollow, noarchive');
        foreach(['signature_path','signed_path','token_hash','expires_at'] as $field)self::assertArrayNotHasKey($field,$page->json('events.0'));
        $this->getJson($url.'?page=2')->assertOk()->assertJsonCount(2,'events');$this->getJson($url.'?page=0')->assertUnprocessable();$this->getJson(self::ADMIN.'/999/signatures')->assertNotFound();
        app(SalaryDocuments::class)->create(8,71,'2026-11');$other=DB::table('ppb_labor_reports')->where('analyst_id',8)->sole();$this->getJson(self::ADMIN.'/'.$other->id.'/signatures')->assertOk()->assertJsonPath('total',0);
        $before=DB::table('ppb_labor_signature_events')->get();$this->staff(owner:false);$this->getJson($url)->assertForbidden();$this->get(self::ADMIN)->assertForbidden();$this->staff(active:false);$this->getJson($url)->assertForbidden();
        Auth::guard('ppb')->logout();$this->get($url)->assertRedirect('/admin/login');self::assertEquals($before,DB::table('ppb_labor_signature_events')->get());Http::assertNothingSent();
    }
    private function evidence(object $r): void
    {
        if(!$dir=getenv('LABOR_SIGNATURE_EVIDENCE_DIR'))return;
        file_put_contents($dir.'/history.json',$this->getJson(self::ADMIN.'/'.$r->id.'/signatures')->assertOk()->getContent());
        file_put_contents($dir.'/page.html',$this->get(self::ADMIN)->assertOk()->getContent());
    }
}
