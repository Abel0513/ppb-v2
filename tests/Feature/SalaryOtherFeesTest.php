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
    use \Tests\Support\SignerFixture, \Tests\Support\HistoricalZeroDocuments;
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
        $this->setupFees(0);$docs=app(SalaryDocuments::class);$id=$this->historicalZeroPair();$salary=$docs->row($id);$report=DB::table('ppb_labor_reports')->sole();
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
        $this->post(self::HOST.'/admin/labor-reports/salary/create-all',['confirmed'=>1])->assertRedirect()->assertSessionHas('status',fn($s)=>str_contains($s,'成功 1，失敗 0')&&str_contains($s,'勞報內容相同')&&str_contains($s,'薪資為 0 略過 1 人：子乃花'));
        self::assertSame(1,DB::table('ppb_salary_documents')->count());self::assertSame(1,DB::table('ppb_labor_reports')->count());
        $this->get(self::HOST.'/labor-sign/document')->assertOk();$this->postJson(self::HOST.'/labor-sign/open',['sign_token'=>$token])->assertOk();
        self::assertTrue(Storage::disk('labor_private')->exists($salary->pdf_path));self::assertTrue(Storage::disk('labor_private')->exists($report->blank_path));Http::assertNothingSent();
    }
    public function test_explicit_regeneration_preserves_signed_pair_and_retains_previous_signature_when_waiting_for_resign(): void
    {
        $this->setupFees(0);
        $this->completeSigner();
        // PR #318 requires an event for every signature; also support this PR's pre-#318 checkout.
        $signatureEvents=database_path('migrations/2026_12_27_000039_create_ppb_labor_signature_events.php');
        if(is_file($signatureEvents)&&!Schema::hasTable('ppb_labor_signature_events'))(require $signatureEvents)->up();
        $docs=app(SalaryDocuments::class);$id=$this->historicalZeroPair();$hash=str_repeat('b',64);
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
        $this->setupFees(0);
        (require database_path('migrations/2026_12_29_000045_create_ppb_rating_month_completions.php'))->up();
        \App\Services\Ppb\Evaluation\RatingMonthCompletion::record('2026-12', 71);
        $this->add('TSAN',5000,false);$this->add('1234',3333);$docs=app(SalaryDocuments::class);$id=$docs->create(7,71,'2026-11');DB::table('ppb_labor_reports')->delete();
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

    public function test_cleanup_only_zeroes_administrative_base_across_months(): void
    {
        $this->payroll();
        $this->add('累計短文',250);
        $fees=DB::table('ppb_salary_other_fees')->get()->all();
        $extras='{"行政費":500,"證照班":-100}';
        foreach([1=>'admin',2=>'temporary'] as $id=>$category){
            DB::table('ppb_staff')->insert(compact('id','category')+['name'=>$id===1?'陳羽潔':'張志宏','first_month'=>'2026-10']);
            foreach(['2026-10'=>30000,'2026-11'=>31000] as $month=>$amount){
                DB::table('ppb_staff_pay')->insert(['staff_id'=>$id,'salary_month'=>$month,
                    'base_amount'=>$amount,'extras'=>$extras,'updated_by_account_id'=>71]);
            }
        }
        $payroll=app(\App\Services\Ppb\StaffPayroll::class);
        self::assertSame(400,$payroll->staff('2026-11')[1]['total']);
        $cleanup=require database_path('migrations/2026_12_29_000042_clear_admin_fixed_salary.php');
        $cleanup->up();
        $cleanup->up();
        $this->assertDatabaseCount('ppb_staff',2);
        $this->assertDatabaseCount('ppb_staff_pay',4);
        foreach(['2026-10'=>30000,'2026-11'=>31000] as $month=>$amount){
            foreach([1=>0,2=>$amount] as $id=>$base){
                $this->assertDatabaseHas('ppb_staff_pay',['staff_id'=>$id,'salary_month'=>$month,
                    'base_amount'=>$base,'extras'=>$extras]);
            }
        }
        self::assertEquals($fees,DB::table('ppb_salary_other_fees')->get()->all());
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
        $this->add('其他加給',60);
        $this->add('累計短文',40);
        foreach(['admin'=>'固定薪資','temporary'=>'勞保薪資'] as $category=>$label){
            $name=$category==='admin'?'陳羽潔':'張志宏';
            $this->post($url.'/staff',compact('name','category')+['first_month'=>'2026-11'])->assertRedirect();
            $id=DB::table('ppb_staff')->where('category',$category)->value('id');
            DB::table('ppb_staff_pay')->insert(['staff_id'=>$id,'salary_month'=>'2026-11',
                'base_amount'=>30000,'extras'=>'{"行政費":500}','updated_by_account_id'=>71]);
            $pay=['month'=>'2026-11','extras'=>[2=>1500]];
            if ($category==='admin') $pay['extras'][1]=500;
            $total=$category==='admin'?'2,000':'32,000';
            $this->post($url.'/staff/'.$id,$pay)->assertRedirect();
            $resp=$this->get($page.'&category='.$category)->assertOk()->assertSee($name)
                ->assertSee('管理薪資欄位')->assertSee('max-width:980px;')
                ->assertSee('data-labor-preview',false)->assertSee('id="laborPdfDialog"',false)
                ->assertSee('新增人員')->assertSee('<strong>'.$total.'</strong>',false)->assertSee('勞報單')->assertSee('報酬單')
                ->assertDontSee($label)->assertDontSee('name="base"',false)
                ->assertSee('<dialog id="payrollColumns"',false)->assertDontSee('<details>',false)
                ->assertSeeInOrder(['class="staff-heading"','</h2>','aria-controls="payrollColumns"'],false);
            if ($category==='admin') {
                $resp->assertSee('<th>行政費</th>',false);
                $this->post($url.'/staff/'.$id,['month'=>'2026-12','base'=>30000])->assertRedirect();
                $this->assertDatabaseHas('ppb_staff_pay',['staff_id'=>$id,'salary_month'=>'2026-12','base_amount'=>0]);
            } else {
                $resp->assertDontSee('<th>行政費</th>',false)->assertDontSee('name="extras[1]"',false);
                $this->post($url.'/staff/'.$id,['month'=>'2026-11','base'=>0,'extras'=>[1=>0]])->assertRedirect();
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
                    foreach(['中華民國運動彩券發展協會','11月份勞務報酬單','行政費','證照班',$total] as $word)self::assertStringContainsString($word,$text);
                    self::assertStringNotContainsString('固定薪資',$text);
                    if($category==='temporary') self::assertStringContainsString('勞保薪資',$text);
                    foreach(['短文分析','長文分析','影音費','遲到','曠職'] as $word)self::assertStringNotContainsString($word,$text);
                }elseif($category==='admin'){
                    self::assertStringContainsString('2,000',$text);
                    self::assertStringNotContainsString('19,999',$text);
                }else{
                    self::assertStringContainsString('19,999',$text);
                    self::assertStringContainsString('12,001',$text);
                }
            }
        }
        $this->assertDatabaseCount('ppb_analysts',$count);
        $sheet=$this->get($page.'&category=sheet')->assertOk()->assertSee('分析師小計')->assertSee('行政人員小計')->assertSee('臨時人員小計')->assertSee('35,800')
            ->assertSee('max-width:980px;')->assertDontSee('管理薪資欄位')
            ->assertDontSee('<th>成員</th>',false)
            ->assertSee(str_repeat('<td>0</td>',6),false)->assertSee(str_repeat('<td></td>',6),false);
        foreach(['分析師','行政人員','臨時人員'] as $label) {
            $sheet->assertSee('<tr><th scope="col">'.$label.'</th><th scope="col">短文分析</th><th scope="col">遲到</th><th scope="col">曠職</th><th scope="col">長文分析</th><th scope="col">影音費</th><th scope="col">其他</th><th scope="col">行政費</th><th scope="col">當月總結</th></tr>',false);
        }
        $summary=$sheet->viewData('sheet');
        self::assertSame(500,$summary['grand']['其他']);
        self::assertSame(1500,$summary['grand']['行政費']);
        foreach (['分析師','行政人員','臨時人員'] as $group) {
            self::assertSame(500,$summary['totals'][$group]['行政費']);
        }
        self::assertSame(1800,$summary['totals']['分析師']['當月總結']);
        self::assertSame(2000,$summary['totals']['行政人員']['當月總結']);
        self::assertSame(32000,$summary['totals']['臨時人員']['當月總結']);
        $next=$this->get(self::HOST.'/admin/rating/salary/page?month=2026-12&category=sheet')->assertOk()->viewData('sheet');
        self::assertContains('行政費',$next['headers']);
        self::assertSame(0,$next['grand']['行政費']);
        self::assertNotContains('證照班',$next['headers']);
        self::assertSame(30800,$next['grand']['當月總結']);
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

    public function test_sheet_shows_saved_admin_fee_and_zeroes_without_adding_it_to_salary_again(): void
    {
        $this->payroll();
        $url=self::HOST.'/admin/rating/payroll';
        $this->post($url.'/columns',['month'=>'2026-11','title'=>'行政費','mode'=>'once'])->assertRedirect();
        foreach (['admin'=>'陳慧娟','temporary'=>'莊易霖'] as $category=>$name) {
            $this->post($url.'/staff',compact('category','name')+['first_month'=>'2026-11'])->assertRedirect();
        }
        $this->post($url.'/staff/1',['month'=>'2026-11','extras'=>[1=>6]])->assertRedirect();
        $page=$this->get(self::HOST.'/admin/rating/salary/page?month=2026-11&category=sheet')->assertOk();
        $page->assertSee('<table class="salary-sheet">',false)->assertDontSee('管理薪資欄位');
        $html=preg_replace('/>\s+</u','><',$page->getContent());
        $dom=new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath=new \DOMXPath($dom);
        $other=$xpath->query('//table[@class="salary-sheet"]/tbody[1]/tr[td[1]="子乃花"]/td[7]');
        self::assertSame(1,$other->length);
        self::assertSame('0',trim($other->item(0)->textContent));
        foreach (['陳慧娟','行政人員小計'] as $label) {
            self::assertStringContainsString('<td>'.$label.'</td>'.str_repeat('<td>0</td>',6).'<td>6</td><td>6</td>',$html);
        }
        $sheet=$page->viewData('sheet');
        foreach ($sheet['groups'] as $rows) {
            foreach ($rows as $row) {
                self::assertSame($row['name']==='陳慧娟'?6:0,$row['values']['行政費']);
            }
        }
        self::assertSame(6,$sheet['grand']['行政費']);
        self::assertSame(806,$sheet['grand']['當月總結']);
        Http::assertNothingSent();
    }

    public function test_fixed_columns_can_be_retired_without_losing_backdated_or_later_pay(): void
    {
        $this->payroll();
        $url=self::HOST.'/admin/rating/payroll';
        $this->post($url.'/staff',['name'=>'林秀英','category'=>'temporary','first_month'=>'2026-11'])->assertRedirect();
        $this->post($url.'/columns',['title'=>'YAHOO','month'=>'2026-11','mode'=>'once'])->assertRedirect();
        $this->post($url.'/columns',['title'=>'YAHOO','month'=>'2026-11','mode'=>'fixed'])->assertRedirect();
        foreach(['2026-11'=>22000,'2027-01'=>26000] as $month=>$amount){
            DB::table('ppb_staff_pay')->insert(['staff_id'=>1,'salary_month'=>$month,'base_amount'=>$amount,
                'extras'=>'{}','updated_by_account_id'=>71]);
        }
        $this->post($url.'/staff/1',['month'=>'2026-11','extras'=>[1=>1000]])->assertRedirect();
        $this->post($url.'/staff/1',['month'=>'2027-01','extras'=>[1=>-200]])->assertRedirect();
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
            $title=$category==='admin'?'行政人員':'臨時人員';
            $page->assertSeeInOrder(['<div class="card">','<nav class="staff-tabs"','</nav>',
                '<h2 class="card-title">'.$title.'</h2>','aria-controls="create-staff"','<dialog class="staff-modal" id="create-staff"','新增人員','</dialog>'],false);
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
        DB::table('ppb_staff_pay')->where('salary_month','2026-11')->update(['extras'=>'{"行政費":600}']);
        $page=$this->get($base)->assertOk()->assertSee('廖韋倫')->assertSee('莊易霖');
        self::assertSame(['2026-11','2026-10'],$page->viewData('months')->all());
        foreach (['分析師','行政人員','臨時人員'] as $group) {
            $page->assertSee('<tr class="labor-group"><th>'.$group.'</th><th>月份</th><th>建立時間</th><th>發送狀態</th><th>簽名狀態</th><th>操作</th></tr>',false);
        }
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
    public function test_analyst_months_close_at_500_without_double_counting(): void
    {
        $this->setupFees(0);
        // Isolate the monthly fees from the January long assignment in LineAdminFixture.
        DB::table('ppb_assignments')->where('current_analyst_id',7)->where('kind','long')->update(['status'=>'cancelled']);
        (require database_path('migrations/2026_12_29_000044_create_payroll_months.php'))->up();
        $docs=app(SalaryDocuments::class);
        foreach (['2026-10'=>[90,90],'2026-11'=>[6,6],'2026-12'=>[100,100],'2027-01'=>[200,300],'2027-02'=>[200,500],'2027-03'=>[10,10]] as $month=>[$amount,$expected]) {
            $this->add('獎金',$amount,true,$month);
            $id=$docs->create(7,71,$month);
            self::assertSame($id,$docs->create(7,71,$month));
            $this->assertDatabaseHas('ppb_payroll_months',['kind'=>'analyst','person_id'=>7,'salary_month'=>$month,'accrued'=>$expected,
                'first_month'=>$month<'2026-12'||$month==='2027-03'?$month:'2026-12']);
            $this->assertDatabaseCount('ppb_labor_reports',$month<'2027-02'?0:1);
            if ($month==='2027-01') {
                $pdf=(new Process(['pdftotext','-raw',$docs->file($docs->row($id)),'-']))->mustRun()->getOutput();
                self::assertStringContainsString('勞報累計2026-12至2027-01',preg_replace('/\s+/u','',$pdf));
            }
        }
        $text=(new Process(['pdftotext','-raw',$docs->file($docs->row($id)),'-']))->mustRun()->getOutput();
        self::assertStringContainsString('勞報累計', $text);
        $report=DB::table('ppb_labor_reports')->sole();
        self::assertSame('2027-02',$report->salary_month);
        self::assertSame(500,json_decode($report->settlement_json,true)['total']);
        Http::assertNothingSent();
    }

    public function test_staff_carry_controls_public_menu_and_reports_for_both_categories(): void
    {
        $this->staffLinks();
        $url=self::HOST.'/admin/rating/payroll';
        $this->post($url.'/columns',['title'=>'津貼','month'=>'2026-12','mode'=>'fixed'])->assertRedirect();
        foreach ([7,8] as $staff) {
            DB::table('ppb_staff_pay')->where('staff_id',$staff)->update(['base_amount'=>0,'extras'=>'{"行政費":6}']);
            foreach (['2026-12'=>[100,100],'2027-01'=>[200,300],'2027-02'=>[200,500],'2027-03'=>[10,10]] as $month=>[$amount,$expected]) {
                $this->post("$url/staff/$staff",['month'=>$month,'extras'=>[1=>$amount]])->assertRedirect()->assertSessionHasNoErrors();
                $this->assertDatabaseHas('ppb_payroll_months',['kind'=>'staff','person_id'=>$staff,'salary_month'=>$month,
                    'accrued'=>$expected,'first_month'=>$month==='2027-03'?$month:'2026-12']);
                $token=parse_url($this->postJson(self::HOST."/admin/labor-reports/staff/$staff/issue",['month'=>$month,'delivery'=>'copy'])->assertOk()->json('url'),PHP_URL_FRAGMENT);
                $reply=$this->postJson(self::HOST.'/labor-report/staff/open',compact('token'))->assertOk();
                self::assertSame($expected===500?['reward','labor','sign']:['reward'],array_keys($reply->json('urls')));
                $labor=self::HOST.'/labor-report/staff/'.$reply->json('resume').'/labor';
                if ($expected===500) $this->get($labor)->assertOk();
                else $this->get($labor)->assertForbidden();
            }
        }
        Http::assertNothingSent();
    }

    public function test_signed_november_six_dollars_stay_archived_and_do_not_close_december_at_494(): void
    {
        $this->staffLinks();
        DB::table('ppb_staff_pay')->where('staff_id',7)->update(['extras'=>'{"行政費":6}']);
        $docs=app(\App\Services\Ppb\Labor\StaffDocuments::class);
        $row=$docs->row(7,'2026-11');
        unset($row['carry']); // The signed November document predates the carry ledger.
        $path='staff-signed/november.pdf';
        $bytes='%PDF-1.4 signed November archive';
        Storage::disk('labor_private')->put($path,$bytes);
        DB::table('ppb_staff_document_links')->insert(['staff_id'=>7,'salary_month'=>'2026-11',
            'actor_id'=>71,'content_hash'=>$docs->fingerprint($row,'2026-11'),'expires_at'=>now()->addDays(7),
            'signed_path'=>$path,'signed_at'=>now()]);
        $before=DB::table('ppb_staff_document_links')->sole();
        $url=self::HOST.'/admin/rating/payroll';
        $this->post($url.'/columns',['title'=>'行政費','month'=>'2026-12','mode'=>'fixed'])->assertRedirect();
        $this->post($url.'/staff/7',['month'=>'2026-12','extras'=>[1=>494]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ppb_payroll_months',['kind'=>'staff','person_id'=>7,'first_month'=>'2026-12','salary_month'=>'2026-12','accrued'=>494]);
        $this->assertDatabaseMissing('ppb_payroll_months',['kind'=>'staff','person_id'=>7,'salary_month'=>'2026-11']);
        $base=self::HOST.'/admin/labor-reports/staff/7';
        $this->get($base.'/labor/preview?month=2026-12')->assertStatus(422);
        self::assertSame($bytes,$this->get($base.'/labor/preview?month=2026-11')->assertOk()->getContent());
        self::assertEquals($before,DB::table('ppb_staff_document_links')->sole());
        $pdf=$this->get($base.'/reward/preview?month=2026-12')->assertOk()->getContent();
        $text=(new Process(['pdftotext','-raw','-','-'],null,null,$pdf))->mustRun()->getOutput();
        self::assertStringContainsString('勞報累計2026-12至2026-12',preg_replace('/\s+/u','',$text));
        self::assertStringNotContainsString('2026-11',$text);
        Http::assertNothingSent();
    }

    public function test_bundle_uses_current_signed_pdfs_across_all_pages_and_roles(): void
    {
        $this->staffLinks();
        (require database_path('migrations/2026_12_27_000039_create_ppb_labor_signature_events.php'))->up();
        config(['ppb_labor.sheet_amount_limit'=>4000]);
        $this->add('行政費',800);
        $this->completeSigner();
        $docs=app(SalaryDocuments::class);
        $docs->create(7,71,'2026-11');
        $hash=str_repeat('b',64);
        DB::table('ppb_labor_reports')->update(['token_hash'=>$hash,'sent_at'=>now(),'expires_at'=>now()->addDays(7)]);
        $pen=['strokes'=>[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]];
        app(\App\Services\Ppb\Labor\LaborReports::class)->sign(['id'=>DB::table('ppb_labor_reports')->sole()->id,'hash'=>$hash],$pen['strokes']);
        $base=self::HOST.'/admin/labor-reports';
        foreach ([7,8] as $staff) {
            $this->completeSigner('staff', $staff);
            $url=$this->postJson("$base/staff/$staff/issue",['month'=>'2026-11','delivery'=>'copy'])->assertOk()->json('url');
            $open=$this->postJson(self::HOST.'/labor-report/staff/open',['token'=>parse_url($url,PHP_URL_FRAGMENT)])->assertOk();
            $page=$this->get($open->json('urls.sign'))->assertOk();
            preg_match('/data-submit="([^"]+)"/',$page->getContent(),$match);
            $this->postJson($match[1],$pen)->assertOk();
        }
        // Force the temporary worker onto another page. Only one of the extra staff needs a signature.
        foreach(range(10,29) as $id){
            DB::table('ppb_staff')->insert(['id'=>$id,'category'=>'admin','name'=>'王'.$id,'first_month'=>'2026-10']);
            DB::table('ppb_staff_pay')->insert(['staff_id'=>$id,'salary_month'=>'2026-11','base_amount'=>0,
                'extras'=>$id===29?'{"行政費":600}':'{}','updated_by_account_id'=>71]);
        }
        $this->get($base.'?month=2026-11')->assertOk()->assertSee('合併所有勞報單');
        $url=$base.'/bundle?month=2026-11';
        $this->getJson($url)->assertExactJson(['count'=>3,'pending'=>['行政人員 王29']]);
        $bytes=$this->get($url.'&download=1')->assertOk()->assertHeader('content-type','application/pdf')->getContent();
        $info=(new Process(['pdfinfo','-'],null,null,$bytes))->mustRun()->getOutput();
        self::assertMatchesRegularExpression('/Pages:\s+4\b/',$info);
        $text=preg_replace('/\s+/u','',(new Process(['pdftotext','-','-'],null,null,$bytes))->mustRun()->getOutput());
        self::assertStringContainsString('陳慧娟',$text);
        self::assertStringContainsString('莊易霖',$text);
        $this->getJson($base.'/bundle?month=2026-10&download=1')->assertStatus(422);
        DB::table('ppb_staff_pay')->where('staff_id',7)->update(['extras'=>'{"行政費":700}']);
        $this->getJson($url)->assertJsonPath('count',2)->assertJsonFragment(['pending'=>['行政人員 陳慧娟','行政人員 王29']]);
        $this->staff(owner:false);
        $this->getJson($url.'&download=1')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_admin_names_show_only_positive_current_carry_in_labor_and_salary_tabs(): void
    {
        $this->staffLinks();
        $month='2026-12';
        $this->add('其他費用',800,true,$month);
        app(SalaryDocuments::class)->create(7,71,$month);
        foreach ([7=>300,8=>500] as $id=>$amount) {
            DB::table('ppb_staff_pay')->insert(['staff_id'=>$id,'salary_month'=>$month,
                'base_amount'=>0,'extras'=>json_encode(['津貼'=>$amount]),'updated_by_account_id'=>71]);
        }
        $url=self::HOST.'/admin/rating/salary/page?month='.$month;
        $labor=$this->get(self::HOST.'/admin/labor-reports?month='.$month)->assertOk()->assertDontSee('勞報累計');
        foreach (['analyst'=>'元 (累計 1,200，本期結清)','admin'=>'陳慧娟 (累計 300，未滿 500 元，結轉下月)','temporary'=>'莊易霖 (累計 500，本期結清)'] as $category=>$label) {
            $labor->assertSee($label);
            $tab=$this->get($url.'&category='.$category)->assertOk()->assertDontSee('勞報累計');
            self::assertStringContainsString($label,preg_replace('/\s+/u',' ',strip_tags($tab->getContent())));
        }
        $this->get($url.'&category=sheet')->assertOk()->assertDontSee('(累計');
        $this->get(self::HOST.'/admin/labor-reports?month=2026-11')->assertDontSee('(累計');
        DB::table('ppb_staff_pay')->where('staff_id',7)->where('salary_month',$month)->update(['extras'=>'{}']);
        $this->get($url.'&category=admin')->assertOk()->assertDontSee('(累計');
        Http::assertNothingSent();
    }

    public function test_unused_staff_can_be_deleted_from_directory_and_all_payroll_months(): void
    {
        $this->staffLinks();
        $directory=self::HOST.'/admin/analysts';
        $salary=self::HOST.'/admin/rating/salary/page';
        foreach (['admin'=>'廖韋倫','temporary'=>'黃浩霖'] as $category=>$name) {
            $this->post($directory.'/staff',compact('category','name')+['first_month'=>'2026-10'])->assertRedirect();
            $id=DB::table('ppb_staff')->where(compact('category','name'))->sole()->id;
            $list=$directory.'?category='.$category;
            $page=$this->get($list)->assertOk()->assertSee($name)->assertSee('確定要刪除')->assertSee('刪除');
            $dom=new \DOMDocument;
            @$dom->loadHTML($page->getContent());
            $xpath=new \DOMXPath($dom);
            $form=$xpath->query('//tr[@id="staff-'.$id.'"]//form[.//button[@class="link staff-delete"]]')->item(0);
            self::assertNotNull($form);
            $data=[];
            foreach ($xpath->query('.//input',$form) as $field) $data[$field->getAttribute('name')]=$field->getAttribute('value');
            self::assertSame('DELETE',$data['_method']);
            self::assertNotEmpty($data['_token']);
            foreach ([$category,'sheet'] as $tab) {
                $this->get("$salary?month=2026-11&category=$tab")->assertOk()->assertSee($name);
            }
            $this->post($form->getAttribute('action'),$data)->assertRedirect($list)->assertSessionHasNoErrors();
            $this->assertDatabaseMissing('ppb_staff',['id'=>$id]);
            $this->get($list)->assertDontSee($name);
            foreach (['2026-11','2027-04'] as $month) {
                foreach ([$category,'sheet'] as $tab) {
                    $this->get("$salary?month=$month&category=$tab")->assertOk()->assertDontSee($name);
                }
            }
        }
        Http::assertNothingSent();
    }

    public function test_staff_delete_rejects_missing_permissions_csrf_and_analyst_or_mismatched_category(): void
    {
        $this->payroll();
        $url=self::HOST.'/admin/analysts';
        DB::table('ppb_staff')->insert(['id'=>7,'name'=>'廖韋倫','category'=>'admin','first_month'=>'2026-10']);
        $analyst=DB::table('ppb_analysts')->find(7);
        $this->staff(manage:false,owner:false);
        $this->get($url.'?category=admin')->assertOk()->assertDontSee('staff-delete">',false);
        $this->delete("$url/staff/7",['category'=>'admin'])->assertForbidden();
        $this->staff(owner:false);
        $this->get($url)->assertOk()->assertDontSee('staff-delete">',false);
        $this->deleteJson("$url/staff/7",['category'=>'analyst'])->assertUnprocessable();
        $this->deleteJson("$url/staff/7",['category'=>'temporary'])->assertNotFound();
        $this->deleteJson("$url/staff/8",['category'=>'admin'])->assertNotFound();
        $this->app->instance('env','local');
        try {
            $this->deleteJson("$url/staff/7",['category'=>'admin'])->assertStatus(419);
        } finally {
            $this->app->instance('env','testing');
        }
        $this->assertDatabaseHas('ppb_staff',['id'=>7]);
        $this->delete("$url/staff/7",['category'=>'admin'])->assertRedirect()->assertSessionHasNoErrors();
        self::assertEquals($analyst,DB::table('ppb_analysts')->find(7));
        Http::assertNothingSent();
    }

    public function test_staff_delete_preserves_pay_document_and_monthly_history_and_releases_only_unused_contacts(): void
    {
        $this->staffLinks();
        $url=self::HOST.'/admin/analysts';
        foreach ([9,10,11] as $id) {
            DB::table('ppb_staff')->insert(['id'=>$id,'name'=>'林'.$id,'category'=>'admin','first_month'=>'2026-10']);
        }
        DB::table('ppb_staff_document_links')->insert(['staff_id'=>9,'salary_month'=>'2026-11','actor_id'=>71,
            'content_hash'=>str_repeat('a',64),'expires_at'=>now()->subDay(),'sent_at'=>now(),'signed_at'=>now(),'signed_path'=>'old.pdf']);
        $period=['salary_month'=>'2026-12','first_month'=>'2026-12','amount'=>100,'accrued'=>100];
        \App\Services\Ppb\Labor\PayrollMonths::record('staff',10,$period);
        \App\Services\Ppb\Labor\PayrollMonths::record('analyst',11,$period);
        $this->contact(1,'d','慧娟','resolved');
        $this->contact(2,'e','易霖','resolved');
        DB::table('ppb_line_pending_contacts')->where('id',1)->update(['staff_id'=>7]);
        DB::table('ppb_line_pending_contacts')->where('id',2)->update(['staff_id'=>11]);
        foreach ([7=>'admin',8=>'temporary',9=>'admin',10=>'admin'] as $id=>$category) {
            $this->delete("$url/staff/$id",compact('category'))->assertRedirect("$url?category=$category")
                ->assertSessionHasErrors('staff');
            $this->withCookie(config('session.cookie'),session()->getId())->get("$url?category=$category")->assertOk()->assertSee('無法刪除')->assertSee('設定「最後計薪月」');
            $this->assertDatabaseHas('ppb_staff',['id'=>$id]);
        }
        $this->assertDatabaseCount('ppb_staff_pay',2);
        $this->assertDatabaseHas('ppb_staff_document_links',['staff_id'=>9,'signed_path'=>'old.pdf']);
        $this->assertDatabaseHas('ppb_line_pending_contacts',['id'=>1,'staff_id'=>7,'status'=>'resolved']);
        $this->staff(owner:false);
        $this->delete("$url/staff/11",['category'=>'admin'])->assertSessionHasErrors('staff');
        $this->staff();
        $this->delete("$url/staff/11",['category'=>'admin'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('ppb_staff',['id'=>11]);
        $this->assertDatabaseHas('ppb_line_pending_contacts',['id'=>2,'staff_id'=>null,'status'=>'pending']);
        $this->assertDatabaseHas('ppb_payroll_months',['kind'=>'analyst','person_id'=>11]);
        Http::assertNothingSent();
    }

    private function staffLinks(): void
    {
        $this->payroll();
        (require database_path('migrations/2026_12_29_000043_add_staff_line_and_document_links.php'))->up();
        (require database_path('migrations/2026_12_29_000044_create_payroll_months.php'))->up();
        foreach ([7=>['admin','陳慧娟'],8=>['temporary','莊易霖']] as $id=>[$category,$name]) {
            DB::table('ppb_staff')->insert(compact('id','category','name')+['first_month'=>'2026-10']);
            DB::table('ppb_staff_pay')->insert(['staff_id'=>$id,'salary_month'=>'2026-11',
                'base_amount'=>5000,'extras'=>'{"行政費":500}','updated_by_account_id'=>71]);
        }
        $this->actor(schedules:true);
    }

    public function test_signed_base_reaches_salary_html_and_progressive_summary_before_flooring(): void
    {
        $this->setupFees(0);
        $service = Mockery::mock(EvaluationService::class);
        $service->shouldReceive('loadLocal')->andReturnUsing(function ($subject, $month) {
            $total = $month === '2026-11' ? -400 : 0;
            return ['current'=>['level'=>1,'salary'=>['short'=>0,'long'=>0,'video'=>0,'late'=>-100,'absent'=>-300,'total'=>$total],
                'view'=>['total_score'=>75],'rating'=>['total_score'=>75],'performance'=>[],'next_rating'=>['rating_level'=>1]],
                'history'=>array_fill(0,3,['rating'=>['total_score'=>75]])];
        });
        $this->app->instance(EvaluationService::class, $service);
        foreach (['2026-11'=>-100, '2026-12'=>0] as $month=>$total) {
            $this->add('行政費', 300, true, $month);
            $page = $this->get(self::HOST.'/admin/rating/salary/page?month='.$month)->assertOk();
            $page->assertSee('const zeroFloor = '.($month === '2026-11' ? 'false' : 'true'), false)
                ->assertSee('total_salary:salaryTotal(row)', false);
            $row = $page->viewData('list')[0];
            self::assertSame(-400, $row['signed_base']);
            self::assertSame($total, $row['total_salary']);
            $this->getJson(self::HOST.'/admin/rating/summary/legacy/4?month='.$month)
                ->assertOk()->assertJsonPath('cells.signed_base', -400);
            if ($dir = getenv('PPB_TEST_RATING_HTML_DIR')) {
                file_put_contents($dir.'/salary-'.$month.'.html', $page->getContent());
            }
        }
    }

    public function test_negative_pay_floor_after_fees_preserves_deductions_and_november(): void
    {
        $this->staffLinks();
        $template = app(SalaryRewardTemplate::class);
        $details = array_fill_keys(['short','long','video','absence'], ['rows'=>[]]);
        $details['short']['rows'][] = ['gameNo'=>'G1','gameDate'=>'12/01','matchup'=>'A@B','type'=>'兩路盤','result'=>'勝','basePay'=>100,'targetPay'=>80];
        foreach (['遲到'=>-100,'曠職'=>-300] as $type=>$amount) {
            $details['absence']['rows'][] = ['date'=>'12/01','gameNo'=>'G1','matchup'=>'A@B','type'=>$type,'deductAmount'=>$amount];
        }
        foreach (['2026-11'=>-220, '2026-12'=>0] as $month=>$expected) {
            $data = $template->data('羽羽', $month, $details);
            self::assertSame($expected, $template->grandTotal($data));
            self::assertStringContainsString('<tr class="summary-total"><td>總合計</td><td class="text-right">'.$expected.'</td>', $template->render($data));
            self::assertSame($expected, $template->laborTotal($data));
            $row = ['member_name'=>'羽羽','short_analysis'=>180,'late_amount'=>-100,'absent_amount'=>-300,
                'video_fee'=>0,'long_analysis'=>0,'admin_fee'=>0,'total_salary'=>$expected];
            $salary = fn ($other) => app(SalaryOtherFees::class)->salaryRow($row, ['type'=>'v2','id'=>7], $other, $month);
            $sheet = app(\App\Services\Ppb\StaffPayroll::class)->sheet([$salary(0)], []);
            self::assertSame(-300, $sheet['grand']['曠職']);
            self::assertSame(-100, $sheet['grand']['遲到']);
            self::assertSame($expected, $sheet['totals']['分析師']['當月總結']);
            self::assertSame($expected, $sheet['grand']['當月總結']);
            self::assertSame(80, $salary(300)['total_salary']);
            $data['other_fees'][] = ['title'=>'其他', 'amount'=>300, 'include_in_labor'=>false];
            self::assertSame(80, $template->grandTotal($data));
            self::assertSame($expected, $template->laborTotal($data));
        }
        $period = \App\Services\Ppb\Labor\PayrollMonths::period('analyst', 7, '2026-12', -220);
        self::assertSame(0, $period['accrued']);
        \App\Services\Ppb\Labor\PayrollMonths::record('analyst', 7, $period);
        self::assertSame(500, \App\Services\Ppb\Labor\PayrollMonths::period('analyst', 7, '2027-01', 500)['accrued']);
        $carry = \App\Services\Ppb\Labor\PayrollMonths::period('analyst', 8, '2026-12', 300);
        \App\Services\Ppb\Labor\PayrollMonths::record('analyst', 8, $carry);
        self::assertSame(300, \App\Services\Ppb\Labor\PayrollMonths::period('analyst', 8, '2027-01', -220)['accrued']);
    }

    public function test_nonpositive_staff_pay_disables_on_demand_documents_and_links_for_both_categories(): void
    {
        $this->staffLinks();
        DB::table('ppb_staff_pay')->update(['base_amount'=>0, 'extras'=>'{}']);
        DB::table('ppb_staff_pay')->where('staff_id',8)->update(['extras'=>'{"調整":-10}']);
        $base=self::HOST.'/admin/labor-reports';
        $this->get($base.'?month=2026-11')->assertOk()->assertSee('本月金額為 0，不產生單據')->assertDontSee('產生網址</button>',false);
        foreach ([7=>'admin',8=>'temporary'] as $id=>$category) {
            $this->get(self::HOST."/admin/rating/salary/page?month=2026-11&category=$category")
                ->assertOk()->assertSee('本月金額為 0，不產生單據')->assertDontSee("/payroll/staff/$id/reward");
            foreach (['labor','reward'] as $kind) {
                $this->getJson("$base/staff/$id/$kind/preview?month=2026-11")->assertUnprocessable()
                    ->assertJsonPath('message','本月金額為 0，不產生單據');
                $this->getJson(self::HOST."/admin/rating/payroll/staff/$id/$kind?month=2026-11")->assertUnprocessable();
            }
            $this->postJson("$base/staff/$id/issue",['month'=>'2026-11','delivery'=>'copy'])->assertUnprocessable();
        }
        $this->post("$base/salary/create-all",['confirmed'=>1])->assertRedirect()
            ->assertSessionHas('status',fn($s)=>str_contains($s,'薪資為 0 略過 2 人：陳慧娟、莊易霖'));
        $this->assertDatabaseCount('ppb_staff_document_links',0);
        Http::assertNothingSent();
    }

    public function test_zero_pay_staff_skipped_in_both_batches_and_paid_staff_still_sent(): void
    {
        $this->staffLinks();
        $this->travelTo(CarbonImmutable::parse('2027-01-05', 'Asia/Taipei'));
        (require database_path('migrations/2026_12_29_000045_create_ppb_rating_month_completions.php'))->up();
        DB::table('ppb_analysts')->update(['user_type'=>3]);
        DB::table('ppb_staff')->insert(['id'=>9,'category'=>'admin','name'=>'王怡君','first_month'=>'2026-12']);
        foreach ([7=>'d',8=>'e',9=>'f'] as $id=>$char) {
            DB::table('ppb_staff_pay')->insert(['staff_id'=>$id,'salary_month'=>'2026-12','base_amount'=>0,
                'extras'=>$id===9?'{"行政費":600}':'{}','updated_by_account_id'=>71]);
            $this->contact($id,$char,status:'resolved');
            DB::table('ppb_line_pending_contacts')->where('id',$id)->update(['staff_id'=>$id]);
        }
        $this->mock(\App\Services\Ppb\Line\LineMessaging::class)->shouldReceive('pushPrivateFlex')->once()
            ->with('U'.str_repeat('f',32), Mockery::any())->andReturn(true);
        foreach (['create-all','send-all'] as $action) {
            $this->post(self::HOST.'/admin/labor-reports/salary/'.$action,['confirmed'=>1])->assertRedirect()
                ->assertSessionHas('status',fn($s)=>str_contains($s,'薪資為 0 略過 2 人：陳慧娟、莊易霖'));
        }
        self::assertSame([9], DB::table('ppb_payroll_months')->whereNotNull('sent_at')->pluck('person_id')->all());
        Http::assertNothingSent();
    }

    public function test_batch_sends_staff_cards_only_to_bound_people_with_saved_previous_month_pay(): void
    {
        $this->staffLinks();
        (require database_path('migrations/2026_12_29_000045_create_ppb_rating_month_completions.php'))->up();
        DB::table('ppb_staff')->insert([
            ['id'=>9,'category'=>'admin','name'=>'王怡君','first_month'=>'2026-10'],
            ['id'=>10,'category'=>'temporary','name'=>'李建宏','first_month'=>'2026-10'],
        ]);
        foreach ([9=>'2026-11',10=>'2026-10'] as $id=>$month) {
            DB::table('ppb_staff_pay')->insert(['staff_id'=>$id,'salary_month'=>$month,
                'base_amount'=>0,'extras'=>'{"行政費":600}','updated_by_account_id'=>71]);
        }
        foreach ([7=>'d',8=>'e',10=>'f'] as $id=>$char) {
            $this->contact($id,$char,status:'resolved');
            DB::table('ppb_line_pending_contacts')->where('id',$id)->update(['staff_id'=>$id]);
        }
        $sent=[];
        $this->mock(\App\Services\Ppb\Line\LineMessaging::class)->shouldReceive('pushPrivateFlex')->twice()
            ->andReturnUsing(function ($user,$card) use (&$sent) {
                $sent[$user]=$card['contents']['body']['contents'][0]['text'];
                return true;
            });
        $this->post(self::HOST.'/admin/labor-reports/salary/send-all',['confirmed'=>1,'month'=>'2026-10'])
            ->assertRedirect()
            ->assertSessionHas('status',fn($s)=>str_contains($s,'成功 2') && str_contains($s,'未綁定 LINE 略過 1 人'));
        $this->assertDatabaseCount('ppb_salary_documents',0);
        $this->get(self::HOST.'/admin/labor-reports')->assertOk()->assertSee('id="laborStatusDialog"',false)
            ->assertSee('本月評級尚未更新')->assertSee('行政人員與臨時人員');
        self::assertSame(['U'.str_repeat('d',32)=>'陳慧娟 2026-11 報酬單',
            'U'.str_repeat('e',32)=>'莊易霖 2026-11 報酬單'],$sent);
        self::assertSame([7,8],DB::table('ppb_payroll_months')->where('kind','staff')->whereNotNull('sent_at')
            ->orderBy('person_id')->pluck('person_id')->all());
        Http::assertNothingSent();
    }

    public function test_staff_line_contacts_are_exclusive_and_never_grant_matching_analyst_identity(): void
    {
        $this->staffLinks();
        $pending=app(\App\Services\Ppb\Line\LinePendingContacts::class);
        $before=DB::table('ppb_analysts')->get()->all();
        $first=$this->contact(1,'d','慧娟');
        $next=$this->contact(2,'e','易霖');
        $url=self::HOST.'/admin/line-staff';
        $bind=['category'=>'admin','confirm'=>1,'contact_id'=>1,'contact_revision'=>$pending->version($first)];
        $this->staff(owner:false);
        $this->postJson("$url/7/bind",$bind)->assertForbidden();
        $this->get(self::HOST.'/admin/analysts?category=admin')->assertDontSee('慧娟</option>',false)->assertDontSee('id="staffLine"',false);
        $this->staff();
        $this->postJson("$url/7/bind",$bind)->assertRedirect();
        $this->postJson("$url/8/bind",['category'=>'temporary']+$bind)->assertConflict();
        $page=$this->get(self::HOST.'/admin/analysts?category=admin')->assertOk()->assertSee('換綁')->assertSee('解除綁定')
            ->assertSee('<td data-label="LINE 顯示名稱">慧娟</td>',false)->assertSee('id="edit-staff-7"',false)->assertDontSee('<summary>編輯',false);
        $user='U'.str_repeat('d',32);
        self::assertSame('STAFF_BOUND',app(\App\Services\Ppb\Line\LineWebhook::class)->event($user,[],'event'));
        self::assertNull(app(\App\Services\Ppb\Line\LineBindings::class)->resolve($user));
        $revision=$page->viewData('bindings')[7]['revision'];
        $this->postJson("$url/7/swap",['revision_token'=>$revision,'contact_id'=>2,'contact_revision'=>$pending->version($next)]+$bind)->assertRedirect();
        $this->postJson("$url/7/unbind",['revision_token'=>$revision]+$bind)->assertConflict();
        $this->assertDatabaseHas('ppb_line_pending_contacts',['id'=>1,'staff_id'=>null,'status'=>'pending']);
        $fresh=$pending->version(DB::table('ppb_line_pending_contacts')->find(2));
        $this->postJson("$url/7/unbind",['revision_token'=>$fresh]+$bind)->assertRedirect();
        $this->postJson("$url/8/bind",['category'=>'temporary','contact_revision'=>$pending->version(DB::table('ppb_line_pending_contacts')->find(1))]+$bind)->assertRedirect();
        $this->assertDatabaseHas('ppb_line_pending_contacts',['id'=>1,'staff_id'=>8,'status'=>'resolved']);
        self::assertEquals($before,DB::table('ppb_analysts')->get()->all());
        $issue=self::HOST.'/admin/labor-reports/staff/8/issue';
        $this->postJson($issue,['month'=>'2026-11','delivery'=>'copy'])->assertConflict();
        $list=$this->get(self::HOST.'/admin/labor-reports?month=2026-11')->assertOk()->assertSee('LINE 發送報酬單卡片');
        $sent=[];
        $this->mock(\App\Services\Ppb\Line\LineMessaging::class)->shouldReceive('pushPrivateFlex')->twice()
            ->with($user,Mockery::type('array'))->andReturnUsing(function($recipient,$card)use(&$sent){
                $actions=array_column(array_slice($card['contents']['body']['contents'],1),'action');
                self::assertSame(['查看報酬單','查看勞報單','勞報簽名'],array_column($actions,'label'));
                $sent[]=array_column($actions,'uri');
                return true;
            });
        $revision=$list->viewData('staffDelivery')[8]['revision'];
        for($i=0;$i<2;$i++) $this->postJson($issue,['month'=>'2026-11','delivery'=>'line','confirm'=>1,'contact_revision'=>$revision])->assertRedirect();
        self::assertSame($sent[0],$sent[1]);
        $token=explode('.',parse_url($sent[0][0],PHP_URL_FRAGMENT))[0];
        $public=self::HOST.'/labor-report/staff/open';
        $this->postJson($public,compact('token'))->assertOk();
        $this->postJson("$url/8/unbind",['category'=>'temporary','revision_token'=>$revision,'confirm'=>1])->assertRedirect();
        $this->postJson($public,compact('token'))->assertForbidden();
        Http::assertNothingSent();
    }

    private function laborProfileData(string $name, string $method = 'bank'): array
    {
        return ['name'=>$name,'phone'=>'0912345678','identity_number'=>'A123456789',
            'registered_address'=>'臺北市戶籍路一號','mailing_address'=>'臺北市通訊路二號',
            'account'=>$method === 'bank' ? '銀行帳號123' : '', 'payment_method'=>$method,'nationality'=>'domestic'];
    }

    public function test_staff_labor_details_use_private_staff_routes_and_the_shared_pdf_for_both_categories(): void
    {
        $this->staffLinks();
        $migration = require database_path('migrations/2026_12_31_000047_create_ppb_staff_labor_details.php');
        $migration->up();
        $migration->down();
        $migration->up();
        (require database_path('migrations/2026_12_26_000036_create_ppb_analyst_labor_details.php'))->up();
        $read = self::HOST.'/admin/analysts';
        $defaults = app(\App\Services\Ppb\Labor\LaborReportDefaults::class);
        $disk = Storage::disk('labor_private');
        $this->postJson("$read/7/labor-details", $this->laborProfileData('同號分析師'))->assertOk();
        foreach ([7=>['admin','陳慧娟','bank'],8=>['temporary','莊易霖','cash']] as $id=>[$category,$name,$method]) {
            $url = "$read/staff/$id/labor-details";
            $this->get("$read?category=$category")->assertOk()->assertSee('data-analyst-labor', false)
                ->assertSee('id="analystLaborDialog"',false)->assertSee($url,false)->assertSee('選檔後立即上傳並自動蓋章');
            $this->getJson($url)->assertOk()->assertHeader('Cache-Control','no-store, private')
                ->assertJsonPath('details.name',$name)->assertJsonPath('details.phone','');
            $card = \Illuminate\Http\UploadedFile::fake()->image('card.png',960,600);
            $this->postJson("$url/images/front",['front'=>$card,'phone'=>'not saved'])->assertOk();
            $path=DB::table('ppb_staff_labor_details')->where('staff_id',$id)->value('front_path');
            $stamped=$disk->get($path);
            self::assertNotSame(hash('sha256',$card->getContent()),hash('sha256',$stamped));
            self::assertSame([1200,750],array_slice(getimagesizefromstring($stamped),0,2));
            $this->getJson($url)->assertJsonPath('details.name',$name)->assertJsonPath('details.phone','');
            $data = $this->laborProfileData($name.'勞報', $method);
            $message = $this->postJson($url, ['account'=>''] + $data)->assertOk()->json('message');
            self::assertSame($method === 'bank', str_contains($message, '帳戶'));
            self::assertSame($method === 'bank', in_array('帳戶',$defaults->captureStaff($id,$name)['missing'],true));
            $this->post($url, $data + ['front'=>\Illuminate\Http\UploadedFile::fake()->create('bad.pdf',1,'application/pdf')], ['Accept'=>'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('front');
            foreach (['front'=>20,'back'=>30] as $side=>$size) {
                $file = \Illuminate\Http\UploadedFile::fake()->image("$side.png",$size,10);
                $this->post($url,$data+[$side=>$file],['Accept'=>'application/json'])->assertOk();
                $this->get("$url/images/$side")->assertOk()->assertHeader('Content-Type','image/png');
            }
            $this->getJson($url)->assertJsonPath('details.name',$name.'勞報')->assertJsonPath('details.payment_method',$method)
                ->assertJsonPath('front_uploaded',true)->assertJsonPath('back_uploaded',true);
            $stored = DB::table('ppb_staff_labor_details')->where('staff_id',$id)->sole();
            self::assertStringNotContainsString('A123456789',$stored->details_encrypted);
            self::assertStringStartsWith("staff-details/$id/", $stored->front_path);
            self::assertSame('private',$disk->getVisibility($stored->back_path));
            self::assertSame([], $defaults->captureStaff($id,$name)['missing']);
            $pdf=$this->get(self::HOST."/admin/labor-reports/staff/$id/labor/preview?month=2026-11")->assertOk()->getContent();
            $text=preg_replace('/\s+/u','',(new Process(['pdftotext','-','-'],null,null,$pdf))->mustRun()->getOutput());
            foreach (['name','phone','identity_number','registered_address','mailing_address'] as $key) self::assertStringContainsString($data[$key], $text);
            if ($method === 'bank') self::assertStringContainsString($data['account'],$text);
            self::assertStringNotContainsString('同號分析師',$text);
            $images=(new Process(['pdfimages','-list','-'],null,null,$pdf))->mustRun()->getOutput();
            foreach ([600,400] as $height) self::assertMatchesRegularExpression('/image\s+1200\s+'.$height.'\s/', $images);
            $this->staff(owner:false);
            $this->get("$read?category=$category")->assertOk()->assertDontSee('data-analyst-labor')->assertDontSee('analystLaborDialog');
            $this->getJson($url)->assertForbidden();
            $this->postJson($url,$data)->assertForbidden();
            $this->postJson("$url/images/front",[])->assertForbidden();
            foreach (['front','back'] as $side) $this->get("$url/images/$side")->assertForbidden();
            $this->actor(schedules:true);
        }
        $this->getJson("$read/7/labor-details")->assertJsonPath('details.name','同號分析師')->assertJsonPath('front_uploaded',false);
        $this->getJson("$read/staff/99/labor-details")->assertNotFound();
        DB::table('ppb_staff_pay')->where('staff_id',7)->delete();
        $this->delete("$read/staff/7",['category'=>'admin'])->assertSessionHasErrors('staff');
        $this->assertDatabaseHas('ppb_staff',['id'=>7,'name'=>'陳慧娟']);
        Http::assertNothingSent();
    }

    public function test_staff_signature_checks_open_profile_but_does_not_regenerate_signed_november_pdf(): void
    {
        $this->staffLinks();
        $token = parse_url($this->postJson(self::HOST.'/admin/labor-reports/staff/7/issue',
            ['month'=>'2026-11','delivery'=>'copy'])->assertOk()->json('url'),PHP_URL_FRAGMENT);
        $urls=$this->postJson(self::HOST.'/labor-report/staff/open',compact('token'))->assertOk()->json('urls');
        $submit = function () use ($urls) {
            preg_match('/data-submit="([^"]+)"/',$this->get($urls['sign'])->assertOk()->getContent(),$match);
            return $match[1];
        };
        $strokes=['strokes'=>[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]];
        $this->completeSigner('staff');
        $old=$submit();
        $url=self::HOST.'/admin/analysts/staff/7/labor-details';
        $this->postJson($url,$this->laborProfileData('陳慧娟'))->assertOk();
        $this->postJson($old,$strokes)->assertConflict();
        $this->postJson($submit(),$strokes)->assertOk();
        $record=DB::table('ppb_staff_document_links')->sole();
        $bytes=Storage::disk('labor_private')->get($record->signed_path);
        $this->postJson($url,$this->laborProfileData('更新姓名'))->assertOk();
        self::assertSame($bytes,$this->get($urls['labor'])->assertOk()->getContent());
        self::assertEquals($record,DB::table('ppb_staff_document_links')->sole());
        Http::assertNothingSent();
    }

    public function test_private_staff_urls_are_scoped_stable_expiring_and_sign_only_the_matching_staff_pdf(): void
    {
        $this->staffLinks();
        $base=self::HOST.'/admin/labor-reports';
        $public=self::HOST.'/labor-report/staff';
        $this->get($base.'?month=2026-11')->assertOk()->assertSeeInOrder(['行政人員</th>','陳慧娟</td>','臨時人員</th>','莊易霖</td>'],false)
            ->assertSee('產生網址')->assertSee('複製網址');
        $data=['month'=>'2026-11','delivery'=>'copy'];
        $issue=fn($id)=>parse_url($this->postJson("$base/staff/$id/issue",$data)->assertOk()->json('url'),PHP_URL_FRAGMENT);
        $old=$issue(7);
        $token=$issue(7);
        $temporary=$issue(8);
        $this->staff(owner:false);
        $this->postJson("$base/staff/7/issue",$data)->assertForbidden();
        auth('ppb')->forgetUser();
        $this->get($public)->assertOk()->assertSeeInOrder(['薪資單','勞報單','簽名'])
            ->assertSee('<button id="back" type="button" hidden>返回單據選單</button>',false)
            ->assertDontSee('返回上一頁')->assertDontSee('<h1>薪資單據</h1>',false)->assertSee('<button id="labor">勞報單</button>',false);
        self::assertSame($old,$token);
        $this->postJson("$public/open",[])->assertStatus(422);
        $this->postJson("$public/open",['token'=>'bad'])->assertForbidden();
        $resume=$this->postJson("$public/open",['token'=>$old])->assertOk()->json('resume');
        $this->postJson("$public/open",compact('resume'))->assertOk();
        self::assertNotSame($old,DB::table('ppb_payroll_months')->value('encrypted_token'));
        $urls=$this->postJson("$public/open",compact('token'))->assertOk()->json('urls');
        $this->get("$public/m2/reward")->assertForbidden();
        (require database_path('migrations/2026_12_31_000047_create_ppb_staff_labor_details.php'))->up();
        $profile = dirname($urls['sign']).'/profile';
        $data = $this->getJson($profile)->assertOk()->json();
        $this->getJson("$public/m2/profile")->assertForbidden();
        $this->postJson($profile, $this->laborProfileData('陳慧娟') + ['revision'=>$data['revision']])
            ->assertOk()->assertJsonPath('missing', ['身分證圖片正面','身分證圖片反面']);
        foreach (['front','back'] as $side) {
            $this->postJson("$profile/$side", [$side=>\Illuminate\Http\UploadedFile::fake()->image('example.png',250,157)])->assertOk();
        }
        $this->postJson($profile,['action'=>'check'])->assertJsonPath('missing',[]);
        $sign=$this->get($urls['sign'])->assertOk()->assertSee('陳慧娟')->assertSee('laborCanvas')->assertSee('填寫勞報資料');
        preg_match('/data-submit="([^"]+)"/',$sign->getContent(),$match);
        foreach (['reward','labor'] as $kind) {
            $pdf=$this->get($urls[$kind])->assertOk()->assertHeader('content-type','application/pdf')->getContent();
            $text=preg_replace('/\s+/u','',(new Process(['pdftotext','-','-'],null,null,$pdf))->mustRun()->getOutput());
            self::assertStringContainsString('陳慧娟',$text);
            self::assertStringNotContainsString('莊易霖',$text);
        }
        $pen=['strokes'=>[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]];
        $this->postJson($match[1],$pen)->assertOk();
        $this->postJson($match[1],$pen)->assertConflict();
        $file=DB::table('ppb_staff_document_links')->sole()->signed_path;
        self::assertSame(Storage::disk('labor_private')->get($file),$this->get($urls['labor'])->assertOk()->getContent());
        $this->assertDatabaseCount('ppb_labor_reports',0);
        $this->getJson($profile)->assertConflict();
        // Changing personal data must not replace a completed signature.
        $archived = Storage::disk('labor_private')->get($file);
        $this->actor(schedules:true);
        $this->postJson(self::HOST.'/admin/analysts/staff/7/labor-details',$this->laborProfileData('陳慧娟'))->assertOk();
        auth('ppb')->forgetUser();
        self::assertSame($archived, $this->get($urls['labor'])->assertOk()->getContent());
        $other=$this->postJson("$public/open",['token'=>$temporary])->assertOk()->json('urls');
        $temporaryPage=$this->get($other['sign'])->assertOk()->assertSee('莊易霖');
        preg_match('/data-submit="([^"]+)"/',$temporaryPage->getContent(),$temporaryMatch);
        $this->postJson($temporaryMatch[1],$pen)->assertUnprocessable();
        $this->getJson(dirname($other['sign']).'/profile')->assertJsonPath('details.name','莊易霖')->assertJsonPath('images',[]);
        DB::table('ppb_staff_pay')->where('staff_id',8)->update(['extras'=>'{}']);
        $this->get($other['reward'])->assertOk();
        $this->get($urls['sign'])->assertSee('已完成簽名')->assertDontSee('laborCanvas');
        $this->get(self::HOST.'/labor-sign/open')->assertOk();
        $this->assertDatabaseHas('ppb_payroll_months',['token_hash'=>hash('sha256',$token)]);
        $this->travel(8)->days();
        $this->get($urls['reward'])->assertStatus(410);
        Http::assertNothingSent();
    }

    public function test_staff_production_bind_respects_switch_and_cannot_take_or_give_an_analyst_line(): void
    {
        $this->staffLinks();
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201',
            'ppb_line.messaging_channel_id'=>'202','ppb_line.production_analyst_ids'=>[7,8],
            'ppb_line.admin_production_bind_enabled'=>false]);
        (require database_path('migrations/2026_12_16_000029_add_unique_line_id_to_ppb_analysts.php'))->up();
        $pending=app(\App\Services\Ppb\Line\LinePendingContacts::class);
        $url=self::HOST.'/admin/line-staff/7/bind';
        $analyst='U'.str_repeat('e',32);
        DB::table('ppb_analysts')->where('id',7)->update(['line_id'=>$analyst]);
        $contact=$this->contact(1,'e','元');
        $data=['category'=>'admin','confirm'=>1,'contact_id'=>1,'contact_revision'=>$pending->version($contact)];
        $this->postJson($url,$data)->assertConflict()->assertJsonPath('message','LINE_PROD_BIND_DISABLED');
        config(['ppb_line.admin_production_bind_enabled'=>true]);
        $this->postJson($url,$data)->assertConflict();
        $other=$this->contact(2,'d','慧娟');
        $this->postJson($url,['contact_id'=>2,'contact_revision'=>$pending->version($other)]+$data)->assertRedirect();
        try {
            app(\App\Services\Ppb\Line\LineBindingAdmin::class)->manual(7,'U'.str_repeat('d',32),null,71);
            self::fail('Staff LINE must not be assigned to an analyst.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            self::assertSame(409,$e->getStatusCode());
        }
        $this->assertDatabaseHas('ppb_analysts',['id'=>7,'line_id'=>$analyst]);
        $this->assertDatabaseHas('ppb_line_pending_contacts',['id'=>2,'staff_id'=>7]);
        Http::assertNothingSent();
    }

}
