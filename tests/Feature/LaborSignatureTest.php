<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborPdf,LaborReports,LaborSignature};
use App\Services\Ppb\Line\{LineBindings,LinePolicy};
use Illuminate\Support\Facades\{Auth,DB,Http,Log,Storage};
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class LaborSignatureTest extends TestCase
{
    use \Tests\Support\SignerFixture;
    use LineAdminFixture, \Tests\Support\LaborBundleFixture;
    private const URL='https://v2.csdatw.xyz/admin/labor-reports';
    private function setupLabor(): void
    {
        $this->database(); $this->staff(); Storage::fake('labor_private');
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null]);
        DB::table('ppb_analysts')->where('id',8)->update(['name'=>'子乃花','display_name'=>null]);
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();
        $this->bundleSchemaAndSalary();
        $this->completeSigner();
        (require database_path('migrations/2026_12_29_000045_create_ppb_rating_month_completions.php'))->up();
        \App\Services\Ppb\Evaluation\RatingMonthCompletion::record(now('Asia/Taipei')->format('Y-m'), 71);
        config(['app.debug'=>false,'ppb_line.enabled'=>true,'ppb_line.webhook_enabled'=>true,'ppb_line.messaging_send_enabled'=>true,'ppb_line.messaging_api_token'=>'synthetic']);
        $contact=$this->contact();
        app(LineBindings::class)->bindTestForOwner(7,'U'.str_repeat('d',32));
        DB::table('ppb_analysts')->where('id',7)->update(['line_id'=>'FORMAL_BINDING_UNCHANGED']);
        Http::fake(['https://api.line.me/v2/bot/message/push'=>Http::response([],200)]);
    }
    private function createReport(): object
    {
        $this->post(self::URL,['analyst_id'=>7])->assertRedirect(self::URL);
        return DB::table('ppb_labor_reports')->orderByDesc('id')->first();
    }
    private function sendReport(object $r): string
    {
        $this->post(self::URL.'/'.$r->id.'/send',['revision'=>$r->revision])->assertRedirect(self::URL);
        $requests=Http::recorded(); $body=$requests->last()[0]->data();
        self::assertSame('U'.str_repeat('d',32),$body['to']);
        self::assertSame(1,preg_match('~https://v2\.csdatw\.xyz/labor-sign#([a-f0-9]{64})~',$body['messages'][0]['contents']['footer']['contents'][2]['action']['uri'],$m));
        return $m[1];
    }
    private function strokes(): array { return [[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]; }
    private function openLink(string $token)
    {
        return $this->postJson('https://v2.csdatw.xyz/labor-sign/open',['sign_token'=>$token]);
    }
    public function test_legacy_signer_only_sees_the_authorized_profile_and_must_recheck_after_owner_edits(): void
    {
        $this->setupLabor();
        $report = $this->createReport();
        $token = $this->sendReport($report);
        $profile = $this->openLink($token)->assertOk()->json('profile');
        $this->getJson($profile)->assertOk()->assertJsonPath('details.name', '元');
        $this->getJson(dirname($profile, 2).'/s999/profile')->assertForbidden();
        $this->getJson(dirname($profile, 2).'/s999/profile/front')->assertForbidden();
        $this->postJson('https://v2.csdatw.xyz/admin/analysts/7/labor-details', ['phone'=>''] + $this->signerDetails('新姓名'))->assertOk();
        $this->getJson($profile)->assertJsonPath('details.name', '新姓名');
        $this->postJson($profile, ['action'=>'check'])->assertJsonPath('missing', ['聯絡電話']);
        $this->postJson('https://v2.csdatw.xyz/labor-sign/submit', ['strokes'=>$this->strokes()])->assertUnprocessable();
        $this->travel(8)->days();
        $this->getJson($profile)->assertGone();
        $this->getJson($profile.'/front')->assertGone();
    }

    public function test_owner_can_create_private_unsigned_document_and_download_together_with_salary(): void
    {
        $this->setupLabor(); $this->get(self::URL)->assertOk()->assertSee('勞報管理');
        $r=$this->createReport(); $disk=Storage::disk('labor_private');
        // New documents clear the template's preprinted nationality tick when unknown.
        self::assertStringStartsWith('%PDF-',$disk->get($r->blank_path));
        self::assertSame($r->template_sha256,hash('sha256',$disk->get($r->blank_path)));
        self::assertNull($r->signed_at); self::assertNull($r->token_hash);
        self::assertSame('private',$disk->getVisibility($r->blank_path));
        $this->get(self::URL)->assertOk()->assertSee('未發送');
        $this->get(self::URL.'/'.$r->id.'/download?kind=blank')->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get(self::URL.'/'.$r->id.'/download')->assertOk();
        $this->post(self::URL,['analyst_id'=>7])->assertRedirect(); self::assertSame(1,DB::table('ppb_labor_reports')->count());
        Http::assertNothingSent();
        $html=view('ppb.partials.sidebar')->render(); self::assertStringContainsString('/admin/labor-reports',$html);
    }
    public function test_nonowners_never_see_link_and_every_direct_admin_action_is_denied(): void
    {
        $this->setupLabor(); $r=$this->createReport();
        foreach ([true,false] as $manage) {
            $this->staff(manage:$manage,owner:false);
            self::assertStringNotContainsString('/admin/labor-reports',view('ppb.partials.sidebar')->render());
            $this->get(self::URL)->assertForbidden();
            $this->post(self::URL,['analyst_id'=>7])->assertForbidden();
            $this->post(self::URL.'/'.$r->id.'/send',['revision'=>1])->assertForbidden();
            $this->get(self::URL.'/'.$r->id.'/download?kind=blank')->assertForbidden();
        }
        $this->staff(active:false); $this->get(self::URL)->assertForbidden();
        self::assertStringNotContainsString('/admin/labor-reports',view('ppb.partials.sidebar')->render());
        Auth::guard('ppb')->logout(); $this->get(self::URL)->assertRedirect('/admin/login');
        Http::assertNothingSent(); self::assertSame(1,DB::table('ppb_labor_reports')->count());
    }
    public function test_test_channel_delivery_stores_hash_only_and_never_uses_formal_id(): void
    {
        $this->setupLabor(); $r=$this->createReport(); $token=$this->sendReport($r);
        $r=DB::table('ppb_labor_reports')->where('id',$r->id)->first();
        self::assertSame(hash('sha256',$token),$r->token_hash); self::assertNotNull($r->sent_at);
        self::assertStringNotContainsString($token,json_encode($r));
        self::assertStringNotContainsString('U'.str_repeat('d',32),json_encode($r));
        $this->get(self::URL)->assertOk()->assertSee('已發送未簽')->assertDontSee($token);
        self::assertSame('FORMAL_BINDING_UNCHANGED',DB::table('ppb_analysts')->where('id',7)->value('line_id'));
        $this->post(self::URL.'/'.$r->id.'/send',['revision'=>1])->assertConflict();
        Http::assertSentCount(1);
    }
    public function test_each_existing_send_flag_and_production_channel_pin_prevent_http(): void
    {
        $this->setupLabor(); $r=$this->createReport();
        foreach (['enabled','webhook_enabled','messaging_send_enabled'] as $flag) {
            config(['ppb_line.'.$flag=>false]);
            $this->post(self::URL.'/'.$r->id.'/send',['revision'=>$r->revision])->assertRedirect();
            $r=DB::table('ppb_labor_reports')->where('id',$r->id)->first(); self::assertNull($r->sent_at); self::assertNull($r->token_hash);
            config(['ppb_line.'.$flag=>true]);
        }
        config(['ppb_line.messaging_channel_id'=>config('ppb_line.production_messaging_channel_id')]);
        $this->post(self::URL.'/'.$r->id.'/send',['revision'=>$r->revision])->assertStatus(422);
        self::assertFalse(app(\App\Services\Ppb\Line\LineMessaging::class)->pushPrivateLink('U'.str_repeat('d',32),'synthetic'));
        Http::assertNothingSent();
    }
    public function test_missing_test_identity_fails_without_falling_back_to_formal_binding(): void
    {
        $this->setupLabor(); $r=$this->createReport(); DB::table('ppb_line_pending_contacts')->delete();
        $this->postJson(self::URL.'/'.$r->id.'/send',['revision'=>1])->assertUnprocessable();
        Http::assertNothingSent(); self::assertNull(DB::table('ppb_labor_reports')->value('token_hash'));
    }
    public function test_bad_token_expired_token_anonymous_download_and_headers(): void
    {
        $this->setupLabor(); $r=$this->createReport(); $token=$this->sendReport($r);
        Auth::guard('ppb')->logout();
        $this->get('https://v2.csdatw.xyz/labor-sign')->assertOk()->assertSee('手寫簽名區')->assertHeader('X-Robots-Tag','noindex, nofollow, noarchive');
        $this->get('https://v2.csdatw.xyz/labor-sign/document')->assertNotFound();
        $this->openLink(str_repeat('a',64))->assertNotFound()->assertHeader('Referrer-Policy','no-referrer');
        $this->openLink('fake')->assertUnprocessable();
        $this->openLink($token)->assertOk();
        $this->get('https://v2.csdatw.xyz/labor-sign/document')->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get(self::URL.'/'.$r->id.'/download?kind=blank')->assertRedirect('/admin/login');
        $this->get('https://v2.csdatw.xyz/storage/labor/'.$r->blank_path)->assertForbidden();
        self::assertFalse(config('filesystems.disks.labor_private.serve'));
        $this->travel(8)->days(); $this->openLink($token)->assertStatus(410);
        $this->get('https://v2.csdatw.xyz/labor-sign/document')->assertNotFound();
    }
    public function test_anonymous_mobile_signing_is_atomic_single_use_and_signed_pdf_stays_private(): void
    {
        $this->setupLabor(); $r=$this->createReport(); $token=$this->sendReport($r); Auth::guard('ppb')->logout();
        $this->openLink($token)->assertOk(); $grant=session('ppb_labor_grant');
        $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertOk()->assertJsonPath('ok',true);
        $r=DB::table('ppb_labor_reports')->where('id',$r->id)->first(); self::assertNotNull($r->signed_at);
        $disk=Storage::disk('labor_private');
        self::assertStringStartsWith('%PDF-',$disk->get($r->signed_path)); self::assertStringStartsWith("\x89PNG\r\n\x1a\n",$disk->get($r->signature_path));
        self::assertSame($r->signed_sha256,hash('sha256',$disk->get($r->signed_path)));
        $this->openLink($token)->assertStatus(410);
        $this->withSession(['ppb_labor_grant'=>$grant])->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertStatus(410);
        self::assertSame($r->signed_sha256,DB::table('ppb_labor_reports')->value('signed_sha256'));
        $this->staff(); $this->get(self::URL)->assertOk()->assertSee('已簽名');
        $this->get(self::URL.'/'.$r->id.'/download')->assertOk()->assertHeader('Content-Type','application/pdf');
        self::assertStringNotContainsString('/storage/',view('ppb.labor.sign')->render());
        // Repeated use of the signing token still fails; signed-row resend is covered separately.
        Http::assertSentCount(1);
    }
    public function test_invalid_empty_out_of_bounds_or_huge_strokes_do_not_sign(): void
    {
        $this->setupLabor(); $r=$this->createReport(); $token=$this->sendReport($r); $this->openLink($token)->assertOk();
        foreach ([[],[[[1,1],[1,1]]],[[[0,0],[901,30]]],[[['x',1],[4,5]]],array_fill(0,65,[[1,1],[20,20]])] as $strokes) {
            $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',compact('strokes'))->assertUnprocessable();
            self::assertNull(DB::table('ppb_labor_reports')->value('signed_at'));
        }
        self::assertCount(0,Storage::disk('labor_private')->allFiles('signed'));self::assertCount(1,Storage::disk('labor_private')->allFiles('reports'));
    }
    public function test_failed_pdf_creation_cleans_signature_files_and_link_can_retry(): void
    {
        $this->setupLabor(); $r=$this->createReport(); $token=$this->sendReport($r); $this->openLink($token)->assertOk();
        $this->mock(LaborPdf::class)->shouldReceive('sign')->once()->andThrow(new \RuntimeException('synthetic'));
        $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertStatus(503);
        self::assertNull(DB::table('ppb_labor_reports')->value('signed_at')); self::assertCount(0,Storage::disk('labor_private')->allFiles('signed'));self::assertCount(1,Storage::disk('labor_private')->allFiles('reports'));
        $this->openLink($token)->assertOk();
    }
    public function test_private_line_failure_never_logs_bearer_link_or_destination(): void
    {
        $this->setupLabor(); $r=$this->createReport(); $leaks=[];
        Http::swap((new \Illuminate\Http\Client\Factory)->preventStrayRequests()->fake(function ($request) use (&$leaks) { $leaks=$request->data(); return Http::response($leaks,400); }));
        Log::spy();
        $this->post(self::URL.'/'.$r->id.'/send',['revision'=>1])->assertRedirect();
        Log::shouldHaveReceived('error')->once()->with('LINE 私人連結發送未獲受理',['action'=>'push','status'=>400]);
        self::assertNull(DB::table('ppb_labor_reports')->value('token_hash')); self::assertNull(DB::table('ppb_labor_reports')->value('sent_at'));
    }
    public function test_pdf_preserves_original_text_fonts_and_every_pixel_outside_the_signature_box(): void
    {
        $this->setupLabor();
        $dir=sys_get_temp_dir().'/ppb-labor-'.bin2hex(random_bytes(6)); mkdir($dir,0700);
        try {
            $source=resource_path('ppb/private/labor-reward-template.pdf');
            file_put_contents($dir.'/signature.png',app(LaborSignature::class)->png($this->strokes()));
            file_put_contents($dir.'/signed.pdf',app(LaborPdf::class)->sign($source,$dir.'/signature.png'));
            $run=static function(array $args): string {
                $p=new \Symfony\Component\Process\Process($args); $p->setTimeout(20); $p->mustRun(); return $p->getOutput();
            };
            self::assertSame($run(['pdftotext','-layout',$source,'-']),$run(['pdftotext','-layout',$dir.'/signed.pdf','-']));
            $run(['pdftoppm','-scale-to','1200','-singlefile',$source,$dir.'/original']);
            $run(['pdftoppm','-scale-to','1200','-singlefile',$dir.'/signed.pdf',$dir.'/signed']);
            $read=static function(string $path): array {
                $bytes=file_get_contents($path); preg_match('/^P6\s+(\d+)\s+(\d+)\s+255\n/',$bytes,$m);
                return [(int)$m[1],(int)$m[2],substr($bytes,strlen($m[0]))];
            };
            [$w,$h,$a]=$read($dir.'/original.ppm'); [$w2,$h2,$b]=$read($dir.'/signed.ppm');
            self::assertSame([$w,$h],[$w2,$h2]); self::assertNotSame($a,$b);
            $left=(int)floor(LaborPdf::X/210.015*$w)-2; $right=(int)ceil((LaborPdf::X+LaborPdf::WIDTH)/210.015*$w)+2;
            $top=(int)floor(LaborPdf::Y/297.011*$h)-2; $bottom=(int)ceil((LaborPdf::Y+LaborPdf::HEIGHT)/297.011*$h)+2;
            for($y=0;$y<$h;$y++) {
                $offset=$y*$w*3;
                if($y<$top||$y>$bottom) self::assertSame(substr($a,$offset,$w*3),substr($b,$offset,$w*3),'unchanged row '.$y);
                else {
                    self::assertSame(substr($a,$offset,$left*3),substr($b,$offset,$left*3));
                    self::assertSame(substr($a,$offset+$right*3,($w-$right)*3),substr($b,$offset+$right*3,($w-$right)*3));
                }
            }
        } finally { foreach(glob($dir.'/*') as $p)unlink($p); rmdir($dir); }
    }

    public function test_actual_signature_javascript_draw_clear_submit_and_errors(): void
    {
        $p=new \Symfony\Component\Process\Process([getenv('PPB_TEST_NODE')?:'node',base_path('tests/Support/labor-sign-ui-test.cjs')],base_path());
        $p->setTimeout(20); $p->mustRun(); self::assertStringContainsString('PASS',$p->getOutput());
    }

    public function test_public_exchange_and_submit_require_csrf_without_backend_login(): void
    {
        $this->setupLabor(); $r=$this->createReport(); $token=$this->sendReport($r); Auth::guard('ppb')->logout();
        $this->app->detectEnvironment(fn()=> 'production');
        try {
            $this->postJson('https://v2.csdatw.xyz/labor-sign/open',['sign_token'=>$token])->assertStatus(419)->assertHeader('X-Robots-Tag','noindex, nofollow, noarchive')->assertHeader('Pragma','no-cache');
            $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertStatus(419);
            self::assertNull(DB::table('ppb_labor_reports')->value('signed_at'));
        } finally { $this->app->detectEnvironment(fn()=> 'testing'); }
    }

    public function test_resend_rotates_old_link_and_old_signature_session_is_rejected(): void
    {
        $this->setupLabor(); $r=$this->createReport(); $old=$this->sendReport($r); $this->openLink($old)->assertOk();
        $grant=session('ppb_labor_grant');
        $r=DB::table('ppb_labor_reports')->where('id',$r->id)->first(); $new=$this->sendReport($r);
        self::assertNotSame($old,$new); $this->openLink($old)->assertNotFound();
        $this->withSession(['ppb_labor_grant'=>$grant])->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertNotFound();
        $this->openLink($new)->assertOk(); self::assertNull(DB::table('ppb_labor_reports')->value('signed_at'));
    }

    public function test_send_failure_or_stale_processing_claim_can_retry_without_reusing_old_token(): void
    {
        $this->setupLabor(); $r=$this->createReport();
        Http::swap((new \Illuminate\Http\Client\Factory)->preventStrayRequests()->fake(fn()=>throw new \Illuminate\Http\Client\ConnectionException('synthetic')));
        $this->post(self::URL.'/'.$r->id.'/send',['revision'=>1])->assertRedirect();
        $r=DB::table('ppb_labor_reports')->where('id',$r->id)->first(); self::assertNull($r->sent_at); self::assertNull($r->token_hash);
        DB::table('ppb_labor_reports')->where('id',$r->id)->update(['send_request_id'=>'synthetic','send_started_at'=>now()]);
        $this->post(self::URL.'/'.$r->id.'/send',['revision'=>$r->revision])->assertConflict();
        $this->travel(3)->minutes();
        Http::swap((new \Illuminate\Http\Client\Factory)->preventStrayRequests()->fake(['https://api.line.me/v2/bot/message/push'=>Http::response([],200)]));
        $token=$this->sendReport($r); $this->openLink($token)->assertOk();
    }

    public function test_create_only_migration_rollback_refuses_to_destroy_records(): void
    {
        $this->setupLabor(); $migration=require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php');
        $migration->down(); $migration->up(); (require database_path('migrations/2026_12_27_000037_add_labor_report_salary_month.php'))->up(); self::assertSame(0,DB::table('ppb_labor_reports')->count());
        $this->createReport();
        $this->expectException(\RuntimeException::class); $this->expectExceptionMessage('PPB_LABOR_REQUIRES_PRIVATE_BACKUP_BEFORE_ROLLBACK'); $migration->down();
    }

    public function test_corrupted_private_template_is_not_signed_or_silently_replaced(): void
    {
        $this->setupLabor(); $r=$this->createReport(); $token=$this->sendReport($r);
        Storage::disk('labor_private')->put($r->blank_path,'tampered');
        $this->post(self::URL,['analyst_id'=>7])->assertStatus(503);
        self::assertSame('tampered',Storage::disk('labor_private')->get($r->blank_path));
        $this->openLink($token)->assertOk();
        $this->get('https://v2.csdatw.xyz/labor-sign/document')->assertStatus(503);
        $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertStatus(503);
        self::assertNull(DB::table('ppb_labor_reports')->value('signed_at'));
        self::assertCount(0,Storage::disk('labor_private')->allFiles('signed'));self::assertCount(1,Storage::disk('labor_private')->allFiles('reports'));
    }

    public function test_signed_report_resend_reuses_clicked_row_and_keeps_previous_pdf_available(): void
    {
        $this->setupLabor();$original=$this->createReport();$old=$this->sendReport($original);$this->openLink($old)->assertOk();$grant=session('ppb_labor_grant');
        $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertOk();
        $signed=DB::table('ppb_labor_reports')->where('id',$original->id)->first();
        $disk=Storage::disk('labor_private');$before=$disk->get($signed->signed_path);
        $this->staff(owner:false);$this->post(self::URL.'/'.$signed->id.'/send',['revision'=>$signed->revision])->assertForbidden();$this->staff();
        $new=$this->sendReport($signed);$after=DB::table('ppb_labor_reports')->where('id',$original->id)->first();
        self::assertSame(1,DB::table('ppb_labor_reports')->count());self::assertNull($after->signed_at);self::assertNotNull($after->sent_at);
        foreach(['created_at','created_by_account_id','signed_path','signature_path','signed_sha256','signature_sha256'] as $field)self::assertSame($signed->$field,$after->$field,$field);
        self::assertSame($before,$disk->get($after->signed_path));self::assertSame(hash('sha256',$new),$after->token_hash);
        $this->get(self::URL)->assertOk()->assertSee('已發送未簽')->assertSee('預覽')->assertDontSee('預覽簽名')->assertSee('沿用本筆紀錄')->assertDontSee('另開一輪');
        $this->get(self::URL.'/'.$original->id.'/download')->assertOk();$this->get(self::URL.'/'.$original->id.'/preview')->assertOk();
        $this->post(self::URL.'/'.$signed->id.'/send',['revision'=>$signed->revision])->assertConflict();Http::assertSentCount(2);
        $this->openLink($old)->assertNotFound();
        $this->withSession(['ppb_labor_grant'=>$grant])->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertNotFound();
        $this->travel(1)->minutes(); // Existing shared request throttle remains unchanged.
        $newer=$this->sendReport($after);self::assertSame(1,DB::table('ppb_labor_reports')->count());$this->openLink($new)->assertNotFound();
        Auth::guard('ppb')->logout();$this->openLink($newer)->assertOk();self::assertSame((int)$original->id,session('ppb_labor_grant.id'));
        $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertOk();
        $second=DB::table('ppb_labor_reports')->where('id',$original->id)->first();
        self::assertSame(1,DB::table('ppb_labor_reports')->count());self::assertNotNull($second->signed_at);
        self::assertNotSame($signed->signed_path,$second->signed_path);self::assertSame($before,$disk->get($signed->signed_path));
        $this->openLink($newer)->assertStatus(410);$this->staff();$this->get(self::URL.'/'.$original->id.'/download')->assertOk();
        $this->travel(1)->minutes();$this->sendReport($second);self::assertSame(1,DB::table('ppb_labor_reports')->count());Http::assertSentCount(4);
    }
    public function test_combined_send_refuses_legacy_same_month_duplicates_without_cleaning_either_row(): void
    {
        $this->setupLabor();$r=$this->createReport();$old=$this->sendReport($r);$this->openLink($old)->assertOk();
        $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertOk();
        $signed=DB::table('ppb_labor_reports')->where('id',$r->id)->first();
        \Illuminate\Support\Facades\Schema::table('ppb_labor_reports',fn($t)=>$t->dropUnique('ppb_labor_analyst_month_unique'));
        $duplicate=(array)$signed;unset($duplicate['id']);$duplicate['token_hash']=null;DB::table('ppb_labor_reports')->insert($duplicate);
        $before=DB::table('ppb_labor_reports')->orderBy('id')->get()->all();$salary=DB::table('ppb_salary_documents')->sole();
        $this->post(self::URL.'/'.$signed->id.'/send',['revision'=>$signed->revision])->assertConflict();
        self::assertEquals($before,DB::table('ppb_labor_reports')->orderBy('id')->get()->all());self::assertEquals($salary,DB::table('ppb_salary_documents')->sole());Http::assertSentCount(1);
    }
    public function test_failed_signed_resend_keeps_same_row_signed_and_preserves_pdf_without_a_valid_link(): void
    {
        $this->setupLabor();$r=$this->createReport();$old=$this->sendReport($r);$this->openLink($old)->assertOk();
        $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertOk();
        $signed=DB::table('ppb_labor_reports')->where('id',$r->id)->first();
        Http::swap((new \Illuminate\Http\Client\Factory)->preventStrayRequests()->fake(['*'=>Http::response([],400)]));
        $this->post(self::URL.'/'.$signed->id.'/send',['revision'=>$signed->revision])->assertRedirect(self::URL);
        $after=DB::table('ppb_labor_reports')->where('id',$r->id)->first();self::assertSame(1,DB::table('ppb_labor_reports')->count());
        self::assertNull($after->token_hash);self::assertNull($after->sent_at);self::assertSame($signed->signed_at,$after->signed_at);
        self::assertSame($signed->signed_sha256,hash('sha256',Storage::disk('labor_private')->get($after->signed_path)));
        $this->get(self::URL.'/'.$r->id.'/download')->assertOk();$this->openLink($old)->assertNotFound();
        Http::swap((new \Illuminate\Http\Client\Factory)->preventStrayRequests()->fake(['*'=>Http::response([],200)]));
        $new=$this->sendReport($after);$this->openLink($new)->assertOk();self::assertSame(1,DB::table('ppb_labor_reports')->count());
    }
    public function test_signed_resend_still_obeys_the_messaging_flag_without_an_actual_delivery(): void
    {
        $this->setupLabor();$r=$this->createReport();$old=$this->sendReport($r);$this->openLink($old)->assertOk();
        $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertOk();
        $signed=DB::table('ppb_labor_reports')->where('id',$r->id)->first();
        Http::swap((new \Illuminate\Http\Client\Factory)->preventStrayRequests()->fake());config(['ppb_line.messaging_send_enabled'=>false]);
        $this->post(self::URL.'/'.$signed->id.'/send',['revision'=>$signed->revision])->assertRedirect(self::URL);
        Http::assertNothingSent();$after=DB::table('ppb_labor_reports')->where('id',$r->id)->first();
        self::assertSame(1,DB::table('ppb_labor_reports')->count());self::assertSame($signed->signed_at,$after->signed_at);
        self::assertNull($after->sent_at);self::assertNull($after->token_hash);
        self::assertSame($signed->signed_sha256,hash('sha256',Storage::disk('labor_private')->get($after->signed_path)));
    }
    public function test_generating_again_after_signing_reuses_the_same_record_and_preserves_signature_files(): void
    {
        $this->setupLabor();$r=$this->createReport();$token=$this->sendReport($r);$this->openLink($token)->assertOk();
        $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>$this->strokes()])->assertOk();
        $signed=DB::table('ppb_labor_reports')->where('id',$r->id)->first();$disk=Storage::disk('labor_private');
        $pdf=$disk->get($signed->signed_path);$png=$disk->get($signed->signature_path);$files=array_merge($disk->allFiles('reports'),$disk->allFiles('signed'));
        $this->staff();$again=$this->createReport();
        self::assertSame($r->id,$again->id);self::assertEquals($signed,$again);self::assertSame(1,DB::table('ppb_labor_reports')->count());
        self::assertSame($pdf,$disk->get($again->signed_path));self::assertSame($png,$disk->get($again->signature_path));
        self::assertSame($files,array_merge($disk->allFiles('reports'),$disk->allFiles('signed')));
        $this->get(self::URL.'/'.$r->id.'/preview')->assertOk();$this->get(self::URL.'/'.$r->id.'/download')->assertOk();
        $this->travel(40)->days();$later=$this->createReport();self::assertNotSame($signed->id,$later->id);self::assertEquals($signed,DB::table('ppb_labor_reports')->where('id',$signed->id)->first());
        $month=\Carbon\CarbonImmutable::parse($signed->created_at,'UTC')->tz('Asia/Taipei')->format('Y-m');
        $page=$this->get(self::URL.'?signature_month='.$month)->assertOk()->assertSee('已簽名')->assertSee('元');
        self::assertSame(\Carbon\CarbonImmutable::parse($signed->created_at,'UTC')->tz('Asia/Taipei')->format('Y-m'),$page->viewData('month'));
        self::assertSame(1,$page->viewData('documents')->total());Http::assertSentCount(1);
    }

}
