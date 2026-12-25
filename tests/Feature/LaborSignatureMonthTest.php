<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborPdf,LaborReports};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Http,Storage};
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class LaborSignatureMonthTest extends TestCase
{
    use LineAdminFixture;
    private const URL='https://v2.csdatw.xyz/admin/labor-reports';
    private function setupMonths(): void
    {
        $this->database();$this->staff();Storage::fake('labor_private');
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();
        (require database_path('migrations/2026_12_25_000034_create_ppb_salary_documents.php'))->up();
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null]);
        DB::table('ppb_analysts')->where('id',8)->update(['name'=>'子乃花','display_name'=>null]);
        $this->travelTo(CarbonImmutable::parse('2026-12-25 23:00:00','Asia/Taipei'));Http::preventStrayRequests();Http::fake();
    }
    private function signature(int $analyst,string $utc): int
    {
        $id=app(LaborReports::class)->create($analyst,71);
        DB::table('ppb_labor_reports')->where('id',$id)->update(['created_at'=>$utc]);return $id;
    }
    private function salary(string $month): void
    {
        DB::table('ppb_salary_documents')->insert(['analyst_id'=>7,'salary_month'=>$month,'created_by_account_id'=>71,
            'pdf_path'=>'private-fixture.pdf','pdf_sha256'=>LaborPdf::SHA,'filename'=>'document.pdf','snapshot_json'=>'{}',
            'revision'=>1,'send_status'=>'not_sent','created_at'=>now(),'updated_at'=>now()]);
    }
    public function test_current_taipei_month_is_default_while_salary_still_defaults_to_previous_month(): void
    {
        $this->setupMonths();$nov=$this->signature(7,'2026-11-20 02:00:00');$dec=$this->signature(8,'2026-12-25 14:37:00');
        $this->salary('2026-11');$this->salary('2026-10');
        $page=$this->get(self::URL)->assertOk();
        self::assertSame('2026-12',$page->viewData('signatureMonth'));self::assertSame([$dec],$page->viewData('reports')->pluck('id')->all());
        self::assertSame('2026-11',$page->viewData('salaryMonth'));self::assertSame(['2026-11'],$page->viewData('salaryDocuments')->pluck('salary_month')->all());
        $past=$this->get(self::URL.'?signature_month=2026-11')->assertOk();
        self::assertSame([$nov],$past->viewData('reports')->pluck('id')->all());self::assertSame('2026-11',$past->viewData('salaryMonth'));
        self::assertSame(['2026-12','2026-11'],$past->viewData('signatureMonths')->all());Http::assertNothingSent();
    }
    public function test_default_falls_back_to_latest_nonempty_month_and_explicit_empty_month_stays_empty(): void
    {
        $this->setupMonths();$dec=$this->signature(7,'2026-12-25 09:28:00');$this->signature(8,'2026-10-20 02:00:00');
        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00:00','Asia/Taipei'));
        $page=$this->get(self::URL)->assertOk();self::assertSame('2026-12',$page->viewData('signatureMonth'));
        self::assertSame([$dec],$page->viewData('reports')->pluck('id')->all());self::assertSame('2026-12',$page->viewData('salaryMonth'));
        $empty=$this->get(self::URL.'?signature_month=2027-01')->assertOk()->assertSee('尚未產生勞報。');
        self::assertSame('2027-01',$empty->viewData('signatureMonth'));self::assertSame(0,$empty->viewData('reports')->total());Http::assertNothingSent();
    }
    public function test_empty_table_defaults_to_current_month_and_does_not_change_salary_default(): void
    {
        $this->setupMonths();$page=$this->get(self::URL)->assertOk();
        self::assertSame('2026-12',$page->viewData('signatureMonth'));self::assertSame(['2026-12'],$page->viewData('signatureMonths')->all());
        self::assertSame('2026-11',$page->viewData('salaryMonth'));self::assertSame(0,$page->viewData('reports')->total());Http::assertNothingSent();
    }
    public function test_month_boundaries_use_taipei_time_over_utc_storage_including_year_end(): void
    {
        $this->setupMonths();$before=$this->signature(7,'2026-11-30 15:59:59');$after=$this->signature(8,'2026-11-30 16:00:00');
        self::assertSame([$after],$this->get(self::URL.'?signature_month=2026-12')->assertOk()->viewData('reports')->pluck('id')->all());
        self::assertSame([$before],$this->get(self::URL.'?signature_month=2026-11')->assertOk()->viewData('reports')->pluck('id')->all());
        DB::table('ppb_labor_reports')->where('id',$before)->update(['created_at'=>'2026-12-31 15:59:59']);
        DB::table('ppb_labor_reports')->where('id',$after)->update(['created_at'=>'2026-12-31 16:00:00']);
        $this->travelTo(CarbonImmutable::parse('2026-12-31 16:00:00','UTC'));
        $page=$this->get(self::URL)->assertOk();self::assertSame('2027-01',$page->viewData('signatureMonth'));
        self::assertSame([$after],$page->viewData('reports')->pluck('id')->all());
        self::assertSame([$before],$this->get(self::URL.'?signature_month=2026-12')->assertOk()->viewData('reports')->pluck('id')->all());Http::assertNothingSent();
    }
    public function test_filters_and_pagers_preserve_the_other_section_month_and_page(): void
    {
        $this->setupMonths();$this->signature(7,'2026-11-20 02:00:00');$this->salary('2026-10');
        $page=$this->get(self::URL.'?signature_month=2026-11&salary_month=2026-10&page=2&salary_page=3')->assertOk();
        parse_str(parse_url($page->viewData('reports')->url(4),PHP_URL_QUERY),$reports);
        parse_str(parse_url($page->viewData('salaryDocuments')->url(5),PHP_URL_QUERY),$salary);
        self::assertSame(['2026-11','2026-10','3','4'],[$reports['signature_month'],$reports['salary_month'],$reports['salary_page'],$reports['page']]);
        self::assertSame(['2026-11','2026-10','2','5'],[$salary['signature_month'],$salary['salary_month'],$salary['page'],$salary['salary_page']]);
        $dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());$x=new \DOMXPath($dom);
        self::assertSame('2026-10',$x->query('//form[select[@id="signatureMonth"]]/input[@name="salary_month"]')->item(0)->getAttribute('value'));
        self::assertSame('3',$x->query('//form[select[@id="signatureMonth"]]/input[@name="salary_page"]')->item(0)->getAttribute('value'));
        self::assertSame(0,$x->query('//form[select[@id="signatureMonth"]]/input[@name="page"]')->length);
        self::assertSame('2026-11',$x->query('//form[select[@id="salaryMonth"]]/input[@name="signature_month"]')->item(0)->getAttribute('value'));
        self::assertSame('2',$x->query('//form[select[@id="salaryMonth"]]/input[@name="page"]')->item(0)->getAttribute('value'));Http::assertNothingSent();
    }
    public function test_existing_pending_record_is_unchanged_and_historical_duplicates_are_not_cleaned(): void
    {
        $this->setupMonths();$id=$this->signature(7,'2026-11-20 02:00:00');
        DB::table('ppb_labor_reports')->where('id',$id)->update(['sent_at'=>now(),'token_hash'=>str_repeat('a',64),'expires_at'=>now()->addDays(7)]);
        $before=DB::table('ppb_labor_reports')->where('id',$id)->first();
        self::assertSame($id,app(LaborReports::class)->create(7,99));self::assertEquals($before,DB::table('ppb_labor_reports')->where('id',$id)->first());
        $duplicate=(array)$before;unset($duplicate['id']);$duplicate['token_hash']=null;DB::table('ppb_labor_reports')->insert($duplicate);
        $rows=DB::table('ppb_labor_reports')->orderBy('id')->get()->all();
        $this->post(self::URL,['analyst_id'=>7])->assertConflict();self::assertEquals($rows,DB::table('ppb_labor_reports')->orderBy('id')->get()->all());Http::assertNothingSent();
    }
    public function test_invalid_signature_month_is_rejected(): void
    {
        $this->setupMonths();$this->getJson(self::URL.'?signature_month=2026-13')->assertUnprocessable();
        $this->getJson(self::URL.'?signature_month[]=2026-12')->assertUnprocessable();Http::assertNothingSent();
    }
}
