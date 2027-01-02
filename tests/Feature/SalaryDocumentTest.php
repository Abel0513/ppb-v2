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
    use \Tests\Support\SignerFixture;
    use LineAdminFixture;
    private const ADMIN='https://v2.csdatw.xyz/admin/labor-reports';
    private function setupSalary(): void
    {
        $this->database();$this->staff();Storage::fake('labor_private');
        \Illuminate\Support\Facades\Schema::table('ppb_analysts',fn($t)=>$t->integer('sort_id')->nullable());
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();
        (require database_path('migrations/2026_12_25_000034_create_ppb_salary_documents.php'))->up();
        (require database_path('migrations/2026_12_27_000037_add_labor_report_salary_month.php'))->up();
        $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00','Asia/Taipei'));
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null]);
        DB::table('ppb_analysts')->where('id',8)->update(['name'=>'子乃花','display_name'=>null]);
        (require database_path('migrations/2026_12_29_000045_create_ppb_rating_month_completions.php'))->up();
        \App\Services\Ppb\Evaluation\RatingMonthCompletion::record(now('Asia/Taipei')->format('Y-m'), 71);
        config(['app.debug'=>false,'ppb_line.enabled'=>true,'ppb_line.webhook_enabled'=>true,'ppb_line.messaging_send_enabled'=>true,'ppb_line.messaging_api_token'=>'synthetic']);
        $this->contact();app(LineBindings::class)->bindTestForOwner(7,'U'.str_repeat('d',32));
        DB::table('ppb_analysts')->where('id',7)->update(['line_id'=>'PRODUCTION_ID_UNTOUCHED']);
        Http::preventStrayRequests();Http::fake(['https://api.line.me/v2/bot/message/push'=>Http::response([],200)]);
        $data=Mockery::mock(SalaryRewardData::class)->makePartial();
        $data->shouldReceive('build')->andReturnUsing(function($id,$month=null){
            $snapshot=$this->snapshot();$snapshot['month']=$month??(new SalaryRewardData)->previousMonth();
            $snapshot['data']['analyst_name']=DB::table('ppb_analysts')->where('id',$id)->value('name');
            $snapshot['data']['salary_month']=CarbonImmutable::createFromFormat('!Y-m',$snapshot['month'])->format('n月份');
            return $snapshot;
        });
        $data->shouldReceive('notice')->andReturn($this->snapshot()['notice']);$this->app->instance(SalaryRewardData::class,$data);
    }
    private function snapshot(): array
    {
        $details=array_fill_keys(['short','long','video','absence'],['rows'=>[]]);
        $details['short']['rows']=[['gameNo'=>'G1','gameDate'=>'11/01','matchup'=>'League A@B','type'=>'三路盤','result'=>'勝','basePay'=>70,'targetPay'=>30]];
        $details['long']['rows']=[['gameNo'=>'G1','gameDate'=>'11/01','matchup'=>'League A@B','pay'=>400]];
        $details['video']['rows']=[['date'=>'11/22','week'=>'第三周','pay'=>400]];
        $details['absence']['rows']=[['date'=>'11/03','gameNo'=>'3','matchup'=>'League A@B','type'=>'遲到','deductAmount'=>-50]];
        return ['month'=>'2026-11','data'=>app(SalaryRewardTemplate::class)->data('元','2026-11',$details),
            'notice'=>['score'=>72,'next_level_text'=>'S','change_text'=>'升級']];
    }
    private function createDocument(): object
    {
        $this->from(self::ADMIN)->post(self::ADMIN.'/salary',['analyst_id'=>7,'month'=>'2099-01'])->assertRedirect(self::ADMIN);
        return DB::table('ppb_salary_documents')->orderByDesc('id')->first();
    }
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_monthly_card_reuses_access_and_keeps_the_signed_analyst_document(bool $legacy): void
    {
        $this->setupSalary();
        (require database_path('migrations/2026_12_27_000039_create_ppb_labor_signature_events.php'))->up();
        (require database_path('migrations/2026_12_29_000044_create_payroll_months.php'))->up();
        $this->createDocument();
        $send=function () {
            $salary=DB::table('ppb_salary_documents')->sole();
            $this->from(self::ADMIN)->post(self::ADMIN.'/salary/'.$salary->id.'/send',['revision'=>$salary->revision])->assertRedirect(self::ADMIN);
            return array_column(array_column(Http::recorded()->last()[0]->data()['messages'][0]['contents']['footer']['contents'],'action'),'uri');
        };
        $actions=$send();
        [$token,$kind]=explode('.',parse_url($actions[0],PHP_URL_FRAGMENT));
        self::assertSame('reward',$kind);
        self::assertSame(array_map(fn($k)=>'https://v2.csdatw.xyz/labor-report/staff#'.$token.'.'.$k,['reward','labor','sign']),$actions);
        $open='https://v2.csdatw.xyz/labor-report/staff/open';
        $urls=$this->postJson($open,compact('token'))->assertOk()->json('urls');
        $this->get($urls['reward'])->assertOk()->assertHeader('content-type','application/pdf');
        (require database_path('migrations/2026_12_26_000036_create_ppb_analyst_labor_details.php'))->up();
        $page=$this->get($urls['sign'])->assertOk()->assertSee('填寫勞報資料')->assertSee('需要先完成勞報資料');
        preg_match('/data-submit="([^"]+)"/',$page->getContent(),$m);
        $pen=['strokes'=>[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]];
        self::assertStringContainsString('身分證圖片反面', $this->postJson($m[1],$pen)->assertUnprocessable()->json('message'));
        $profile = dirname($urls['sign']).'/profile';
        $other = dirname($profile,2).'/m999/profile';
        $data = $this->getJson($profile)->assertOk()->assertJsonPath('details.name','元')->json();
        $fields = $this->signerDetails('元') + ['revision'=>$data['revision'], 'analyst_id'=>8];
        $this->getJson($other)->assertForbidden();
        $this->postJson($other,$fields)->assertForbidden();
        $this->getJson("$other/front")->assertForbidden();
        $before=DB::table('ppb_labor_reports')->sole();
        if ($legacy) {
            DB::table('ppb_labor_reports')->where('id', $before->id)->update(['settlement_json'=>null]);
        }
        $this->postJson($profile,['payment_method'=>'bank']+$fields)->assertOk()
            ->assertJsonPath('missing',['帳戶','身分證圖片正面','身分證圖片反面']);
        $this->postJson($profile,$fields)->assertConflict();
        $fields['revision']=$this->getJson($profile)->json('revision');
        foreach (['front','back'] as $side) {
            $this->postJson("$profile/$side",[$side=>\Illuminate\Http\UploadedFile::fake()->image('example.jpg',250,157)])->assertOk();
            $this->get("$profile/$side")->assertOk()->assertHeader('Cache-Control','max-age=0, no-store, private');
        }
        $submit=$this->postJson($profile,$fields)->assertOk()->assertJsonPath('missing',[])->json('submit');
        $this->assertDatabaseMissing('ppb_analyst_labor_details',['analyst_id'=>8]);
        $admin='https://v2.csdatw.xyz/admin/analysts/7/labor-details';
        $this->getJson($admin)->assertJsonPath('details.phone',$fields['phone'])->assertJsonPath('front_uploaded',true);
        $after=DB::table('ppb_labor_reports')->sole();
        self::assertNotSame($before->template_sha256,$after->template_sha256);
        self::assertSame(json_decode($before->settlement_json,true)['pages'],json_decode($after->settlement_json,true)['pages']);
        $this->postJson($m[1],$pen)->assertConflict();
        $this->postJson($submit,$pen)->assertOk();
        $signed=DB::table('ppb_labor_reports')->sole();
        $this->postJson($profile,$fields)->assertConflict();
        $this->get("$profile/front")->assertConflict();
        $this->postJson($admin,$this->signerDetails('更新姓名'))->assertOk();
        self::assertEquals($signed,DB::table('ppb_labor_reports')->sole());
        self::assertSame($actions,$send());
        $this->get($urls['sign'])->assertOk()->assertSee('已完成簽名')->assertDontSee('laborCanvas');
        $this->get($urls['labor'])->assertOk()->assertHeader('content-type','application/pdf');
        $this->assertDatabaseCount('ppb_labor_signature_events',1);
    }

    public function test_analyst_salary_only_card_gains_labor_on_regeneration_without_changing_url(): void
    {
        $this->setupSalary();
        (require database_path('migrations/2026_12_29_000044_create_payroll_months.php'))->up();
        $normal=app(SalaryRewardData::class);
        $small=$this->snapshot();
        $details=array_fill_keys(['short','long','video','absence'],['rows'=>[]]);
        $details['video']['rows']=[['date'=>'11/22','week'=>'第三周','pay'=>400]];
        $small['data']=app(SalaryRewardTemplate::class)->data('元','2026-11',$details);
        $mock=Mockery::mock(SalaryRewardData::class)->makePartial();
        $mock->shouldReceive('build')->andReturn($small);
        $mock->shouldReceive('notice')->andReturn($small['notice']);
        $this->app->instance(SalaryRewardData::class,$mock);
        $salary=$this->createDocument();
        $this->assertDatabaseCount('ppb_labor_reports',0);
        $this->get(self::ADMIN)->assertSee('不需簽名')->assertDontSee('data-document="labor"',false);
        $this->from(self::ADMIN)->post(self::ADMIN.'/salary/'.$salary->id.'/send',['revision'=>$salary->revision])->assertRedirect(self::ADMIN);
        $actions=Http::recorded()->last()[0]->data()['messages'][0]['contents']['footer']['contents'];
        self::assertCount(1,$actions);
        [$token]=explode('.',parse_url($actions[0]['action']['uri'],PHP_URL_FRAGMENT));
        $open='https://v2.csdatw.xyz/labor-report/staff/open';
        $reply=$this->postJson($open,compact('token'))->assertOk();
        self::assertSame(['reward'],array_keys($reply->json('urls')));
        $this->app->instance(SalaryRewardData::class,$normal);
        $this->createDocument();
        self::assertSame(['reward','labor','sign'],array_keys($this->postJson($open,compact('token'))->assertOk()->json('urls')));
        $this->assertDatabaseCount('ppb_labor_reports',1);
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
    public function test_generate_previous_month_pdf_private_refresh_preview_and_download_without_line(): void
    {
        $this->setupSalary();$r=$this->createDocument();
        self::assertSame('2026-11',$r->salary_month);self::assertSame('元-11月份-勞務報酬.pdf',$r->filename);
        self::assertSame('private',Storage::disk('labor_private')->getVisibility($r->pdf_path));
        self::assertStringStartsWith('%PDF-',Storage::disk('labor_private')->get($r->pdf_path));
        $page=$this->get(self::ADMIN)->assertOk()->assertSee('產生上月勞務報酬單')->assertSee('預覽')->assertDontSee('產生簽名用空白勞報');
        $dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());$x=new \DOMXPath($dom);
        self::assertSame(5,$x->query('//section[@aria-labelledby="laborDocumentsTitle"]//tbody//*[self::a or self::button][@class="link"]')->length);
        self::assertSame(0,$x->query('//section[@aria-labelledby="laborDocumentsTitle"]//tbody//button[contains(@class,"action")]')->length);
        self::assertSame(2,$x->query('//div[contains(@class,"labor-batch-actions")]//button[contains(@class,"action")]')->length);
        $this->get(self::ADMIN.'/salary/'.$r->id.'/preview')->assertOk()->assertHeader('X-Frame-Options','SAMEORIGIN')->assertHeader('Content-Type','application/pdf');
        $this->get(self::ADMIN.'/salary/'.$r->id.'/download')->assertOk()->assertHeader('Content-Type','application/pdf');
        $next=$this->createDocument();self::assertSame($r->id,$next->id);self::assertSame($r->pdf_path,$next->pdf_path);self::assertSame(1,DB::table('ppb_salary_documents')->count());
        self::assertSame(1,DB::table('ppb_labor_reports')->count());Http::assertNothingSent();
        $this->post(self::ADMIN,['analyst_id'=>7])->assertRedirect();self::assertSame(1,DB::table('ppb_labor_reports')->count());
    }
    public function test_card_link_is_hash_only_expiring_session_authorized_readonly_and_rotation_invalidates_old(): void
    {
        $this->setupSalary();$r=$this->createDocument();$token=$this->sendDocument($r);
        $stored=DB::table('ppb_salary_documents')->first();self::assertSame(hash('sha256',$token),$stored->token_hash);
        self::assertStringNotContainsString($token,json_encode($stored));
        self::assertSame('sent',$stored->send_status);self::assertSame('PRODUCTION_ID_UNTOUCHED',DB::table('ppb_analysts')->where('id',7)->value('line_id'));
        Auth::guard('ppb')->logout();
        $this->get('https://v2.csdatw.xyz/labor-salary')->assertOk()->assertDontSee('元')->assertDontSee('salaryLinkPreview',false)->assertDontSee('laborPdfDialog',false)->assertDontSee('data-labor-preview',false)->assertDontSee('正在確認文件連結')->assertSee('id="salaryLinkError" hidden',false);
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
        $card=app(SalaryRewardCard::class)->message('元','2026-11',$snapshot['notice'],'https://v2.csdatw.xyz/labor-salary#synthetic','https://v2.csdatw.xyz/labor-report#synthetic','https://v2.csdatw.xyz/labor-sign#synthetic-sign');
        self::assertSame('📄 元-11月份分析費用',$card['contents']['body']['contents'][0]['text']);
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
        $seen=[];$fake=Mockery::mock(SalaryDocuments::class);$fake->shouldReceive('generate')->andReturnUsing(function($id)use(&$seen){$seen[]=$id;if(count($seen)===1)throw new \RuntimeException('private error');return ['id'=>1,'report'=>['created'=>true,'updated'=>false,'link_invalidated'=>false,'missing'=>[]]];});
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
            $card=app(SalaryRewardCard::class)->message('元','2026-11',$this->snapshot()['notice'],'https://example.invalid/document','https://example.invalid/view','https://example.invalid/sign');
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

    public function test_unsent_regeneration_updates_the_same_id_snapshot_and_pdf_without_losing_creation_metadata(): void
    {
        $this->setupSalary();$r=$this->createDocument();$old=Storage::disk('labor_private')->get($r->pdf_path);
        $snapshot=$this->snapshot();$snapshot['data']['sections'][0]['rows'][0]['base_fee']=777;
        $data=Mockery::mock(SalaryRewardData::class)->makePartial();$data->shouldReceive('build')->once()->with(7,'2026-11')->andReturn($snapshot);$this->app->instance(SalaryRewardData::class,$data);
        $this->travel(1)->minutes();$after=$this->createDocument();
        self::assertSame($r->id,$after->id);self::assertSame(1,DB::table('ppb_salary_documents')->count());
        self::assertSame($r->created_at,$after->created_at);self::assertSame($r->created_by_account_id,$after->created_by_account_id);
        self::assertSame((int)$r->revision+1,(int)$after->revision);self::assertNotSame($r->pdf_sha256,$after->pdf_sha256);
        self::assertSame(777,json_decode($after->snapshot_json,true)['data']['sections'][0]['rows'][0]['base_fee']);
        self::assertSame($old,Storage::disk('labor_private')->get($r->pdf_path));Http::assertNothingSent();
    }
    public function test_signed_pair_and_its_existing_link_survive_single_and_batch_generation(): void
    {
        $this->setupSalary();$r=$this->createDocument();$token=$this->sendDocument($r);
        DB::table('ppb_labor_reports')->where('analyst_id',7)->update(['signed_at'=>now()]);
        $before=DB::table('ppb_salary_documents')->where('id',$r->id)->first();$files=Storage::disk('labor_private')->allFiles('salary');
        $this->postJson('https://v2.csdatw.xyz/labor-salary/open',['document_token'=>$token])->assertOk();
        DB::table('ppb_analysts')->where('id',8)->update(['user_type'=>3]);
        $data=Mockery::mock(SalaryRewardData::class)->makePartial();$data->shouldNotReceive('build');$this->app->instance(SalaryRewardData::class,$data);
        $this->createDocument();$this->from(self::ADMIN)->post(self::ADMIN.'/salary/create-all',['confirmed'=>1])->assertRedirect(self::ADMIN);
        self::assertEquals($before,DB::table('ppb_salary_documents')->where('id',$r->id)->first());
        self::assertSame(1,DB::table('ppb_salary_documents')->count());self::assertSame($files,Storage::disk('labor_private')->allFiles('salary'));
        $this->get('https://v2.csdatw.xyz/labor-salary/document')->assertOk();
        $this->postJson('https://v2.csdatw.xyz/labor-salary/open',['document_token'=>$token])->assertOk();Http::assertSentCount(1);
    }
    public function test_automatic_creation_keeps_processing_or_unconfirmed_salary_documents(): void
    {
        $this->setupSalary();$r=$this->createDocument();
        $data=Mockery::mock(SalaryRewardData::class)->makePartial();$data->shouldNotReceive('build');$this->app->instance(SalaryRewardData::class,$data);
        foreach(['processing','unconfirmed'] as $status){
            DB::table('ppb_salary_documents')->where('id',$r->id)->update(['send_status'=>$status]);
            $before=DB::table('ppb_salary_documents')->where('id',$r->id)->first();app(SalaryDocuments::class)->create(7,71,'2026-11');
            self::assertEquals($before,DB::table('ppb_salary_documents')->where('id',$r->id)->first());
        }
        self::assertSame(1,DB::table('ppb_salary_documents')->count());Http::assertNothingSent();
    }
    public function test_explicit_generation_does_not_overwrite_in_flight_salary_or_signature_delivery(): void
    {
        $this->setupSalary();$r=$this->createDocument();
        $data=Mockery::mock(SalaryRewardData::class)->makePartial();$data->shouldNotReceive('build');$this->app->instance(SalaryRewardData::class,$data);
        foreach(['ppb_salary_documents','ppb_labor_reports'] as $table){
            DB::table($table)->where('analyst_id',7)->update(['send_request_id'=>'pending-claim','send_started_at'=>now()]);
            $before=[DB::table('ppb_salary_documents')->get(),DB::table('ppb_labor_reports')->get()];
            $this->post(self::ADMIN.'/salary',['analyst_id'=>7])->assertConflict();
            self::assertEquals($before,[DB::table('ppb_salary_documents')->get(),DB::table('ppb_labor_reports')->get()]);
            DB::table($table)->where('analyst_id',7)->update(['send_request_id'=>null,'send_started_at'=>null]);
        }
        Http::assertNothingSent();
    }
    public function test_generation_rechecks_delivery_after_rendering_before_replacing_the_pdf(): void
    {
        $this->setupSalary();$r=$this->createDocument();
        $changed=$this->snapshot();$changed['data']['sections'][0]['rows'][0]['base_fee']=778;
        $source=Mockery::mock(SalaryRewardData::class)->makePartial();$source->shouldReceive('build')->andReturn($changed);$this->app->instance(SalaryRewardData::class,$source);
        $pdf=app(SalaryRewardPdf::class);$afterSend=null;
        $mock=Mockery::mock(SalaryRewardPdf::class);$mock->shouldReceive('render')->once()->andReturnUsing(function($data)use($r,$pdf,&$afterSend){
            // Simulate another writer claiming/sending while generation is rendering outside its transaction.
            DB::table('ppb_salary_documents')->where('id',$r->id)->update(['send_status'=>'sent','sent_at'=>now(),'token_hash'=>hash('sha256','synthetic-claim'),'expires_at'=>now()->addDays(7),'revision'=>2]);
            $afterSend=DB::table('ppb_salary_documents')->where('id',$r->id)->first();return $pdf->render($data);
        });$this->app->instance(SalaryRewardPdf::class,$mock);
        $beforeFiles=Storage::disk('labor_private')->allFiles('salary');$this->post(self::ADMIN.'/salary',['analyst_id'=>7])->assertConflict();
        self::assertEquals($afterSend,DB::table('ppb_salary_documents')->where('id',$r->id)->first());
        self::assertSame($beforeFiles,Storage::disk('labor_private')->allFiles('salary'));self::assertSame(1,DB::table('ppb_salary_documents')->count());Http::assertNothingSent();
    }
    public function test_batch_generation_twice_still_leaves_one_document_per_analyst_month(): void
    {
        $this->setupSalary();DB::table('ppb_analysts')->whereIn('id',[7,8])->update(['user_type'=>0]);
        $this->from(self::ADMIN)->post(self::ADMIN.'/salary/create-all',['confirmed'=>1])->assertRedirect(self::ADMIN);
        $ids=DB::table('ppb_salary_documents')->orderBy('analyst_id')->pluck('id')->all();
        $this->from(self::ADMIN)->post(self::ADMIN.'/salary/create-all',['confirmed'=>1])->assertRedirect(self::ADMIN);
        self::assertSame($ids,DB::table('ppb_salary_documents')->orderBy('analyst_id')->pluck('id')->all());self::assertCount(2,$ids);
        self::assertSame([1,1],DB::table('ppb_salary_documents')->selectRaw('COUNT(*) AS n')->groupBy('analyst_id','salary_month')->get()->pluck('n')->all());
        self::assertSame(2,DB::table('ppb_labor_reports')->count());Http::assertNothingSent();
    }
    public function test_unified_month_filter_defaults_to_previous_month_and_uses_one_paginator(): void
    {
        $this->setupSalary();$docs=app(SalaryDocuments::class);
        $nov=$docs->create(7,71,'2026-11');$oct=$docs->create(7,71,'2026-10');$docs->create(8,71,'2026-11');
        $page=$this->get(self::ADMIN)->assertOk();self::assertSame('2026-11',$page->viewData('month'));
        self::assertSame(['2026-11'],$page->viewData('documents')->pluck('salary_month')->unique()->values()->all());
        self::assertSame(2,$page->viewData('documents')->total());self::assertSame(['2026-11','2026-10'],$page->viewData('months')->all());
        $past=$this->get(self::ADMIN.'?month=2026-10')->assertOk();self::assertSame([$oct],$past->viewData('documents')->pluck('salary_id')->all());
        self::assertSame(['2026-10'],$past->viewData('documents')->pluck('salary_month')->all());
        self::assertStringContainsString('month=2026-10',$past->viewData('documents')->url(2));
        $empty=$this->get(self::ADMIN.'?month=2026-09')->assertOk()->assertSee('此月份尚未產生報酬單或勞報。');self::assertSame(0,$empty->viewData('documents')->total());
        $state=$this->get(self::ADMIN.'?month=2026-10&page=2')->assertOk();self::assertSame(2,$state->viewData('documents')->currentPage());
        parse_str(parse_url($state->viewData('documents')->url(1),PHP_URL_QUERY),$query);self::assertSame(['month'=>'2026-10','page'=>'1'],$query);
        $this->getJson(self::ADMIN.'?month=2026-13')->assertUnprocessable();Http::assertNothingSent();
    }
    public function test_auto_writer_savings_are_preview_only_and_both_batches_still_process_other_analysts(): void
    {
        $this->setupSalary();
        DB::table('ppb_analysts')->where('id', 8)->update(['user_type'=>2]);
        DB::table('ppb_analysts')->insert(['id'=>18,'name'=>'潔西','user_type'=>0,'status'=>'active']);
        $this->get(self::ADMIN.'?month=2026-11')->assertOk()->assertSee('自動上稿節省費用')
            ->assertSee('NT$ 850')->assertDontSee('<option value="18">', false);
        $this->assertDatabaseCount('ppb_salary_documents', 0);
        $this->postJson(self::ADMIN.'/salary', ['analyst_id'=>18])->assertUnprocessable();
        foreach (['create-all', 'send-all'] as $action) {
            $this->post(self::ADMIN.'/salary/'.$action, ['confirmed'=>1])->assertRedirect()
                ->assertSessionHas('status', fn ($s) => str_contains($s, '成功 1，失敗 0') || str_contains($s, '成功 1，未確認／失敗 0'));
            foreach (['ppb_salary_documents', 'ppb_labor_reports'] as $table) {
                self::assertSame([7], DB::table($table)->pluck('analyst_id')->all());
            }
        }
        Http::assertSentCount(1);
    }

    public function test_existing_auto_writer_documents_stay_readable_but_cannot_be_sent(): void
    {
        $this->setupSalary();
        $this->createDocument();
        DB::table('ppb_analysts')->insert(['id'=>18,'name'=>'潔西','user_type'=>0,'status'=>'active']);
        foreach (['ppb_salary_documents', 'ppb_labor_reports'] as $table) {
            DB::table($table)->update(['analyst_id'=>18]);
        }
        $salary = DB::table('ppb_salary_documents')->sole();
        $report = DB::table('ppb_labor_reports')->sole();
        $this->get(self::ADMIN)->assertOk()->assertSee('data-analyst-id="18"', false)
            ->assertSee('下載')->assertDontSee('LINE 發送報酬單卡片');
        $this->postJson(self::ADMIN.'/salary/'.$salary->id.'/send', ['revision'=>$salary->revision])->assertUnprocessable();
        $this->postJson(self::ADMIN.'/'.$report->id.'/send', ['revision'=>$report->revision])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_single_zero_and_negative_pay_skip_both_documents_even_for_november(): void
    {
        $this->setupSalary();
        $source = Mockery::mock(SalaryRewardData::class)->makePartial();
        $source->shouldReceive('build')->andReturnUsing(function ($id) {
            $s = $this->snapshot();
            $s['data']['sections'][3]['rows'][0]['deduct_fee'] = $id === 7 ? -900 : -1200;
            return $s;
        });
        $this->app->instance(SalaryRewardData::class, $source);
        foreach ([7,8] as $id) {
            $this->post(self::ADMIN.'/salary', ['analyst_id'=>$id])->assertRedirect(self::ADMIN)
                ->assertSessionHas('status', '本月金額為 0，不產生單據');
        }
        $this->post(self::ADMIN.'/salary/create-all',['confirmed'=>1])->assertRedirect()
            ->assertSessionHas('status', fn ($s)=>str_contains($s,'本月金額為 0，不產生單據'));
        $this->assertDatabaseCount('ppb_salary_documents', 0);
        $this->assertDatabaseCount('ppb_labor_reports', 0);
        Http::assertNothingSent();
    }

    public function test_cli_previews_and_sends_only_the_selected_unsigned_card_without_rating(): void
    {
        $this->setupSalary();
        (require database_path('migrations/2026_12_29_000044_create_payroll_months.php'))->up();
        $salary = $this->createDocument();
        DB::table('ppb_rating_month_completions')->where('rating_month', '2026-12')->delete();
        $this->travelTo(CarbonImmutable::parse('2027-01-05', 'Asia/Taipei'));
        $this->post(self::ADMIN.'/salary/'.$salary->id.'/send', ['revision'=>$salary->revision])->assertStatus(422);
        $this->artisan('ppb:labor-test-send 7 2026-11')->expectsOutputToContain('元')
            ->expectsOutput('測試發送：略過評級檢查')->expectsOutputToContain('--confirm')->assertSuccessful();
        self::assertEquals($salary, DB::table('ppb_salary_documents')->sole());
        self::assertNull(DB::table('ppb_payroll_months')->sole()->token_hash);
        Http::assertNothingSent();
        $this->artisan('ppb:labor-test-send 7 2026-11 --confirm')->expectsOutputToContain('2026-11')->assertSuccessful();
        Http::assertSentCount(1);
        $body=Http::recorded()->sole()[0]->data();
        self::assertSame('U'.str_repeat('d',32), $body['to']);
        $url=$body['messages'][0]['contents']['footer']['contents'][2]['action']['uri'];
        [$token,$action]=explode('.',parse_url($url,PHP_URL_FRAGMENT));
        self::assertSame('sign',$action);
        $sign=$this->postJson('https://v2.csdatw.xyz/labor-report/staff/open',compact('token'))->assertOk()->json('urls.sign');
        $this->get($sign)->assertOk()->assertSee('填寫勞報資料');
        DB::table('ppb_labor_reports')->update(['signed_at'=>now()]);
        $signed=DB::table('ppb_labor_reports')->sole();
        $this->artisan('ppb:labor-test-send 7 2026-11 --confirm')->expectsOutputToContain('已簽名')->assertFailed();
        self::assertEquals($signed,DB::table('ppb_labor_reports')->sole());
        Http::assertSentCount(1);
    }

    public function test_cli_rejects_other_month_auto_writer_and_unbound(): void
    {
        $this->setupSalary();
        $this->createDocument();
        $this->artisan('ppb:labor-test-send 7 2026-10 --confirm')->assertFailed();
        $this->artisan('ppb:labor-test-send 18 2026-11 --confirm')->expectsOutputToContain('自動上稿帳號')->assertFailed();
        $this->artisan('ppb:labor-test-send 7 2026-13 --confirm')->assertExitCode(2);
        DB::table('ppb_line_bindings')->where('analyst_id',7)->delete();
        $this->artisan('ppb:labor-test-send 7 2026-11 --confirm')->expectsOutputToContain('綁定')->assertFailed();
        $this->artisan('ppb:labor-test-send 7 2026-11')->expectsOutputToContain('綁定')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_zero_pay_skips_both_batches_even_if_an_older_positive_document_exists(): void
    {
        $this->setupSalary();
        $this->travelTo(CarbonImmutable::parse('2027-01-05', 'Asia/Taipei'));
        \App\Services\Ppb\Evaluation\RatingMonthCompletion::record('2027-01', 71);
        DB::table('ppb_analysts')->whereIn('id',[7,8])->update(['user_type'=>0]);
        $zero = [8];
        $data = Mockery::mock(SalaryRewardData::class)->makePartial();
        $data->shouldReceive('build')->andReturnUsing(function ($id, $month) use (&$zero) {
            $s = $this->snapshot();
            $s['month'] = $s['data']['pay_month'] = $month;
            if (in_array($id, $zero, true)) $s['data']['sections'][3]['rows'][0]['deduct_fee'] = -900;
            return $s;
        });
        $data->shouldReceive('notice')->andReturn($this->snapshot()['notice']);
        $this->app->instance(SalaryRewardData::class, $data);
        foreach (['create-all', 'send-all'] as $action) {
            $this->post(self::ADMIN.'/salary/'.$action, ['confirmed'=>1])->assertRedirect()
                ->assertSessionHas('status', fn ($s) => str_contains($s, '薪資為 0 略過 1 人：子乃花') && str_contains($s, '成功 1'));
            foreach (['ppb_salary_documents', 'ppb_labor_reports'] as $table) {
                self::assertSame([7], DB::table($table)->pluck('analyst_id')->all());
            }
        }
        Http::assertSentCount(1);
        $zero[] = 7;
        $this->post(self::ADMIN.'/salary/send-all', ['confirmed'=>1])->assertRedirect()
            ->assertSessionHas('status', fn ($s) => str_contains($s, '薪資為 0 略過 2 人'));
        Http::assertSentCount(1);
    }

    public function test_batch_send_uses_existing_document_and_only_creates_missing_document(): void
    {
        $this->setupSalary();DB::table('ppb_analysts')->whereIn('id',[7,8])->update(['user_type'=>0]);
        $r=$this->createDocument();$built=[];$data=Mockery::mock(SalaryRewardData::class)->makePartial();
        $data->shouldReceive('build')->andReturnUsing(function($id,$month)use(&$built){$built[]=$id;$s=$this->snapshot();$s['data']['analyst_name']='子乃花';return $s;});
        $data->shouldReceive('notice')->andReturn($this->snapshot()['notice']);$this->app->instance(SalaryRewardData::class,$data);
        DB::table('ppb_line_bindings')->where('analyst_id',8)->delete();
        $this->contact(2,'e');app(LineBindings::class)->bindTestForOwner(8,'U'.str_repeat('e',32));
        $this->from(self::ADMIN)->post(self::ADMIN.'/salary/send-all',['confirmed'=>1])->assertRedirect(self::ADMIN);
        self::assertSame([8],$built);self::assertSame(2,DB::table('ppb_salary_documents')->count());
        self::assertSame((int)$r->id,(int)DB::table('ppb_salary_documents')->where('analyst_id',7)->value('id'));
        self::assertSame(2,DB::table('ppb_salary_documents')->where('send_status','sent')->count());Http::assertSentCount(2);
    }
    public function test_first_creation_rechecks_a_document_created_by_another_writer_during_render(): void
    {
        $this->setupSalary();$pdf=app(SalaryRewardPdf::class);$first=null;$entered=false;
        $mock=Mockery::mock(SalaryRewardPdf::class);$mock->shouldReceive('render')->twice()->andReturnUsing(function($data)use($pdf,&$entered,&$first){
            self::assertSame(0,DB::transactionLevel());
            if(!$entered){$entered=true;$first=app(SalaryDocuments::class)->create(7,71,'2026-11');}
            return $pdf->render($data);
        });$this->app->instance(SalaryRewardPdf::class,$mock);
        $id=app(SalaryDocuments::class)->create(7,71,'2026-11');
        self::assertSame($first,$id);self::assertSame(1,DB::table('ppb_salary_documents')->count());
        self::assertSame(1,(int)DB::table('ppb_salary_documents')->value('revision'));Http::assertNothingSent();
    }
    public function test_failed_pdf_regeneration_does_not_damage_the_existing_unsent_document(): void
    {
        $this->setupSalary();$r=$this->createDocument();
        $changed=$this->snapshot();$changed['data']['sections'][0]['rows'][0]['base_fee']=778;
        $source=Mockery::mock(SalaryRewardData::class)->makePartial();$source->shouldReceive('build')->andReturn($changed);$this->app->instance(SalaryRewardData::class,$source);
        $files=Storage::disk('labor_private')->allFiles('salary');
        $pdf=Mockery::mock(SalaryRewardPdf::class);$pdf->shouldReceive('render')->once()->andThrow(new \RuntimeException('synthetic render failure'));$this->app->instance(SalaryRewardPdf::class,$pdf);
        $this->post(self::ADMIN.'/salary',['analyst_id'=>7])->assertStatus(503);
        self::assertEquals($r,DB::table('ppb_salary_documents')->where('id',$r->id)->first());
        self::assertSame($files,Storage::disk('labor_private')->allFiles('salary'));self::assertSame(1,DB::table('ppb_salary_documents')->count());Http::assertNothingSent();
    }
    public function test_existing_duplicates_are_not_cleaned_or_arbitrarily_overwritten_by_generation(): void
    {
        $this->setupSalary();$r=$this->createDocument();$duplicate=(array)$r;unset($duplicate['id']);
        DB::table('ppb_salary_documents')->insert($duplicate);$before=DB::table('ppb_salary_documents')->orderBy('id')->get()->all();
        $this->post(self::ADMIN.'/salary',['analyst_id'=>7])->assertConflict();
        self::assertEquals($before,DB::table('ppb_salary_documents')->orderBy('id')->get()->all());Http::assertNothingSent();
    }

}
