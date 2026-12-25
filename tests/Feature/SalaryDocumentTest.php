<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborPdf,SalaryDocuments,SalaryRewardCard,SalaryRewardData,SalaryRewardPdf,SalaryRewardTemplate};
use App\Services\Ppb\Line\{LineBindings,LinePolicy};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Auth,DB,Http,Log,Storage};
use Mockery;
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class SalaryDocumentTest extends TestCase
{
    use LineAdminFixture;
    private const ADMIN='https://v2.csdatw.xyz/admin/labor-reports';
    private function setupSalary(): void
    {
        $this->database();$this->staff();Storage::fake('labor_private');
        \Illuminate\Support\Facades\Schema::table('ppb_analysts',fn($t)=>$t->integer('sort_id')->nullable());
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();
        (require database_path('migrations/2026_12_25_000034_create_ppb_salary_documents.php'))->up();
        $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00','Asia/Taipei'));
        config(['app.debug'=>false,'ppb_line.enabled'=>true,'ppb_line.webhook_enabled'=>true,'ppb_line.messaging_send_enabled'=>true,'ppb_line.messaging_api_token'=>'synthetic']);
        $this->contact();app(LineBindings::class)->bindTestForOwner(7,'U'.str_repeat('d',32));
        DB::table('ppb_analysts')->where('id',7)->update(['line_id'=>'PRODUCTION_ID_UNTOUCHED']);
        Http::preventStrayRequests();Http::fake(['https://api.line.me/v2/bot/message/push'=>Http::response([],200)]);
        $data=Mockery::mock(SalaryRewardData::class)->makePartial();$data->shouldReceive('build')->andReturn($this->snapshot());$data->shouldReceive('notice')->andReturn($this->snapshot()['notice']);$this->app->instance(SalaryRewardData::class,$data);
    }
    private function snapshot(): array
    {
        $details=array_fill_keys(['short','long','video','absence'],['rows'=>[]]);
        $details['short']['rows']=[['gameNo'=>'G1','gameDate'=>'11/01','matchup'=>'League A@B','type'=>'三路盤','result'=>'勝','basePay'=>70,'targetPay'=>30]];
        $details['long']['rows']=[['gameNo'=>'G1','gameDate'=>'11/01','matchup'=>'League A@B','pay'=>400]];
        $details['video']['rows']=[['date'=>'11/22','week'=>'第三周','pay'=>400]];
        $details['absence']['rows']=[['date'=>'11/03','gameNo'=>'3','matchup'=>'League A@B','type'=>'遲到','deductAmount'=>-50]];
        return ['month'=>'2026-11','data'=>app(SalaryRewardTemplate::class)->data('Synthetic analyst','2026-11',$details),
            'notice'=>['score'=>72,'next_level_text'=>'S','change_text'=>'升級']];
    }
    private function createDocument(): object
    {
        $this->from(self::ADMIN)->post(self::ADMIN.'/salary',['analyst_id'=>7,'month'=>'2099-01'])->assertRedirect(self::ADMIN);
        return DB::table('ppb_salary_documents')->orderByDesc('id')->first();
    }
    private function sendDocument(object $r): string
    {
        $this->from(self::ADMIN)->post(self::ADMIN.'/salary/'.$r->id.'/send',['revision'=>$r->revision])->assertRedirect(self::ADMIN);
        $requests=Http::recorded();$request=$requests->last()[0];$body=$request->data();
        self::assertSame('U'.str_repeat('d',32),$body['to']);
        $message=$body['messages'][0];self::assertSame('flex',$message['type']);self::assertSame('薪資明細通知',$message['altText']);
        $url=$message['contents']['footer']['contents'][0]['action']['uri'];
        self::assertSame(1,preg_match('~^https://v2\.csdatw\.xyz/labor-salary#([a-f0-9]{64})$~',$url,$m));return $m[1];
    }
    public function test_generate_previous_month_pdf_private_history_preview_and_download_without_line(): void
    {
        $this->setupSalary();$r=$this->createDocument();
        self::assertSame('2026-11',$r->salary_month);self::assertSame('Synthetic_analyst-11月份-勞務報酬.pdf',$r->filename);
        self::assertSame('private',Storage::disk('labor_private')->getVisibility($r->pdf_path));
        self::assertStringStartsWith('%PDF-',Storage::disk('labor_private')->get($r->pdf_path));
        $page=$this->get(self::ADMIN)->assertOk()->assertSee('產生上月勞務報酬單')->assertSee('預覽')->assertSee('產生簽名用空白勞報');
        $dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());$x=new \DOMXPath($dom);
        self::assertSame(3,$x->query('//section[@aria-labelledby="laborSalaryTitle"]//tbody//*[self::a or self::button][@class="link"]')->length);
        self::assertSame(0,$x->query('//section[@aria-labelledby="laborSalaryTitle"]//tbody//button[contains(@class,"action")]')->length);
        self::assertSame(2,$x->query('//div[contains(@class,"labor-batch-actions")]//button[contains(@class,"action")]')->length);
        $this->get(self::ADMIN.'/salary/'.$r->id.'/preview')->assertOk()->assertHeader('X-Frame-Options','SAMEORIGIN')->assertHeader('Content-Type','application/pdf');
        $this->get(self::ADMIN.'/salary/'.$r->id.'/download')->assertOk()->assertHeader('Content-Type','application/pdf');
        $next=$this->createDocument();self::assertNotSame($r->pdf_path,$next->pdf_path);self::assertSame(2,DB::table('ppb_salary_documents')->count());
        self::assertSame(0,DB::table('ppb_labor_reports')->count());Http::assertNothingSent();
        $this->post(self::ADMIN,['analyst_id'=>7])->assertRedirect();self::assertSame(1,DB::table('ppb_labor_reports')->count());
    }
    public function test_card_link_is_hash_only_expiring_session_authorized_readonly_and_rotation_invalidates_old(): void
    {
        $this->setupSalary();$r=$this->createDocument();$token=$this->sendDocument($r);
        $stored=DB::table('ppb_salary_documents')->first();self::assertSame(hash('sha256',$token),$stored->token_hash);
        self::assertStringNotContainsString($token,json_encode($stored));
        self::assertSame('sent',$stored->send_status);self::assertSame('PRODUCTION_ID_UNTOUCHED',DB::table('ppb_analysts')->where('id',7)->value('line_id'));
        Auth::guard('ppb')->logout();
        $this->get('https://v2.csdatw.xyz/labor-salary')->assertOk()->assertDontSee('Synthetic analyst')->assertDontSee('salaryLinkPreview',false)->assertDontSee('laborPdfDialog',false)->assertDontSee('data-labor-preview',false)->assertDontSee('正在確認文件連結')->assertSee('id="salaryLinkError" hidden',false);
        $this->get('https://v2.csdatw.xyz/labor-salary/document')->assertNotFound();
        $this->postJson('https://v2.csdatw.xyz/labor-salary/open',['document_token'=>$token])->assertOk();
        $document=$this->get('https://v2.csdatw.xyz/labor-salary/document')->assertOk()->assertHeader('X-Frame-Options','SAMEORIGIN')->assertHeader('X-Robots-Tag','noindex, nofollow, noarchive');
        self::assertStringStartsWith('inline;',$document->headers->get('Content-Disposition'));
        $this->staff();$new=$this->sendDocument($stored);self::assertNotSame($token,$new);
        $this->get('https://v2.csdatw.xyz/labor-salary/document')->assertNotFound();
        $this->postJson('https://v2.csdatw.xyz/labor-salary/open',['document_token'=>$token])->assertNotFound();
        $this->postJson('https://v2.csdatw.xyz/labor-salary/open',['document_token'=>$new])->assertOk();
        $this->travel(8)->days();$this->get('https://v2.csdatw.xyz/labor-salary/document')->assertStatus(410);
        Http::assertSentCount(2);
    }
    public function test_nonowners_and_guessed_tokens_cannot_access_or_send_and_hash_corruption_blocks_preview(): void
    {
        $this->setupSalary();$r=$this->createDocument();
        foreach([true,false] as $manage){$this->staff(manage:$manage,owner:false);
            $this->post(self::ADMIN.'/salary',['analyst_id'=>7])->assertForbidden();
            $this->post(self::ADMIN.'/salary/'.$r->id.'/send',['revision'=>1])->assertForbidden();
            $this->post(self::ADMIN.'/salary/create-all',['confirmed'=>1])->assertForbidden();
            $this->post(self::ADMIN.'/salary/send-all',['confirmed'=>1])->assertForbidden();
            $this->get(self::ADMIN.'/salary/'.$r->id.'/preview')->assertForbidden();
            $this->get(self::ADMIN.'/salary/'.$r->id.'/download')->assertForbidden();
        }
        $this->postJson('https://v2.csdatw.xyz/labor-salary/open',['document_token'=>str_repeat('f',64)])->assertNotFound();
        $this->postJson('https://v2.csdatw.xyz/labor-salary/open',['document_token'=>'bad'])->assertUnprocessable();
        $this->staff();Storage::disk('labor_private')->put($r->pdf_path,'changed');
        $this->get(self::ADMIN.'/salary/'.$r->id.'/preview')->assertStatus(503);Http::assertNothingSent();
    }
    public function test_line_flags_and_test_channel_pin_are_preserved_and_private_error_body_not_logged(): void
    {
        $this->setupSalary();$r=$this->createDocument();
        foreach(['enabled','webhook_enabled','messaging_send_enabled'] as $flag){
            config(['ppb_line.'.$flag=>false]);
            try{app(SalaryDocuments::class)->send((int)$r->id,(int)DB::table('ppb_salary_documents')->value('revision'));}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){self::assertSame(422,$e->getStatusCode());}
            Http::assertNothingSent();self::assertNull(DB::table('ppb_salary_documents')->value('token_hash'));config(['ppb_line.'.$flag=>true]);
        }
        config(['ppb_line.messaging_channel_id'=>config('ppb_line.production_messaging_channel_id')]);
        self::assertFalse(app(\App\Services\Ppb\Line\LineMessaging::class)->pushPrivateFlex('synthetic',['type'=>'flex']));Http::assertNothingSent();
        config(['ppb_line.messaging_channel_id'=>'102']);
        Log::spy();Http::swap((new \Illuminate\Http\Client\Factory)->preventStrayRequests()->fake(['*'=>Http::response('PRIVATE_RESPONSE_BODY',400)]));
        app(SalaryDocuments::class)->send((int)$r->id,(int)DB::table('ppb_salary_documents')->value('revision'));
        self::assertNull(DB::table('ppb_salary_documents')->value('token_hash'));
        Log::shouldHaveReceived('error')->withArgs(fn($message,$ctx)=>!str_contains(json_encode($ctx),'PRIVATE_RESPONSE_BODY'));
    }
    public function test_previous_month_is_calendar_based_in_taipei_including_year_and_march_boundaries(): void
    {
        foreach(['2026-12-31 12:00:00'=>'2026-11','2027-01-01 00:00:00'=>'2026-12','2027-03-31 12:00:00'=>'2027-02'] as $now=>$expected){
            $this->travelTo(CarbonImmutable::parse($now,'Asia/Taipei'));self::assertSame($expected,(new SalaryRewardData)->previousMonth());
        }
    }
    public function test_card_copy_and_template_sections_money_escaping_match_source(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00','Asia/Taipei'));
        $snapshot=$this->snapshot();$html=app(SalaryRewardTemplate::class)->render($snapshot['data']);
        foreach(['一、短文分析','二、長文分析','三、影音費','四、遲到 / 曠職','五、總合計','850','-50','font-size: 11px','width: 48%'] as $text)self::assertStringContainsString($text,$html);
        $snapshot['data']['analyst_name']='<script>x</script>';self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;',app(SalaryRewardTemplate::class)->render($snapshot['data']));
        $card=app(SalaryRewardCard::class)->message('Synthetic','2026-11',$snapshot['notice'],'https://v2.csdatw.xyz/labor-salary#synthetic');
        self::assertSame('📄 Synthetic-11月份分析費用',$card['contents']['body']['contents'][0]['text']);
        $text=$card['contents']['body']['contents'][3]['text'];
        self::assertSame("各位夥伴您好：\n本月薪資明細已發送，請您確認。\n\n本月(2026年11月)CSDA分析師評鑑分數為：72分\n12月份將 升級 為 S級\n\n若對內容有任何疑問或需要更正、釋疑的地方，請於 12 月 30 日（含當日）前提出。\n逾期恕不再受理，感謝您的配合。\n\n— 中華民國運動彩券發展協會 敬上",$text);
    }
    public function test_salary_link_javascript_runs_and_invalid_tokens_are_not_flashed(): void
    {
        $this->setupSalary();
        $process=proc_open(['node',base_path('tests/Support/salary-document-ui-test.cjs')],[1=>['pipe','w'],2=>['pipe','w']],$pipes,base_path());
        self::assertIsResource($process);$output=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        self::assertSame(0,proc_close($process),$output);
        $this->from('https://v2.csdatw.xyz/labor-salary')->post('https://v2.csdatw.xyz/labor-salary/open',['document_token'=>'private-invalid-token'])->assertRedirect();
        self::assertArrayNotHasKey('document_token',session()->getOldInput());
        $this->app->detectEnvironment(fn()=>'production');
        try{$this->postJson('https://v2.csdatw.xyz/labor-salary/open',['document_token'=>str_repeat('a',64)])->assertStatus(419);}
        finally{$this->app->detectEnvironment(fn()=>'testing');}
        Http::assertNothingSent();
    }
    public function test_batch_operations_require_confirmation_and_each_failure_does_not_stop_the_next(): void
    {
        $this->setupSalary();
        $this->postJson(self::ADMIN.'/salary/create-all')->assertUnprocessable();
        $this->postJson(self::ADMIN.'/salary/send-all')->assertUnprocessable();
        $this->travel(1)->minutes();
        DB::table('ppb_analysts')->whereIn('id',[7,8])->update(['user_type'=>0]);
        $seen=[];$fake=Mockery::mock(SalaryDocuments::class);$fake->shouldReceive('create')->andReturnUsing(function($id)use(&$seen){$seen[]=$id;if(count($seen)===1)throw new \RuntimeException('private error');return 1;});
        $this->app->instance(SalaryDocuments::class,$fake);
        $this->from(self::ADMIN)->post(self::ADMIN.'/salary/create-all',['confirmed'=>1])->assertRedirect(self::ADMIN)->assertSessionHas('status');
        self::assertSame([7,8],$seen);Http::assertNothingSent();
    }
    public function test_migration_down_is_empty_only_and_failed_or_busy_sends_never_expose_a_link(): void
    {
        $this->setupSalary();$migration=require database_path('migrations/2026_12_25_000034_create_ppb_salary_documents.php');
        $migration->down();$migration->up();$r=$this->createDocument();
        DB::table('ppb_salary_documents')->where('id',$r->id)->update(['send_started_at'=>now(),'send_request_id'=>'synthetic','send_status'=>'processing']);
        $this->post(self::ADMIN.'/salary/'.$r->id.'/send',['revision'=>1])->assertConflict();Http::assertNothingSent();
        $this->travel(3)->minutes();$token=$this->sendDocument($r);self::assertNotEmpty($token);
        $this->post(self::ADMIN.'/salary/'.$r->id.'/send',['revision'=>1])->assertConflict();Http::assertSentCount(1);
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('PPB_SALARY_REQUIRES_PRIVATE_BACKUP_BEFORE_ROLLBACK');$migration->down();
    }

    public function test_old_month_document_remains_readable_but_cannot_be_sent_as_current_previous_month(): void
    {
        $this->setupSalary();$r=$this->createDocument();
        $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00:00','Asia/Taipei'));
        $this->post(self::ADMIN.'/salary/'.$r->id.'/send',['revision'=>1])->assertStatus(422);
        $this->get(self::ADMIN.'/salary/'.$r->id.'/preview')->assertOk();Http::assertNothingSent();
    }

    public function test_notice_recomputes_at_send_time_without_rewriting_the_generated_pdf(): void
    {
        $this->setupSalary();$r=$this->createDocument();$sha=$r->pdf_sha256;
        $data=Mockery::mock(SalaryRewardData::class)->makePartial();
        $data->shouldReceive('notice')->once()->with(7,'2026-11')->andReturn(['score'=>80,'next_level_text'=>'S','change_text'=>'維持']);
        $this->app->instance(SalaryRewardData::class,$data);$this->sendDocument($r);
        $body=Http::recorded()->last()[0]->data();
        self::assertStringContainsString('80分',$body['messages'][0]['contents']['body']['contents'][3]['text']);
        self::assertSame($sha,DB::table('ppb_salary_documents')->value('pdf_sha256'));
        self::assertSame($sha,hash('sha256',Storage::disk('labor_private')->get($r->pdf_path)));
    }

    public function test_card_deadline_counts_three_weekdays_after_the_taipei_send_date(): void
    {
        foreach ([
            '2026-12-21 12:00:00+08:00'=>'12 月 24 日', // Monday; sending day excluded.
            '2026-12-23 12:00:00+08:00'=>'12 月 28 日',
            '2026-12-24 12:00:00+08:00'=>'12 月 29 日',
            '2026-12-25 12:00:00+08:00'=>'12 月 30 日',
            '2026-12-26 12:00:00+08:00'=>'12 月 30 日',
            '2026-12-27 12:00:00+08:00'=>'12 月 30 日',
            '2026-12-31 12:00:00+08:00'=>'01 月 05 日', // No holiday calendar.
            '2026-12-24 16:01:00+00:00'=>'12 月 30 日', // Friday in Taipei.
        ] as $now=>$date) {
            $this->travelTo(CarbonImmutable::parse($now));
            $card=app(SalaryRewardCard::class)->message('Synthetic','2026-11',$this->snapshot()['notice'],'https://example.invalid/document');
            self::assertStringContainsString('請於 '.$date.'（含當日）前提出。',$card['contents']['body']['contents'][3]['text']);
        }
    }
    public function test_salary_resend_recomputes_deadline_without_changing_the_pdf(): void
    {
        $this->setupSalary();$r=$this->createDocument();$this->sendDocument($r);
        self::assertStringContainsString('12 月 30 日（含當日）',Http::recorded()->last()[0]->data()['messages'][0]['contents']['body']['contents'][3]['text']);
        $this->travelTo(CarbonImmutable::parse('2026-12-28 12:00:00','Asia/Taipei'));
        $this->sendDocument(DB::table('ppb_salary_documents')->where('id',$r->id)->first());
        self::assertStringContainsString('12 月 31 日（含當日）',Http::recorded()->last()[0]->data()['messages'][0]['contents']['body']['contents'][3]['text']);
        self::assertSame($r->pdf_sha256,DB::table('ppb_salary_documents')->value('pdf_sha256'));
        self::assertSame(1,DB::table('ppb_salary_documents')->count());Http::assertSentCount(2);
    }

    public function test_filename_sanitizer_is_the_literal_source_rule_and_keeps_a_zero_name(): void
    {
        $template=app(SalaryRewardTemplate::class);
        foreach(['0'=>'0',''=>'salary',' A B '=>'A_B','A/B'=>'A-B'] as $name=>$expected)
            self::assertSame($expected,$template->safeFileName((string)$name));
    }

}
