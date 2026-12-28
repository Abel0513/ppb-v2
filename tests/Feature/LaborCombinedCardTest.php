<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborReports,SalaryDocuments};
use App\Services\Ppb\Line\LineBindings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Auth,DB,Http,Schema,Storage};
use Tests\Support\{LineAdminFixture,LaborBundleFixture};
use Tests\TestCase;

class LaborCombinedCardTest extends TestCase
{
    use LineAdminFixture,LaborBundleFixture;
    private const ADMIN='https://v2.csdatw.xyz/admin/labor-reports';
    private const HOST='https://v2.csdatw.xyz';
    private function setupCard(): object
    {
        $this->database();$this->staff();Storage::fake('labor_private');
        Schema::table('ppb_analysts',fn($t)=>$t->integer('sort_id')->nullable());
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();$this->bundleSchemaAndSalary();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 12:00:00','Asia/Taipei'));
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null,'user_type'=>0]);
        DB::table('ppb_analysts')->where('id',8)->update(['name'=>'子乃花','display_name'=>null,'user_type'=>1]);
        (require database_path('migrations/2026_12_29_000045_create_ppb_rating_month_completions.php'))->up();
        \App\Services\Ppb\Evaluation\RatingMonthCompletion::record(now('Asia/Taipei')->format('Y-m'), 71);
        config(['app.debug'=>false,'ppb_line.enabled'=>true,'ppb_line.webhook_enabled'=>true,'ppb_line.messaging_send_enabled'=>true,'ppb_line.messaging_api_token'=>'synthetic']);
        $this->contact();app(LineBindings::class)->bindTestForOwner(7,'U'.str_repeat('d',32));
        Http::preventStrayRequests();Http::fake(['https://api.line.me/v2/bot/message/push'=>Http::response([],200)]);
        $id=app(SalaryDocuments::class)->create(7,71);return app(SalaryDocuments::class)->row($id);
    }
    public function test_december_cards_require_january_completion_on_both_send_routes(): void
    {
        $this->setupCard();
        $this->travelTo(CarbonImmutable::parse('2027-01-05 12:00:00','Asia/Taipei'));
        $id=app(SalaryDocuments::class)->create(7,71,'2026-12');
        $salary=app(SalaryDocuments::class)->row($id);
        $report=DB::table('ppb_labor_reports')->where('salary_month','2026-12')->sole();
        $message='本月評級尚未更新（請先到分析師評級頁按「更新當月評級」），分析師報酬單暫不可發送';
        $this->postJson(self::ADMIN.'/salary/'.$id.'/send',['revision'=>$salary->revision])
            ->assertUnprocessable()->assertJsonPath('message',$message);
        $this->from(self::ADMIN)->post(self::ADMIN.'/'.$report->id.'/send',['revision'=>$report->revision])
            ->assertRedirect(self::ADMIN)->assertSessionHas('status',$message);
        $this->get(self::ADMIN)->assertOk()->assertSee('id="laborStatusDialog"',false)->assertSee($message);
        Http::assertNothingSent();
        $this->assertDatabaseHas('ppb_salary_documents',['id'=>$id,'revision'=>$salary->revision,'sent_at'=>null]);
        \App\Services\Ppb\Evaluation\RatingMonthCompletion::record('2027-01',71);
        $this->send($salary);
        Http::assertSentCount(1);
    }

    private function send(object $salary): array
    {
        $this->post(self::ADMIN.'/salary/'.$salary->id.'/send',['revision'=>$salary->revision])->assertRedirect();
        return $this->links();
    }
    private function links(): array
    {
        $body=Http::recorded()->last()[0]->data();self::assertCount(1,$body['messages']);$message=$body['messages'][0];
        self::assertSame('flex',$message['type']);self::assertSame('薪資明細通知',$message['altText']);
        $buttons=$message['contents']['footer']['contents'];self::assertSame('md',$message['contents']['footer']['spacing']);
        foreach($buttons as $button)self::assertArrayNotHasKey('height',$button);
        self::assertSame(['查看報酬單','查看勞報單','勞報簽名'],array_column(array_column($buttons,'action'),'label'));
        $tokens=[];
        foreach(['labor-salary','labor-report','labor-sign'] as $i=>$path) {
            self::assertSame('uri',$buttons[$i]['action']['type']);$url=$buttons[$i]['action']['uri'];
            self::assertSame(self::HOST.'/'.$path,explode('#',$url)[0]);self::assertNull(parse_url($url,PHP_URL_QUERY));
            $tokens[$path]=parse_url($url,PHP_URL_FRAGMENT);if($path==='labor-report'){self::assertMatchesRegularExpression('/^[A-Za-z0-9+\/=]+$/D',$tokens[$path]);self::assertLessThanOrEqual(1000,strlen($url));}else self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$tokens[$path]);
        }
        self::assertNotSame($tokens['labor-salary'],$tokens['labor-report']);self::assertNotSame($tokens['labor-sign'],$tokens['labor-report']);return $tokens;
    }
    private function viewOpen(string $token)
    {
        return $this->postJson(self::HOST.'/labor-report/open',['document_token'=>$token]);
    }
    private function signOpen(string $token)
    {
        return $this->postJson(self::HOST.'/labor-sign/open',['sign_token'=>$token]);
    }
    private function sign(?array $strokes=null): void
    {
        $this->postJson(self::HOST.'/labor-sign/submit',['strokes'=>$strokes??[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]])->assertOk();
    }
    public function test_one_flex_has_three_buttons_and_view_is_anonymous_private_readonly_and_does_not_consume_signing(): void
    {
        $salary=$this->setupCard();$links=$this->send($salary);Http::assertSentCount(1);
        $report=DB::table('ppb_labor_reports')->sole();$stored=DB::table('ppb_salary_documents')->sole();
        self::assertSame(hash('sha256',$links['labor-sign']),$report->token_hash);self::assertSame(hash('sha256',$links['labor-salary']),$stored->token_hash);
        Auth::guard('ppb')->logout();$this->get(self::HOST.'/labor-report')->assertOk()->assertSee('勞報單')->assertDontSee('元')->assertDontSee('正在確認文件連結')->assertHeader('X-Frame-Options','DENY');
        $this->get(self::HOST.'/labor-report/document')->assertNotFound();$this->viewOpen($links['labor-report'])->assertOk();
        self::assertNull(session('ppb_labor_grant'));
        $this->signOpen($links['labor-report'])->assertUnprocessable(); // Read token cannot sign.
        $this->viewOpen($links['labor-sign'])->assertNotFound(); // Sign token is not a salary read grant.
        $this->viewOpen($links['labor-report'])->assertOk();$this->signOpen($links['labor-sign'])->assertOk();$grant=session('ppb_labor_grant');
        foreach(range(1,2) as $_) {
            $r=$this->get(self::HOST.'/labor-report/document')->assertOk()->assertHeader('Content-Type','application/pdf')->assertHeader('Cache-Control','max-age=0, no-store, private')->assertHeader('X-Robots-Tag','noindex, nofollow, noarchive')->assertHeader('X-Frame-Options','SAMEORIGIN');
            self::assertSame(Storage::disk('labor_private')->path($report->blank_path),$r->baseResponse->getFile()->getPathname());
        }
        self::assertEquals($report,DB::table('ppb_labor_reports')->sole());self::assertSame($grant,session('ppb_labor_grant'));
        $this->sign();$signed=DB::table('ppb_labor_reports')->sole();self::assertNotNull($signed->signed_at);
        $r=$this->get(self::HOST.'/labor-report/document')->assertOk();self::assertSame(Storage::disk('labor_private')->path($signed->signed_path),$r->baseResponse->getFile()->getPathname());
        $this->signOpen($links['labor-sign'])->assertStatus(410);$this->viewOpen($links['labor-report'])->assertOk();Http::assertSentCount(1);
    }
    public function test_resend_invalidates_all_links_and_open_sessions_and_both_buttons_use_same_delivery(): void
    {
        $salary=$this->setupCard();$links=$this->send($salary);$report=DB::table('ppb_labor_reports')->sole();
        $this->postJson(self::HOST.'/labor-salary/open',['document_token'=>$links['labor-salary']])->assertOk();$this->viewOpen($links['labor-report'])->assertOk();$this->signOpen($links['labor-sign'])->assertOk();
        $this->post(self::ADMIN.'/'.$report->id.'/send',['revision'=>$report->revision])->assertRedirect();$new=$this->links();Http::assertSentCount(2);
        foreach($links as $path=>$token) {
            $field=$path==='labor-sign'?'sign_token':'document_token';$this->postJson(self::HOST.'/'.$path.'/open',[$field=>$token])->assertNotFound();
            $this->get(self::HOST.'/'.$path.'/document')->assertNotFound();self::assertNotSame($token,$new[$path]);
        }
        $this->post(self::ADMIN.'/'.$report->id.'/send',['revision'=>$report->revision])->assertConflict();Http::assertSentCount(2);
        $this->viewOpen($new['labor-report'])->assertOk();$this->signOpen($new['labor-sign'])->assertOk();self::assertSame(1,DB::table('ppb_labor_reports')->count());
    }
    public function test_signed_resend_reopens_only_after_delivery_keeps_old_view_then_replaces_signature(): void
    {
        $this->setupCard();
        (require database_path('migrations/2026_12_26_000036_create_ppb_analyst_labor_details.php'))->up();
        $this->postJson(self::HOST.'/admin/analysts/7/labor-details',['name'=>'元','phone'=>'0912345678','identity_number'=>'A123456789',
            'registered_address'=>'臺北市戶籍路一號','mailing_address'=>'臺北市通訊路二號','account'=>'銀行 分行 帳號 戶名','payment_method'=>'bank','nationality'=>'domestic'])->assertOk();
        app(SalaryDocuments::class)->generate(7,71);
        $salary=DB::table('ppb_salary_documents')->sole();$profile=DB::table('ppb_analyst_labor_details')->sole();$analyst=DB::table('ppb_analysts')->where('id',7)->first();
        $old=$this->send($salary);$this->signOpen($old['labor-sign'])->assertOk();$this->sign();
        $signed=DB::table('ppb_labor_reports')->sole();$disk=Storage::disk('labor_private');$pdf=$disk->get($signed->signed_path);$png=$disk->get($signed->signature_path);
        $links=$this->send(DB::table('ppb_salary_documents')->sole());$after=DB::table('ppb_labor_reports')->sole();
        self::assertNull($after->signed_at);
        foreach(['signed_path','signature_path','signed_sha256','signature_sha256','blank_path','template_sha256','settlement_json','created_at'] as $key)self::assertSame($signed->$key,$after->$key);
        self::assertSame($pdf,$disk->get($after->signed_path));self::assertSame($png,$disk->get($after->signature_path));
        $this->viewOpen($links['labor-report'])->assertOk();$r=$this->get(self::HOST.'/labor-report/document')->assertOk();
        self::assertSame($disk->path($after->blank_path),$r->baseResponse->getFile()->getPathname());
        foreach(['preview','download'] as $action)self::assertSame($disk->path($after->blank_path),$this->get(self::ADMIN.'/'.$signed->id.'/'.$action)->assertOk()->baseResponse->getFile()->getPathname());
        $this->signOpen($old['labor-sign'])->assertNotFound();$this->signOpen($links['labor-sign'])->assertOk();
        self::assertSame($disk->path($signed->blank_path),$this->get(self::HOST.'/labor-sign/document')->assertOk()->baseResponse->getFile()->getPathname());
        $this->travel(1)->minutes();
        $this->sign([[[40,220],[200,40],[380,220],[550,40],[740,220],[850,40]]]);
        $new=DB::table('ppb_labor_reports')->sole();self::assertNotNull($new->signed_at);self::assertNotSame($signed->signed_at,$new->signed_at);self::assertSame($signed->id,$new->id);
        foreach(['signed_path','signature_path','signed_sha256','signature_sha256'] as $key)self::assertNotSame($signed->$key,$new->$key);
        foreach(['blank_path','template_sha256','settlement_json','created_at','analyst_id'] as $key)self::assertSame($signed->$key,$new->$key);
        self::assertEquals($profile,DB::table('ppb_analyst_labor_details')->sole());self::assertEquals($analyst,DB::table('ppb_analysts')->where('id',7)->first());
        self::assertSame($salary->snapshot_json,DB::table('ppb_salary_documents')->value('snapshot_json'));
        self::assertSame($pdf,$disk->get($signed->signed_path));self::assertSame($png,$disk->get($signed->signature_path)); // Retained privately, no longer current.
        $r=$this->get(self::HOST.'/labor-report/document')->assertOk();self::assertSame($disk->path($new->signed_path),$r->baseResponse->getFile()->getPathname());
        foreach(['preview','download'] as $action)self::assertSame($disk->path($new->signed_path),$this->get(self::ADMIN.'/'.$new->id.'/'.$action)->assertOk()->baseResponse->getFile()->getPathname());
        $this->signOpen($links['labor-sign'])->assertStatus(410);self::assertSame(1,DB::table('ppb_labor_reports')->count());Http::assertSentCount(2);
    }
    public function test_failed_timed_out_and_replaced_claim_resends_never_clear_a_completed_signature(): void
    {
        $salary=$this->setupCard();$links=$this->send($salary);$this->signOpen($links['labor-sign'])->assertOk();$this->sign();
        $signed=DB::table('ppb_labor_reports')->sole();$disk=Storage::disk('labor_private');$bytes=$disk->get($signed->signed_path);
        foreach(['failed','timeout','report-claim','salary-claim'] as $mode) {
            // Reset only the fake fixture's interrupted claim between independent outcomes.
            foreach(['ppb_labor_reports','ppb_salary_documents'] as $table)DB::table($table)->update(['send_request_id'=>null,'send_started_at'=>null]);
            Http::swap((new \Illuminate\Http\Client\Factory)->preventStrayRequests()->fake(function()use($mode,$signed){
                self::assertSame(0,DB::transactionLevel());self::assertSame($signed->signed_at,DB::table('ppb_labor_reports')->value('signed_at'),'claim phase must not reopen');
                if($mode==='timeout')throw new \Illuminate\Http\Client\ConnectionException('synthetic timeout');
                if(str_ends_with($mode,'claim'))DB::table($mode==='report-claim'?'ppb_labor_reports':'ppb_salary_documents')->update(['send_request_id'=>'replacement-claim']);
                return Http::response([],$mode==='failed'?400:200);
            }));
            $salary=DB::table('ppb_salary_documents')->sole();
            $this->post(self::ADMIN.'/salary/'.$salary->id.'/send',['revision'=>$salary->revision])->assertRedirect()->assertSessionHas('status','未發送或發送未獲確認，請核對 LINE 設定及狀態。');
            $report=DB::table('ppb_labor_reports')->sole();self::assertSame($signed->signed_at,$report->signed_at);
            foreach(['signed_path','signature_path','signed_sha256','signature_sha256','blank_path','template_sha256','settlement_json'] as $key)self::assertSame($signed->$key,$report->$key);
            self::assertSame($bytes,$disk->get($report->signed_path));
            foreach(['ppb_salary_documents','ppb_labor_reports'] as $table){$row=DB::table($table)->sole();self::assertNull($row->token_hash);self::assertNull($row->sent_at);self::assertNull($row->expires_at);}
        }
    }
    public function test_missing_same_month_report_is_created_from_existing_salary_without_extra_message(): void
    {
        $salary=$this->setupCard();$oldSalary=(array)$salary;DB::table('ppb_labor_reports')->delete();
        $this->send($salary);$report=DB::table('ppb_labor_reports')->sole();self::assertSame($salary->salary_month,$report->salary_month);self::assertSame($salary->analyst_id,$report->analyst_id);
        $newSalary=(array)DB::table('ppb_salary_documents')->sole();foreach(['pdf_path','pdf_sha256','snapshot_json','created_at'] as $key)self::assertSame($oldSalary[$key],$newSalary[$key]);
        self::assertNotNull($report->sent_at);Http::assertSentCount(1);
    }
    public function test_batch_sends_only_one_three_button_message_per_analyst_and_no_pure_text(): void
    {
        $this->setupCard();DB::table('ppb_line_bindings')->where('analyst_id',8)->delete();$this->contact(2,'e');app(LineBindings::class)->bindTestForOwner(8,'U'.str_repeat('e',32));
        $this->post(self::ADMIN.'/salary/send-all',['confirmed'=>1])->assertRedirect()->assertSessionHas('status',fn($s)=>str_contains($s,'成功 2，未確認／失敗 0'));
        Http::assertSentCount(2);foreach(Http::recorded() as [$r]) {
            self::assertCount(1,$r->data()['messages']);self::assertSame('flex',$r->data()['messages'][0]['type']);self::assertCount(3,$r->data()['messages'][0]['contents']['footer']['contents']);
        }
        self::assertSame(2,DB::table('ppb_labor_reports')->whereNotNull('sent_at')->count());
    }
    public function test_http_is_outside_transactions_and_failed_or_unknown_response_does_not_publish_either_token(): void
    {
        $salary=$this->setupCard();
        foreach([false,true] as $throws) {
            Http::swap((new \Illuminate\Http\Client\Factory)->preventStrayRequests()->fake(function()use($throws){
                self::assertSame(0,DB::transactionLevel());if($throws)throw new \Illuminate\Http\Client\ConnectionException('synthetic');return Http::response([],400);
            }));
            $current=DB::table('ppb_salary_documents')->sole();
            $this->post(self::ADMIN.'/salary/'.$current->id.'/send',['revision'=>$current->revision])->assertRedirect();
            $s=DB::table('ppb_salary_documents')->sole();$r=DB::table('ppb_labor_reports')->sole();self::assertSame('unconfirmed',$s->send_status);
            foreach([$s,$r] as $row){self::assertNull($row->sent_at);self::assertNull($row->token_hash);self::assertNull($row->expires_at);self::assertNull($row->send_request_id);}
        }
    }
    public function test_view_rejects_expired_random_tampered_or_cross_analyst_grants_and_report_refresh(): void
    {
        $salary=$this->setupCard();$links=$this->send($salary);
        $this->viewOpen(str_repeat('0',64))->assertNotFound();$this->viewOpen($links['labor-report'].'x')->assertNotFound();$this->viewOpen($links['labor-report'])->assertOk();$grant=session('ppb_labor_view_grant');
        $this->withSession(['ppb_labor_view_grant'=>array_replace($grant,['report_id'=>999])])->get(self::HOST.'/labor-report/document')->assertNotFound();
        $this->withSession(['ppb_labor_view_grant'=>$grant]);
        $report=DB::table('ppb_labor_reports')->sole();DB::table('ppb_labor_reports')->where('id',$report->id)->update(['analyst_id'=>8]);
        $this->get(self::HOST.'/labor-report/document')->assertNotFound();DB::table('ppb_labor_reports')->where('id',$report->id)->update(['analyst_id'=>7]);
        $this->travel(8)->days();$this->viewOpen($links['labor-report'])->assertStatus(410);
        $this->travelBack();$this->travelTo(CarbonImmutable::parse('2026-12-27 12:00:00','Asia/Taipei'));
        app(LaborReports::class)->createWithDefaults(7,71,'2026-11',1); // Actual printed amount changes.
        $this->viewOpen($links['labor-report'])->assertNotFound();
        $this->withSession(['ppb_labor_view_grant'=>$grant])->get(self::HOST.'/labor-report/document')->assertNotFound();Http::assertSentCount(1);
    }
    public function test_new_view_routes_remain_secure_host_only_and_owner_send_permissions_are_unchanged(): void
    {
        $salary=$this->setupCard();$this->staff(owner:false);$this->post(self::ADMIN.'/salary/'.$salary->id.'/send',['revision'=>$salary->revision])->assertForbidden();
        $this->get('http://v2.csdatw.xyz/labor-report')->assertForbidden()->assertHeader('X-Robots-Tag','noindex, nofollow, noarchive');
        $this->get('https://unowned.invalid/labor-report')->assertForbidden();Http::assertNothingSent();
    }
    public function test_disabled_flag_and_lost_claim_never_publish_a_partial_card_grant(): void
    {
        $salary=$this->setupCard();config(['ppb_line.messaging_send_enabled'=>false]);
        $this->post(self::ADMIN.'/salary/'.$salary->id.'/send',['revision'=>$salary->revision])->assertRedirect();Http::assertNothingSent();
        foreach(['ppb_salary_documents','ppb_labor_reports'] as $table)self::assertNull(DB::table($table)->value('token_hash'));
        config(['ppb_line.messaging_send_enabled'=>true]);
        Http::swap((new \Illuminate\Http\Client\Factory)->preventStrayRequests()->fake(function(){
            self::assertSame(0,DB::transactionLevel());
            DB::table('ppb_labor_reports')->update(['send_request_id'=>'replacement-claim']);return Http::response([],200);
        }));
        $salary=DB::table('ppb_salary_documents')->sole();
        $this->post(self::ADMIN.'/salary/'.$salary->id.'/send',['revision'=>$salary->revision])->assertRedirect()->assertSessionHas('status','未發送或發送未獲確認，請核對 LINE 設定及狀態。');
        self::assertSame('unconfirmed',DB::table('ppb_salary_documents')->value('send_status'));
        foreach(['ppb_salary_documents','ppb_labor_reports'] as $table){self::assertNull(DB::table($table)->value('token_hash'));self::assertNull(DB::table($table)->value('sent_at'));}
        self::assertSame('replacement-claim',DB::table('ppb_labor_reports')->value('send_request_id'));Http::assertSentCount(1);
    }
    public function test_retained_report_button_sends_its_exact_historical_month_and_missing_salary_is_explicit(): void
    {
        $this->setupCard();
        \App\Services\Ppb\Evaluation\RatingMonthCompletion::record('2026-11', 71);
        $id=app(SalaryDocuments::class)->create(7,71,'2026-10');
        $report=DB::table('ppb_labor_reports')->where('salary_month','2026-10')->sole();
        $this->post(self::ADMIN.'/'.$report->id.'/send',['revision'=>$report->revision])->assertRedirect();$links=$this->links();
        $this->viewOpen($links['labor-report'])->assertOk();self::assertSame($report->id,session('ppb_labor_view_grant.report_id'));
        self::assertStringContainsString('10月份',Http::recorded()->last()[0]->data()['messages'][0]['contents']['body']['contents'][0]['text']);Http::assertSentCount(1);
        DB::table('ppb_salary_documents')->where('id',$id)->delete();
        $report=DB::table('ppb_labor_reports')->where('id',$report->id)->first();
        $this->post(self::ADMIN.'/'.$report->id.'/send',['revision'=>$report->revision])->assertStatus(422);Http::assertSentCount(1);
    }
}
