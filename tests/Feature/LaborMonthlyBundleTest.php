<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborReports,LaborPdf,LaborSettlement,SalaryDocuments,SalaryRewardData,SalaryRewardTemplate};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Http,Schema,Storage};
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\{LineAdminFixture,LaborBundleFixture};
use Tests\TestCase;

class LaborMonthlyBundleTest extends TestCase
{
    use \Tests\Support\SignerFixture;
    use LineAdminFixture,LaborBundleFixture;
    private const URL='https://v2.csdatw.xyz/admin/labor-reports';
    private int $total=45000;
    private function setupBundle(): void
    {
        $this->database();$this->staff();Storage::fake('labor_private');Http::preventStrayRequests();Http::fake();
        Schema::table('ppb_analysts',fn($t)=>$t->integer('sort_id')->nullable());
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();
        $this->bundleSchemaAndSalary();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 09:00:00','Asia/Taipei'));
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null,'user_type'=>0]);
        DB::table('ppb_analysts')->where('id',8)->update(['name'=>'子乃花','display_name'=>null,'user_type'=>1]);
        $source=Mockery::mock(SalaryRewardData::class)->makePartial();
        $source->shouldReceive('build')->andReturnUsing(function($id,$month=null){
            $month??=(new SalaryRewardData)->previousMonth();$details=[];
            foreach(['short','long','video','absence'] as $k)$details[$k]=['rows'=>[]];
            $details['video']['rows']=[['date'=>'11/01','week'=>'第一週','pay'=>$this->total]];
            return ['month'=>$month,'data'=>app(SalaryRewardTemplate::class)->data(DB::table('ppb_analysts')->where('id',$id)->value('name'),$month,$details),'notice'=>[]];
        });
        $this->app->instance(SalaryRewardData::class,$source);
    }
    private function pdfText(string $path): string
    {
        $p=new Process(['pdftotext','-raw',Storage::disk('labor_private')->path($path),'-']);$p->mustRun();return $p->getOutput();
    }
    private function pageCount(string $path): int
    {
        return (new \setasign\Fpdi\Fpdi)->setSourceFile(Storage::disk('labor_private')->path($path));
    }
    public function test_owner_generate_and_batch_create_both_documents_without_separate_button_or_line(): void
    {
        $this->setupBundle();
        $this->post(self::URL.'/salary',['analyst_id'=>7])->assertRedirect()->assertSessionHas('status',fn($s)=>str_contains($s,'缺少資料：姓名、聯絡電話'));
        self::assertSame(1,DB::table('ppb_salary_documents')->count());$r=DB::table('ppb_labor_reports')->sole();
        self::assertSame('2026-11',$r->salary_month);$details=json_decode($r->settlement_json,true);
        self::assertSame(45000,$details['total']);self::assertSame([19999,19999,5002],array_column($details['pages'],'gross'));
        $text=$this->pdfText($r->blank_path);self::assertSame(3,substr_count($text,'2026 年 11 月 1 日'));self::assertStringContainsString('19,999',$text);self::assertStringContainsString('5,002',$text);
        self::assertSame(3,$this->pageCount($r->blank_path));
        $this->get(self::URL)->assertOk()->assertDontSee('產生簽名用空白勞報')->assertSee('產生上月勞務報酬單')->assertDontSee('<p role="status">',false);
        $this->post(self::URL.'/salary/create-all',['confirmed'=>1])->assertRedirect()->assertSessionHas('status',fn($s)=>str_contains($s,'成功 2，失敗 0')&&str_contains($s,'缺少資料'));
        self::assertSame(2,DB::table('ppb_labor_reports')->count());self::assertSame(2,DB::table('ppb_salary_documents')->count());Http::assertNothingSent();
    }
    public function test_splitting_zero_limit_boundaries_and_unbounded_number_of_sheets(): void
    {
        foreach([0=>[0],19999=>[19999],20000=>[19999,1],30000=>[19999,10001],45000=>[19999,19999,5002],59997=>[19999,19999,19999],59998=>[19999,19999,19999,1],79997=>[19999,19999,19999,19999,1]] as $total=>$expected) {
            $s=app(LaborSettlement::class)->build('2026-11',$total);
            self::assertSame($expected,array_column($s['pages'],'gross'));self::assertSame($total,array_sum(array_column($s['pages'],'net')));
            foreach($s['pages'] as $p)self::assertSame([0,0,0],[$p['salary_tax'],$p['business_tax'],$p['health']]);
        }
    }
    public function test_per_sheet_withholding_thresholds_rounding_and_configurable_limit(): void
    {
        $calc=app(LaborSettlement::class);
        self::assertSame(['gross'=>20000,'salary_tax'=>0,'business_tax'=>0,'health'=>422,'net'=>19578],$calc->sheet(20000,'9A'));
        self::assertSame(['gross'=>20001,'salary_tax'=>0,'business_tax'=>2000,'health'=>422,'net'=>17579],$calc->sheet(20001,'9A'));
        self::assertSame(0,$calc->sheet(40000,'50')['salary_tax']);self::assertSame(2000,$calc->sheet(40001,'50')['salary_tax']);
        self::assertSame(0,$calc->sheet(45000,'50')['business_tax']);self::assertSame(0,$calc->sheet(45000,'9A')['salary_tax']);
        config(['ppb_labor.sheet_amount_limit'=>50000]);$s=$calc->build('2027-01',45000);
        self::assertSame(1,count($s['pages']));self::assertSame(950,$s['pages'][0]['health']);self::assertSame(4500,$s['pages'][0]['business_tax']);self::assertSame(39550,$s['pages'][0]['net']);
        self::assertSame('2027 年 1 月 1 日',$s['service_date']);
    }
    public function test_same_month_refresh_revokes_grant_preserves_created_time_and_next_month_is_another_record(): void
    {
        $this->setupBundle();$docs=app(SalaryDocuments::class);$docs->generate(7,71,'2026-11');$r=DB::table('ppb_labor_reports')->sole();
        $token=str_repeat('a',64);DB::table('ppb_labor_reports')->where('id',$r->id)->update(['token_hash'=>hash('sha256',$token),'sent_at'=>now(),'expires_at'=>now()->addDay()]);
        $this->postJson('https://v2.csdatw.xyz/labor-sign/open',['sign_token'=>$token])->assertOk();
        $this->total=20000;$this->post(self::URL.'/salary',['analyst_id'=>7])->assertRedirect()->assertSessionHas('status',fn($s)=>str_contains($s,'舊簽名連結已失效'));
        $next=DB::table('ppb_labor_reports')->sole();self::assertSame($r->id,$next->id);self::assertSame($r->created_at,$next->created_at);self::assertSame($r->revision+1,$next->revision);
        self::assertSame(2,$this->pageCount($next->blank_path));self::assertNull($next->token_hash);
        $this->get('https://v2.csdatw.xyz/labor-sign/document')->assertNotFound();
        $docs->generate(7,71,'2026-12');self::assertSame(2,DB::table('ppb_labor_reports')->count());
        self::assertSame([$r->id],$this->get(self::URL)->assertOk()->viewData('documents')->pluck('report_id')->all());
        self::assertSame(1,$this->get(self::URL.'?signature_month=2026-12')->assertOk()->viewData('documents')->count());Http::assertNothingSent();
    }
    public function test_one_signature_is_applied_to_every_page_and_signed_record_is_immutable(): void
    {
        $this->setupBundle();$this->completeSigner();app(SalaryDocuments::class)->generate(7,71);$r=DB::table('ppb_labor_reports')->sole();$hash=str_repeat('c',64);
        DB::table('ppb_labor_reports')->where('id',$r->id)->update(['token_hash'=>$hash,'sent_at'=>now(),'expires_at'=>now()->addDay()]);
        app(LaborReports::class)->sign(['id'=>$r->id,'hash'=>$hash],[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]);
        $signed=DB::table('ppb_labor_reports')->sole();self::assertSame(3,$this->pageCount($signed->signed_path));
        $disk=Storage::disk('labor_private');$bytes=$disk->get($signed->signed_path);$png=$disk->get($signed->signature_path);
        foreach(['blank_path','signed_path'] as $field) {
            (new Process(['pdftoppm','-scale-to','1000','-png',$disk->path($signed->$field),$disk->path($field)]))->mustRun();
        }
        for($i=1;$i<=3;$i++) {
            $a=imagecreatefrompng($disk->path('blank_path-'.$i.'.png'));$b=imagecreatefrompng($disk->path('signed_path-'.$i.'.png'));$changes=0;
            for($x=(int)(imagesx($a)*132/210);$x<imagesx($a)*174/210;$x++)for($y=(int)(imagesy($a)*181/297);$y<imagesy($a)*195/297;$y++)if(imagecolorat($a,$x,$y)!==imagecolorat($b,$x,$y))$changes++;
            self::assertGreaterThan(100,$changes,'signature present on page '.$i);imagedestroy($a);imagedestroy($b);
        }
        $this->total=30000;$this->post(self::URL.'/salary',['analyst_id'=>7])->assertRedirect()->assertSessionHas('status',fn($s)=>str_contains($s,'此筆勞報已簽署，沒有更新。'));
        self::assertEquals($signed,DB::table('ppb_labor_reports')->sole());self::assertSame($bytes,$disk->get($signed->signed_path));self::assertSame($png,$disk->get($signed->signature_path));Http::assertNothingSent();
    }
    public function test_failed_bundle_rolls_back_both_rows_and_no_real_line_is_called(): void
    {
        $this->setupBundle();$this->partialMock(LaborPdf::class,fn($m)=>$m->shouldReceive('withDefaults')->once()->andThrow(new \RuntimeException('synthetic render failure')));
        $this->post(self::URL.'/salary',['analyst_id'=>7])->assertStatus(503);
        self::assertSame(0,DB::table('ppb_labor_reports')->count());self::assertSame(0,DB::table('ppb_salary_documents')->count());Http::assertNothingSent();
    }
}
