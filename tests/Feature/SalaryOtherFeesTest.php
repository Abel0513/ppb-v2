<?php
namespace Tests\Feature;

use App\Models\PpbAccount;
use App\Services\Ppb\Evaluation\{EvaluationService,EvaluationSubjects,LocalEvaluationData};
use App\Services\Ppb\Labor\{SalaryDocuments,SalaryRewardData,SalaryRewardTemplate};
use App\Services\Ppb\SalaryOtherFees;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Auth,DB,Http,Storage};
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class SalaryOtherFeesTest extends TestCase
{
    use LineAdminFixture;
    private const HOST='https://v2.csdatw.xyz';
    private const FEES=self::HOST.'/admin/rating/other-fees/legacy/4';
    private function setupFees(): void
    {
        $this->database();$this->actor();Storage::fake('labor_private');Http::preventStrayRequests();Http::fake();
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
        $report=['current'=>['level'=>1,'salary'=>['short'=>0,'long'=>0,'video'=>400,'late'=>0,'absent'=>0,'total'=>400],
            'view'=>['total_score'=>75],'rating'=>['total_score'=>75],'performance'=>[],'next_rating'=>['rating_level'=>1],
            'selected'=>['salary_short'=>[],'salary_long'=>[]]],'history'=>array_fill(0,3,['rating'=>['total_score'=>75]]),
            '_pay_details'=>['videos'=>[['id'=>1,'scheduled_at'=>'2026-11-01 03:00:00','week_no'=>1]],'attendance'=>[],'schedules'=>[]]];
        $service=Mockery::mock(EvaluationService::class)->makePartial();$service->shouldReceive('loadLocal')->andReturn($report);$this->app->instance(EvaluationService::class,$service);
    }
    private function actor(bool $view=true,bool $manage=true): void
    {
        $actor=Mockery::mock(PpbAccount::class)->makePartial();$actor->forceFill(['id'=>71,'name'=>'Abel','username'=>'abel','is_active'=>true]);
        $actor->shouldReceive('hasPpbPermission')->andReturnUsing(fn($p)=>($p==='evaluations.view'&&$view)||($p==='evaluations.manage'&&$manage));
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
    public function test_zero_other_fees_and_pre_migration_or_old_snapshots_keep_original_salary_and_labor_amount(): void
    {
        $this->setupFees();$data=app(SalaryRewardData::class)->build(7,'2026-11')['data'];unset($data['other_fees']);
        $template=app(SalaryRewardTemplate::class);self::assertSame(400,$template->grandTotal($data));self::assertSame(400,$template->laborTotal($data));
        (require database_path('migrations/2026_12_27_000038_create_ppb_salary_other_fees.php'))->down();
        self::assertSame([],app(SalaryOtherFees::class)->rows(7,'2026-11'));
        $this->get(self::HOST.'/admin/rating/salary/page?month=2026-11')->assertOk()->assertViewHas('list',fn($list)=>$list[0]['other_amount']===0&&$list[0]['total_salary']===400);
        $this->postJson(self::FEES,['month'=>'2026-11','title'=>'TSNA','amount'=>5800])->assertStatus(503);Http::assertNothingSent();
    }
}
