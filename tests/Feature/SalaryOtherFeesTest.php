<?php
namespace Tests\Feature;

use App\Models\PpbAccount;
use App\Services\Ppb\Evaluation\{EvaluationService,EvaluationSubjects,LocalEvaluationData};
use App\Services\Ppb\Labor\{SalaryDocuments,SalaryRewardData,SalaryRewardTemplate};
use App\Services\Ppb\SalaryOtherFees;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Auth,DB,Http,Storage,Schema};
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class SalaryOtherFeesTest extends TestCase
{
    use LineAdminFixture;
    private const HOST='https://v2.csdatw.xyz';
    private const FEES=self::HOST.'/admin/rating/other-fees/legacy/4';
    private function setupFees(int $baseVideo=400): void
    {
        $this->database();$this->actor();Storage::fake('labor_private');Http::preventStrayRequests();Http::fake();
        Schema::table('ppb_analysts',fn($t)=>$t->integer('sort_id')->nullable());
        $this->travelTo(CarbonImmutable::parse('2026-12-27 22:06:00','Asia/Taipei'));
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null,'user_type'=>0]);
        DB::table('ppb_analysts')->where('id',8)->update(['name'=>'子乃花','display_name'=>null,'user_type'=>1]);
        foreach(['2026_12_25_000033_create_ppb_labor_reports','2026_12_25_000034_create_ppb_salary_documents','2026_12_27_000037_add_labor_report_salary_month','2026_12_27_000038_create_ppb_salary_other_fees'] as $file)(require database_path('migrations/'.$file.'.php'))->up();
        $subjects=Mockery::mock(EvaluationSubjects::class)->makePartial();
        $roster=[['type'=>'legacy','id'=>4,'native_id'=>7,'label'=>'元','rating_level'=>1,'analyst_level'=>0],['type'=>'v2','id'=>8,'native_id'=>8,'label'=>'子乃花','rating_level'=>1,'analyst_level'=>0]];
        $subjects->shouldReceive('all')->andReturn($roster);$subjects->shouldReceive('mappings')->andReturn([4=>7]);
        $subjects->shouldReceive('get')->andReturnUsing(function($type,$id)use($roster){foreach($roster as $s)if($s['type']===$type&&$s['id']===$id)return $s;abort(404);});
        $this->app->instance(EvaluationSubjects::class,$subjects);
        $data=Mockery::mock(LocalEvaluationData::class)->makePartial();$data->shouldReceive('ready')->andReturn(true);$data->shouldReceive('context')->andReturn([]);$this->app->instance(LocalEvaluationData::class,$data);
        $report=['current'=>['level'=>1,'salary'=>['short'=>0,'long'=>0,'video'=>$baseVideo,'late'=>0,'absent'=>0,'total'=>$baseVideo],
            'view'=>['total_score'=>75],'rating'=>['total_score'=>75],'performance'=>[],'next_rating'=>['rating_level'=>1],
            'selected'=>['salary_short'=>[],'salary_long'=>[]]],'history'=>array_fill(0,3,['rating'=>['total_score'=>75]]),
            '_pay_details'=>['videos'=>$baseVideo?[['id'=>1,'scheduled_at'=>'2026-11-01 03:00:00','week_no'=>1]]:[],'attendance'=>[],'schedules'=>[]]];
        $service=Mockery::mock(EvaluationService::class)->makePartial();$service->shouldReceive('loadLocal')->andReturn($report);$this->app->instance(EvaluationService::class,$service);
    }
    private function actor(bool $view=true,bool $manage=true,bool $schedules=false): void
    {
        $actor=Mockery::mock(PpbAccount::class)->makePartial();$actor->forceFill(['id'=>71,'name'=>'Abel','username'=>'abel','is_active'=>true]);
        $actor->shouldReceive('hasPpbPermission')->andReturnUsing(fn($p)=>($p==='evaluations.view'&&$view)||($p==='evaluations.manage'&&$manage)||($schedules&&in_array($p,['schedules.view','schedules.manage'],true)));
        $roles=Mockery::mock(\Illuminate\Database\Eloquent\Relations\BelongsToMany::class);$roles->shouldReceive('where')->andReturnSelf();$roles->shouldReceive('exists')->andReturn(true);$actor->shouldReceive('roles')->andReturn($roles);
        $this->actingAs($actor,'ppb');
    }
    private function add(string $title,int $amount,bool $include=true,string $month='2026-11',string $url=self::FEES): array
    {
        return $this->postJson($url,['month'=>$month,'title'=>$title,'amount'=>$amount,'include_in_labor'=>$include])->assertOk()->json('rows');
    }
    public function test_monthly_crud_defaults_to_included_and_isolates_mapped_native_identity_with_permissions(): void
    {
        $this->setupFees();$this->getJson(self::FEES.'?month=2026-11')->assertOk()->assertJson(['rows'=>[],'total'=>0]);
        $first=$this->postJson(self::FEES,['month'=>'2026-11','title'=>'TSNA','amount'=>5800])->assertOk()->json('rows.0');self::assertTrue($first['include_in_labor']);
        $rows=$this->add('行政費',30000,false);self::assertCount(2,$rows);self::assertSame(7,(int)DB::table('ppb_salary_other_fees')->first()->analyst_id);
        $this->add('十一月專案',600,true,'2026-11',self::HOST.'/admin/rating/other-fees/v2/8');$this->add('十二月專案',700,true,'2026-12');
        $this->getJson(self::FEES.'?month=2026-11')->assertOk()->assertJsonPath('total',35800)->assertJsonCount(2,'rows');
        $this->patchJson(self::FEES.'/'.$first['id'],['month'=>'2026-11','revision'=>1,'title'=>'TSNA 更正','amount'=>5900,'include_in_labor'=>false])->assertOk()->assertJsonPath('total',35900);
        $this->patchJson(self::FEES.'/'.$first['id'],['month'=>'2026-11','revision'=>1,'title'=>'舊資料','amount'=>1])->assertConflict();
        $this->deleteJson(self::FEES.'/'.$first['id'],['month'=>'2026-12','revision'=>2])->assertNotFound();
        $this->deleteJson(self::HOST.'/admin/rating/other-fees/v2/8/'.$first['id'],['month'=>'2026-11','revision'=>2])->assertNotFound();
        $this->deleteJson(self::FEES.'/'.$first['id'],['month'=>'2026-11','revision'=>2])->assertOk()->assertJsonPath('total',30000);
        $this->postJson(self::FEES,['month'=>'2026-13','title'=>'行政費','amount'=>1])->assertUnprocessable();
        $this->postJson(self::FEES,['month'=>'2026-11','title'=>' ','amount'=>1])->assertUnprocessable();
        $this->postJson(self::FEES,['month'=>'2026-11','title'=>'行政費','amount'=>'1.5'])->assertUnprocessable();
        $before=DB::table('ppb_salary_other_fees')->get();$this->actor(manage:false);
        $this->getJson(self::FEES.'?month=2026-11')->assertOk();$this->postJson(self::FEES,['month'=>'2026-11','title'=>'行政費','amount'=>2])->assertForbidden();
        $this->patchJson(self::FEES.'/'.$rows[1]['id'],['month'=>'2026-11','revision'=>1,'title'=>'行政費','amount'=>2])->assertForbidden();
        $this->deleteJson(self::FEES.'/'.$rows[1]['id'],['month'=>'2026-11','revision'=>1])->assertForbidden();
        $this->actor(view:false);$this->getJson(self::FEES.'?month=2026-11')->assertForbidden();
        self::assertEquals($before,DB::table('ppb_salary_other_fees')->get());Auth::guard('ppb')->logout();$this->get(self::FEES.'?month=2026-11')->assertRedirect('/admin/login');Http::assertNothingSent();
    }
    public function test_salary_page_includes_all_other_fees_per_row_and_footer_without_changing_other_pay_cells(): void
    {
        $this->setupFees();$this->add('TSNA',5800);$this->add('行政費',30000,false);
        $this->add('行政費',1000,false,'2026-11',self::HOST.'/admin/rating/other-fees/v2/8');$this->add('十二月專案',900,true,'2026-12');
        $page=$this->get(self::HOST.'/admin/rating/salary/page?month=2026-11')->assertOk();$list=$page->viewData('list');
        self::assertSame(35800,$list[0]['other_amount']);self::assertSame(36200,$list[0]['total_salary']);self::assertSame(1000,$list[1]['other_amount']);self::assertSame(1400,$list[1]['total_salary']);
        $dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());$x=new \DOMXPath($dom);
        self::assertSame(['分析師','短文分析','遲到','曠職','長文分析','影音費','其他','合計薪資'],array_map(fn($n)=>trim($n->textContent),iterator_to_array($x->query('//thead/tr/th'))));
        self::assertSame('36800',trim($x->query('//tfoot/tr/td[7]')->item(0)->textContent));self::assertSame('37600',trim($x->query('//tfoot/tr/td[8]')->item(0)->textContent));
        self::assertSame(400,$list[0]['video_fee']);self::assertSame(0,$list[0]['short_analysis']);
        $this->getJson(self::HOST.'/admin/rating/summary/legacy/4?month=2026-11')->assertOk()->assertJsonPath('cells.total',400); // Keep the shared base salary API stable.
        if($dir=getenv('SALARY_OTHER_EVIDENCE_DIR'))file_put_contents($dir.'/salary.html',$page->getContent());
        Http::assertNothingSent();
    }
    public function test_real_document_source_summary_and_labor_amount_exclude_only_unchecked_fees_and_keep_issued_snapshots(): void
    {
        $this->setupFees();$this->add('TSNA',5800);$rows=$this->add('行政費',30000,false);
        $source=app(SalaryRewardData::class)->build(7,'2026-11');$template=app(SalaryRewardTemplate::class);
        self::assertSame(36200,$template->grandTotal($source['data']));self::assertSame(6200,$template->laborTotal($source['data']));
        $html=$template->render($source['data']);self::assertStringContainsString('行政費（不記勞報）',$html);self::assertTrue(strpos($html,'TSNA')<strrpos($html,'總合計'));
        $documents=app(SalaryDocuments::class);$id=$documents->create(7,71,'2026-11');$salary=$documents->row($id);$report=DB::table('ppb_labor_reports')->sole();
        self::assertSame(6200,json_decode($report->settlement_json,true)['total']);
        $p=new Process(['pdftotext','-raw',$documents->file($salary),'-']);$p->mustRun();$text=$p->getOutput();self::assertStringContainsString('行政費（不記勞報）',$text);self::assertStringContainsString('36,200',$text);
        if($dir=getenv('SALARY_OTHER_EVIDENCE_DIR'))file_put_contents($dir.'/salary-reward.pdf',Storage::disk('labor_private')->get($salary->pdf_path));
        // Merely editing fee records does not mutate any generated document.
        $this->patchJson(self::FEES.'/'.$rows[0]['id'],['month'=>'2026-11','revision'=>1,'title'=>'TSNA','amount'=>20000,'include_in_labor'=>true])->assertOk();
        self::assertEquals($salary,$documents->row($id));self::assertEquals($report,DB::table('ppb_labor_reports')->sole());
        $documents->create(7,71,'2026-11');$updated=$documents->row($id);self::assertSame(1,DB::table('ppb_salary_documents')->count());self::assertNotSame($salary->pdf_path,$updated->pdf_path);
        $settlement=json_decode(DB::table('ppb_labor_reports')->sole()->settlement_json,true);self::assertSame(20400,$settlement['total']);self::assertSame([19999,401],array_column($settlement['pages'],'gross'));
        // Issued salary and signed labor PDFs remain immutable under later explicit regeneration.
        DB::table('ppb_salary_documents')->where('id',$id)->update(['send_status'=>'sent','sent_at'=>now(),'token_hash'=>str_repeat('a',64)]);
        DB::table('ppb_labor_reports')->where('id',$report->id)->update(['signed_at'=>now(),'signed_path'=>'retained.pdf']);
        $issued=$documents->row($id);$signed=DB::table('ppb_labor_reports')->sole();$this->add('新增項目',300);
        $documents->create(7,71,'2026-11');self::assertEquals($issued,$documents->row($id));self::assertEquals($signed,DB::table('ppb_labor_reports')->sole());
        $disk=Storage::disk('labor_private');self::assertTrue($disk->exists($salary->pdf_path));self::assertTrue($disk->exists($updated->pdf_path));Http::assertNothingSent();
    }
    public function test_explicit_single_and_batch_regeneration_refresh_sent_unsigned_pair_from_latest_fees_and_revoke_old_links(): void
    {
        $this->setupFees(0);$docs=app(SalaryDocuments::class);$id=$docs->create(7,71,'2026-11');$salary=$docs->row($id);$report=DB::table('ppb_labor_reports')->sole();
        $old=json_decode($salary->snapshot_json,true);unset($old['data']['other_fees']);$token=str_repeat('a',64);
        DB::table('ppb_salary_documents')->where('id',$id)->update(['snapshot_json'=>json_encode($old),'send_status'=>'sent','sent_at'=>'2026-12-27 13:48:00','token_hash'=>hash('sha256',$token),'expires_at'=>now()->addDays(7)]);
        $this->add('TSAN',5000,false);$this->add('1234',3333,true);
        $this->postJson(self::HOST.'/labor-salary/open',['document_token'=>$token])->assertOk();
        $this->post(self::HOST.'/admin/labor-reports/salary',['analyst_id'=>7])->assertRedirect()->assertSessionHas('status',fn($s)=>str_contains($s,'已依最新勞報資料更新'));
        $new=$docs->row($id);$labor=DB::table('ppb_labor_reports')->sole();$data=json_decode($new->snapshot_json,true)['data'];
        self::assertSame(8333,app(SalaryRewardTemplate::class)->grandTotal($data));self::assertSame(3333,app(SalaryRewardTemplate::class)->laborTotal($data));
        self::assertSame([false,true],array_column($data['other_fees'],'include_in_labor'));self::assertSame(3333,json_decode($labor->settlement_json,true)['total']);
        self::assertSame($salary->id,$new->id);self::assertSame($report->id,$labor->id);self::assertSame($salary->created_at,$new->created_at);self::assertSame($report->created_at,$labor->created_at);
        self::assertNotSame($salary->pdf_path,$new->pdf_path);self::assertNotSame($report->blank_path,$labor->blank_path);self::assertSame('not_sent',$new->send_status);
        foreach(['sent_at','token_hash','expires_at'] as $field)self::assertNull($new->$field);
        $this->postJson(self::HOST.'/labor-salary/open',['document_token'=>$token])->assertNotFound();$this->get(self::HOST.'/labor-salary/document')->assertNotFound();
        $p=new Process(['pdftotext','-raw',$docs->file($new),'-']);$p->mustRun();self::assertStringContainsString('TSAN（不記勞報）',$p->getOutput());self::assertStringContainsString('8,333',$p->getOutput());
        $p=new Process(['pdftotext','-raw',Storage::disk('labor_private')->path($labor->blank_path),'-']);$p->mustRun();self::assertStringContainsString('3,333',$p->getOutput());
        if($dir=getenv('SALARY_OTHER_EVIDENCE_DIR')){file_put_contents($dir.'/regenerated-salary.pdf',Storage::disk('labor_private')->get($new->pdf_path));file_put_contents($dir.'/regenerated-labor.pdf',Storage::disk('labor_private')->get($labor->blank_path));file_put_contents($dir.'/regenerated-salary.html',$this->get(self::HOST.'/admin/rating/salary/page?month=2026-11')->assertOk()->getContent());file_put_contents($dir.'/regeneration-fees.json',json_encode(app(SalaryOtherFees::class)->rows(7,'2026-11')));}
        // Identical labor content keeps the delivered signature link during batch regeneration.
        DB::table('ppb_salary_documents')->where('id',$id)->update(['send_status'=>'sent','sent_at'=>now(),'token_hash'=>hash('sha256',$token),'expires_at'=>now()->addDays(7)]);
        DB::table('ppb_labor_reports')->where('id',$report->id)->update(['token_hash'=>hash('sha256',$token),'sent_at'=>now(),'expires_at'=>now()->addDays(7)]);
        $this->postJson(self::HOST.'/labor-sign/open',['sign_token'=>$token])->assertOk();
        $this->post(self::HOST.'/admin/labor-reports/salary/create-all',['confirmed'=>1])->assertRedirect()->assertSessionHas('status',fn($s)=>str_contains($s,'成功 2，失敗 0')&&str_contains($s,'勞報內容相同'));
        self::assertSame(2,DB::table('ppb_salary_documents')->count());self::assertSame(2,DB::table('ppb_labor_reports')->count());
        $this->get(self::HOST.'/labor-sign/document')->assertOk();$this->postJson(self::HOST.'/labor-sign/open',['sign_token'=>$token])->assertOk();
        self::assertTrue(Storage::disk('labor_private')->exists($salary->pdf_path));self::assertTrue(Storage::disk('labor_private')->exists($report->blank_path));Http::assertNothingSent();
    }
    public function test_explicit_regeneration_preserves_signed_pair_and_retains_previous_signature_when_waiting_for_resign(): void
    {
        $this->setupFees(0);
        // PR #318 requires an event for every signature; also support this PR's pre-#318 checkout.
        $signatureEvents=database_path('migrations/2026_12_27_000039_create_ppb_labor_signature_events.php');
        if(is_file($signatureEvents)&&!Schema::hasTable('ppb_labor_signature_events'))(require $signatureEvents)->up();
        $docs=app(SalaryDocuments::class);$id=$docs->create(7,71,'2026-11');$hash=str_repeat('b',64);
        DB::table('ppb_labor_reports')->update(['token_hash'=>$hash,'sent_at'=>now(),'expires_at'=>now()->addDays(7)]);
        app(\App\Services\Ppb\Labor\LaborReports::class)->sign(['id'=>DB::table('ppb_labor_reports')->sole()->id,'hash'=>$hash],[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]);
        $this->add('TSAN',5000,false);$this->add('1234',3333);$salary=$docs->row($id);$signed=DB::table('ppb_labor_reports')->sole();$files=Storage::disk('labor_private')->allFiles();
        $this->post(self::HOST.'/admin/labor-reports/salary',['analyst_id'=>7])->assertRedirect()->assertSessionHas('status',fn($s)=>str_contains($s,'此筆勞報已簽署，沒有更新。'));
        self::assertEquals($salary,$docs->row($id));self::assertEquals($signed,DB::table('ppb_labor_reports')->sole());self::assertSame($files,Storage::disk('labor_private')->allFiles());
        // The existing re-sign state uses signed_at=NULL, retaining the former signed files.
        DB::table('ppb_labor_reports')->where('id',$signed->id)->update(['signed_at'=>null]);
        $this->post(self::HOST.'/admin/labor-reports/salary',['analyst_id'=>7])->assertRedirect();$next=DB::table('ppb_labor_reports')->sole();
        self::assertSame(3333,json_decode($next->settlement_json,true)['total']);foreach(['signed_path','signature_path','signed_sha256','signature_sha256'] as $field)self::assertSame($signed->$field,$next->$field);
        self::assertSame($signed->signed_sha256,hash('sha256',Storage::disk('labor_private')->get($signed->signed_path)));Http::assertNothingSent();
    }
    public function test_auto_fill_of_missing_labor_document_uses_only_included_fees(): void
    {
        $this->setupFees(0);$this->add('TSAN',5000,false);$this->add('1234',3333);$docs=app(SalaryDocuments::class);$id=$docs->create(7,71,'2026-11');DB::table('ppb_labor_reports')->delete();
        config(['ppb_line.enabled'=>true,'ppb_line.webhook_enabled'=>true,'ppb_line.messaging_send_enabled'=>true,'ppb_line.messaging_api_token'=>'synthetic']);
        $this->contact();app(\App\Services\Ppb\Line\LineBindings::class)->bindTestForOwner(7,'U'.str_repeat('d',32));Http::fake(['https://api.line.me/v2/bot/message/push'=>Http::response([],200)]);
        self::assertTrue($docs->send($id,(int)$docs->row($id)->revision));self::assertSame(3333,json_decode(DB::table('ppb_labor_reports')->sole()->settlement_json,true)['total']);Http::assertSentCount(1);
    }
    public function test_zero_other_fees_and_pre_migration_or_old_snapshots_keep_original_salary_and_labor_amount(): void
    {
        $this->setupFees();$data=app(SalaryRewardData::class)->build(7,'2026-11')['data'];unset($data['other_fees']);
        $template=app(SalaryRewardTemplate::class);self::assertSame(400,$template->grandTotal($data));self::assertSame(400,$template->laborTotal($data));
        (require database_path('migrations/2026_12_27_000038_create_ppb_salary_other_fees.php'))->down();
        self::assertSame([],app(SalaryOtherFees::class)->rows(7,'2026-11'));
        $this->get(self::HOST.'/admin/rating/salary/page?month=2026-11')->assertOk()->assertViewHas('list',fn($list)=>$list[0]['other_amount']===0&&$list[0]['total_salary']===400);
        $this->postJson(self::FEES,['month'=>'2026-11','title'=>'TSNA','amount'=>5800])->assertStatus(503);Http::assertNothingSent();
    }

    private function payroll(): void
    {
        $this->setupFees();
        (require database_path('migrations/2026_12_29_000041_create_ppb_staff_payroll.php'))->up();
    }

    public function test_staff_monthly_pay_and_combined_sheet_and_both_pdfs_without_analyst_accounts(): void
    {
        $this->payroll();
        $page=self::HOST.'/admin/rating/salary/page?month=2026-11';
        $url=self::HOST.'/admin/rating/payroll';
        $count=DB::table('ppb_analysts')->count();
        $this->get($page)->assertOk()->assertDontSee('新增人員')->assertDontSee('管理薪資欄位')
            ->assertSee('max-width:980px;');
        $this->postJson($url.'/staff',['name'=>'元','category'=>'analyst','first_month'=>'2026-11'])->assertUnprocessable();
        $this->post($url.'/columns',['title'=>'行政費','mode'=>'once','fixed'=>1,'month'=>'2026-11'])->assertRedirect();
        $this->post($url.'/columns',['title'=>'證照班','mode'=>'once','month'=>'2026-11'])->assertRedirect();
        $this->add('行政費',500);
        $this->add('累計影音',400);
        $this->add('其他加給',100);
        foreach(['admin'=>'固定薪資','temporary'=>'勞保薪資'] as $category=>$label){
            $name=$category==='admin'?'陳羽潔':'張志宏';
            $this->post($url.'/staff',compact('name','category')+['first_month'=>'2026-11'])->assertRedirect();
            $id=DB::table('ppb_staff')->where('category',$category)->value('id');
            $pay=['month'=>'2026-11','extras'=>[1=>500,2=>1500]];
            if ($category==='admin') {
                DB::table('ppb_staff_pay')->insert(['staff_id'=>$id,'salary_month'=>'2026-11',
                    'base_amount'=>30000,'extras'=>'{}','updated_by_account_id'=>71]);
            } else {
                $this->postJson($url.'/staff/'.$id,$pay)->assertJsonValidationErrors('base');
                $pay['base']=30000;
            }
            $this->post($url.'/staff/'.$id,$pay)->assertRedirect();
            $resp=$this->get($page.'&category='.$category)->assertOk()->assertSee($name)
                ->assertSee('管理薪資欄位')->assertSee('max-width:980px;')
                ->assertSee('data-labor-preview',false)->assertSee('id="laborPdfDialog"',false)
                ->assertSee('新增人員')->assertSee('32,000')->assertSee('勞報單')->assertSee('報酬單');
            if ($category==='admin') {
                $resp->assertDontSee($label)->assertDontSee('name="base"',false)
                    ->assertSee('<dialog id="payrollColumns"',false)->assertDontSee('<details>',false);
                $this->post($url.'/staff/'.$id,['month'=>'2026-12','base'=>0])->assertRedirect();
                $this->assertDatabaseHas('ppb_staff_pay',['staff_id'=>$id,'salary_month'=>'2026-12','base_amount'=>30000]);
            } else {
                $resp->assertSee($label)->assertSee('name="base"',false)
                    ->assertSee('<details>',false)->assertDontSee('id="payrollColumns"',false);
            }
            foreach(['labor','reward'] as $kind){
                $pdf=$this->get("$url/staff/$id/$kind?month=2026-11")->assertOk()->assertHeader('content-type','application/pdf')->getContent();
                self::assertStringStartsWith('%PDF',$pdf);
                $text=(new Process(['pdftotext','-','-'],null,null,$pdf))->mustRun()->getOutput();
                $text=preg_replace('/\s+/u','',$text);
                self::assertStringContainsString($name,$text);
                if($kind==='reward'){
                    $images=(new Process(['pdfimages','-list','-'],null,null,$pdf))->mustRun()->getOutput();
                    self::assertMatchesRegularExpression('/^\s*1\s+0\s+image/m',$images);
                    foreach(['中華民國運動彩券發展協會','11月份勞務報酬單',$label,'行政費','證照班','32,000'] as $word)self::assertStringContainsString($word,$text);
                    foreach(['短文分析','長文分析','影音費','遲到','曠職'] as $word)self::assertStringNotContainsString($word,$text);
                }else{
                    self::assertStringContainsString('19,999',$text);
                    self::assertStringContainsString('12,001',$text);
                }
            }
        }
        $this->assertDatabaseCount('ppb_analysts',$count);
        $sheet=$this->get($page.'&category=sheet')->assertOk()->assertSee('分析師小計')->assertSee('行政人員小計')->assertSee('臨時人員小計')->assertSee('65,800')->assertSee('max-width:1600px;');
        $summary=$sheet->viewData('sheet');
        self::assertSame(400,$summary['grand']['累計影音']);
        self::assertSame(1500,$summary['grand']['行政費']);
        self::assertSame(100,$summary['grand']['其他']);
        $next=$this->get(self::HOST.'/admin/rating/salary/page?month=2026-12&category=sheet')->assertOk()->viewData('sheet');
        self::assertContains('行政費',$next['headers']);
        self::assertNotContains('證照班',$next['headers']);
        self::assertSame(60800,$next['grand']['當月總結']);
        $this->post($url.'/columns',['title'=>'行政費','mode'=>'removed','month'=>'2026-11'])->assertSessionHasErrors('title');
        $this->post($url.'/columns',['title'=>'行政費','mode'=>'removed','month'=>'2026-12'])->assertRedirect();
        $payroll=app(\App\Services\Ppb\StaffPayroll::class);
        self::assertEmpty($payroll->columns('2027-01'));
        self::assertCount(2,$payroll->columns('2026-11'));
        $this->actor(manage:false);
        $this->post($url.'/staff/1',['month'=>'2026-11','base'=>0])->assertForbidden();
        $this->post($url.'/columns',[])->assertForbidden();
        $this->post($url.'/staff',[])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_fixed_columns_can_be_retired_without_losing_backdated_or_later_pay(): void
    {
        $this->payroll();
        $url=self::HOST.'/admin/rating/payroll';
        $this->post($url.'/staff',['name'=>'林秀英','category'=>'temporary','first_month'=>'2026-11'])->assertRedirect();
        $this->post($url.'/columns',['title'=>'YAHOO','month'=>'2026-11','mode'=>'once'])->assertRedirect();
        $this->post($url.'/columns',['title'=>'YAHOO','month'=>'2026-11','mode'=>'fixed'])->assertRedirect();
        $this->post($url.'/staff/1',['month'=>'2026-11','base'=>22000,'extras'=>[1=>1000]])->assertRedirect();
        $this->post($url.'/staff/1',['month'=>'2027-01','base'=>26000,'extras'=>[1=>-200]])->assertRedirect();
        $this->post($url.'/columns',['title'=>'YAHOO','month'=>'2026-12','mode'=>'removed'])->assertRedirect();
        $payroll=app(\App\Services\Ppb\StaffPayroll::class);
        self::assertSame(23000,$payroll->staff('2026-11')[1]['total']);
        self::assertSame(22000,$payroll->staff('2026-12')[1]['total']);
        self::assertSame(25800,$payroll->staff('2027-01')[1]['total']);
        self::assertArrayHasKey('YAHOO',$payroll->columns('2027-01'));
        self::assertSame(26000,$payroll->staff('2027-02')[1]['total']);
        self::assertEmpty($payroll->columns('2027-02'));
        $this->post($url.'/staff/1',['month'=>'2027-02','base'=>0,'extras'=>[1=>1]])->assertStatus(409);
        $this->post($url.'/staff/1',['month'=>'2026-10','base'=>0])->assertNotFound();
        $this->staff(owner:false);
        $this->get($url.'/staff/1/labor?month=2026-11')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_people_management_is_separate_from_schedule_and_line(): void
    {
        $this->payroll();
        $this->staff();
        $url=self::HOST.'/admin/analysts';
        $person=['name'=>'林秀英','category'=>'admin','first_month'=>'2026-11'];
        $this->post($url.'/staff',$person)->assertRedirect();
        $this->get($url.'?category=admin')->assertOk()->assertSee('人員管理')->assertSee('林秀英')
            ->assertDontSee('data-schedule-url')->assertDontSee('分析師綁定總覽');
        $this->post($url.'/staff/1',['last_month'=>'2026-12']+$person)->assertRedirect();
        $this->assertDatabaseHas('ppb_staff',['last_month'=>'2026-12']+$person);
        $this->staff(manage:false);
        $this->post($url.'/staff',$person)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_both_create_forms_land_on_the_exact_directory_row_without_month_filtering(): void
    {
        $this->payroll();
        $this->actor(schedules:true);
        $directory=self::HOST.'/admin/analysts';
        $payroll=self::HOST.'/admin/rating/payroll/staff';
        foreach (['admin'=>['廖韋倫','邵瑞峰'],'temporary'=>['莊易霖','黃浩霖']] as $category=>$names) {
            foreach ([$payroll,$directory.'/staff'] as $index=>$url) {
                $name=$names[$index];
                $response=$this->post($url,compact('category','name')+['first_month'=>'2026-10']);
                $id=DB::table('ppb_staff')->where(compact('category','name'))->sole()->id;
                $response->assertRedirect($directory.'?category='.$category.'#staff-'.$id);
                $page=$this->get($directory.'?category='.$category)->assertOk();
                $page->assertSee('id="staff-'.$id.'"',false)->assertSee('<td>'.$name.'</td>',false);
                $this->get($directory.'?category='.($category==='admin'?'temporary':'admin'))->assertDontSee($name);
            }
            $page->assertSeeInOrder(array_reverse($names));
        }
        $this->assertDatabaseCount('ppb_staff',4);
        $this->assertDatabaseCount('ppb_staff_pay',0);
        Http::assertNothingSent();
    }

    public function test_staff_saves_join_labor_list_once_per_month_without_colliding_with_analysts(): void
    {
        $this->payroll();
        $base=self::HOST.'/admin/labor-reports';
        $url=self::HOST.'/admin/rating/payroll/staff';
        DB::table('ppb_salary_documents')->insert(['analyst_id'=>7,'salary_month'=>'2026-11','created_by_account_id'=>71,
            'pdf_path'=>'salary.pdf','pdf_sha256'=>str_repeat('1',64),'filename'=>'salary.pdf','snapshot_json'=>'{}',
            'revision'=>3,'send_status'=>'not_sent','created_at'=>now(),'updated_at'=>now()]);
        foreach ([7=>['admin','廖韋倫'],8=>['temporary','莊易霖']] as $id=>[$category,$name]) {
            DB::table('ppb_staff')->insert(compact('id','category','name')+['first_month'=>'2026-10']);
            $this->get($base)->assertDontSee('data-staff-id="'.$id.'"',false);
            $this->post($url.'/'.$id,['month'=>'2026-10','base'=>1200])->assertRedirect();
            $this->post($url.'/'.$id,['month'=>'2026-11','base'=>1100])->assertRedirect();
            $this->post($url.'/'.$id,['month'=>'2026-11','base'=>1250])->assertRedirect();
        }
        $page=$this->get($base)->assertOk()->assertSee('廖韋倫')->assertSee('莊易霖');
        self::assertSame(['2026-11','2026-10'],$page->viewData('months')->all());
        self::assertSame(3,$page->viewData('documents')->total());
        self::assertSame(2,$this->get($base.'?month=2026-10')->viewData('documents')->total());
        $doc=new \DOMDocument; @$doc->loadHTML($page->getContent()); $x=new \DOMXPath($doc);
        self::assertSame(1,$x->query('//tr[@data-analyst-id="7"]//form')->length);
        foreach ([7,8] as $id) {
            $row='//tr[@data-staff-id="'.$id.'"]';
            self::assertSame(0,$x->query($row.'//form')->length);
            self::assertSame(2,$x->query($row.'//a[@data-labor-preview]')->length);
            self::assertSame(4,$x->query($row.'//a')->length);
            foreach ($x->query($row.'//a') as $link) {
                $preview=$link->hasAttribute('data-labor-preview');
                $response=$this->get($link->getAttribute('href'))->assertOk()->assertHeader('content-type','application/pdf')
                    ->assertHeader('X-Frame-Options',$preview?'SAMEORIGIN':'DENY');
                self::assertStringStartsWith($preview?'inline;':'attachment;',$response->headers->get('Content-Disposition'));
            }
        }
        $this->get($base.'/staff/7/labor/preview?month=2026-12')->assertNotFound();
        $this->staff(owner:false);
        $this->get($base.'/staff/7/reward/preview?month=2026-11')->assertForbidden();
        Http::assertNothingSent();
    }
}
