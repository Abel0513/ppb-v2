<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\LaborPdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Http,Schema,Storage};
use Tests\Support\{LineAdminFixture,LaborBundleFixture};
use Tests\TestCase;

class LaborUnifiedListTest extends TestCase
{
    use LineAdminFixture,LaborBundleFixture;
    private const URL='https://v2.csdatw.xyz/admin/labor-reports';
    private function setupList(): void
    {
        $this->database();$this->staff();Storage::fake('labor_private');Http::preventStrayRequests();Http::fake();
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();$this->bundleSchemaAndSalary();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 12:00:00','Asia/Taipei'));
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null]);
        DB::table('ppb_analysts')->where('id',8)->update(['name'=>'子乃花','display_name'=>null]);
        DB::table('ppb_analysts')->insert(['id'=>35,'name'=>'七七','status'=>'active']);
    }
    private function salary(int $analyst,string $month,array $extra=[]): int
    {
        return DB::table('ppb_salary_documents')->insertGetId($extra+['analyst_id'=>$analyst,'salary_month'=>$month,'created_by_account_id'=>71,
            'pdf_path'=>'salary.pdf','pdf_sha256'=>LaborPdf::SHA,'filename'=>'salary.pdf','snapshot_json'=>'{}','revision'=>3,'send_status'=>'not_sent',
            'created_at'=>'2026-12-25 09:00:00','updated_at'=>'2026-12-25 09:00:00']);
    }
    private function report(int $analyst,string $month,array $extra=[]): int
    {
        return DB::table('ppb_labor_reports')->insertGetId($extra+['analyst_id'=>$analyst,'salary_month'=>$month,'created_by_account_id'=>71,
            'blank_path'=>'labor.pdf','template_sha256'=>LaborPdf::SHA,'revision'=>5,'created_at'=>'2026-11-25 09:00:00','updated_at'=>'2026-12-25 09:00:00']);
    }
    private function xpath(string $html): \DOMXPath
    {
        $doc=new \DOMDocument;@$doc->loadHTML('<?xml encoding="UTF-8">'.$html);return new \DOMXPath($doc);
    }
    public function test_union_pairs_exact_analyst_and_month_in_one_row_and_keeps_both_orphans(): void
    {
        $this->setupList();$salary=$this->salary(7,'2026-11');
        $report=$this->report(7,'2026-11',['signed_path'=>'signed.pdf','signed_at'=>'2026-12-25 10:00:00','sent_at'=>'2026-12-25 09:30:00']);
        $soloSalary=$this->salary(8,'2026-11');$old=$this->report(8,'2026-10');$soloReport=$this->report(35,'2026-11');
        $before=[DB::table('ppb_salary_documents')->get()->all(),DB::table('ppb_labor_reports')->get()->all()];
        $page=$this->get(self::URL)->assertOk();self::assertSame('2026-11',$page->viewData('month'));$rows=$page->viewData('documents')->keyBy('analyst_id');
        self::assertCount(3,$rows);self::assertSame($salary,$rows[7]->salary_id);self::assertSame($report,$rows[7]->report_id);
        self::assertSame($soloSalary,$rows[8]->salary_id);self::assertNull($rows[8]->report_id);self::assertSame($soloReport,$rows[35]->report_id);self::assertNull($rows[35]->salary_id);
        if($dir=getenv('LABOR_LIST_EVIDENCE_DIR'))file_put_contents($dir.'/page.html',$page->getContent());
        $x=$this->xpath($page->getContent());self::assertSame(1,$x->query('//table')->length);self::assertSame(1,$x->query('//form[@method="get"]')->length);
        self::assertSame(3,$x->query('//tbody/tr[@data-analyst-id]')->length);$paired='//tbody/tr[@data-analyst-id="7"]';
        self::assertStringContainsString('已發送',$x->query($paired)->item(0)->textContent);self::assertStringContainsString('已簽名',$x->query($paired)->item(0)->textContent);
        self::assertSame(4,$x->query($paired.'//a')->length);self::assertSame(1,$x->query($paired.'//form')->length);
        self::assertStringContainsString('/admin/labor-reports/'.$report.'/send',$x->query($paired.'//form')->item(0)->getAttribute('action'));
        self::assertStringContainsString('沿用本筆紀錄重新簽署',$x->query($paired.'//form')->item(0)->getAttribute('onsubmit'));
        self::assertSame(1,$x->query('//tr[@data-analyst-id="8"]//div[@data-document="labor"]/span[text()="尚未產生"]')->length);
        self::assertSame(1,$x->query('//tr[@data-analyst-id="35"]//div[@data-document="salary"]/span[text()="尚未產生"]')->length);
        self::assertStringContainsString('/salary/'.$soloSalary.'/send',$x->query('//tr[@data-analyst-id="8"]//form')->item(0)->getAttribute('action'));
        self::assertSame('3',$x->query('//tr[@data-analyst-id="8"]//input[@name="revision"]')->item(0)->getAttribute('value'));
        $past=$this->get(self::URL.'?month=2026-10')->assertOk()->viewData('documents')->sole();self::assertSame($old,$past->report_id);self::assertNull($past->salary_id);
        self::assertEquals($before,[DB::table('ppb_salary_documents')->get()->all(),DB::table('ppb_labor_reports')->get()->all()]);Http::assertNothingSent();
    }
    public function test_delivery_status_combines_both_documents_with_processing_priority_and_fixed_send_label(): void
    {
        $this->setupList();
        DB::table('ppb_analysts')->where('id',35)->update(['name'=>'羅蘋哥']);
        $cases=[
            // Owner-provided cases: salary status alone does not reflect the combined delivery.
            [35,'not_sent',['sent_at'=>'2026-12-25 09:30:00','signed_at'=>'2026-12-25 10:00:00','signed_path'=>'signed.pdf'],'已發送'],
            [8,'not_sent',['sent_at'=>'2026-12-25 09:30:00'],'已發送'],
            [7,'sent',['sent_at'=>'2026-12-25 09:30:00'],'已發送'],
            [7,'sent',null,'已發送'], // Salary only.
            [7,null,['sent_at'=>'2026-12-25 09:30:00'],'已發送'], // Report only.
            [7,'not_sent',null,'未發送'],
            [7,null,[],'未發送'],
            [7,'processing',['sent_at'=>'2026-12-25 09:30:00'],'發送處理中'],
            [7,'sent',['send_started_at'=>'2026-12-27 04:00:00'],'發送處理中'],
            [7,null,['sent_at'=>'2026-12-25 09:30:00','send_started_at'=>'2026-12-27 04:00:00'],'發送處理中'],
            [7,'unconfirmed',[],'未發送或發送未確認'],
            [7,'unconfirmed',['sent_at'=>'2026-12-25 09:30:00'],'已發送'],
        ];
        foreach($cases as [$analyst,$salaryStatus,$reportFields,$expected]) {
            DB::table('ppb_salary_documents')->delete();DB::table('ppb_labor_reports')->delete();
            if($salaryStatus!==null)$this->salary($analyst,'2026-11',['send_status'=>$salaryStatus]);
            if($reportFields!==null)$this->report($analyst,'2026-11',$reportFields);
            $before=[DB::table('ppb_salary_documents')->get()->all(),DB::table('ppb_labor_reports')->get()->all()];
            $page=$this->get(self::URL)->assertOk();$x=$this->xpath($page->getContent());
            self::assertSame($expected,trim($x->query('//tbody/tr/td[4]')->item(0)->textContent));
            $buttons=$x->query('//tbody//form//button');self::assertSame(1,$buttons->length);
            self::assertSame('LINE 發送報酬單卡片',trim($buttons->item(0)->textContent));
            foreach($x->query('//button') as $button)self::assertStringNotContainsString('合併卡片',$button->textContent);
            if(!empty($reportFields['signed_path']))self::assertStringContainsString('已簽文件會保留，並沿用本筆紀錄重新簽署。',$x->query('//tbody//form')->item(0)->getAttribute('onsubmit'));
            self::assertEquals($before,[DB::table('ppb_salary_documents')->get()->all(),DB::table('ppb_labor_reports')->get()->all()]);
        }
        Http::assertNothingSent();
    }
    public function test_labor_actions_select_current_signature_state_without_deleting_history_files(): void
    {
        $this->setupList();$disk=Storage::disk('labor_private');
        $blank="%PDF-1.4 current populated labor";$signed="%PDF-1.4 retained signed labor";
        $disk->put('labor.pdf',$blank);$disk->put('signed.pdf',$signed);
        $r=$this->report(7,'2026-11',['template_sha256'=>hash('sha256',$blank)]);
        foreach([[false,false],[true,false],[true,true]] as [$hasSignedFile,$isSigned]) {
            // signed_path alone is history, not evidence that the current document is signed.
            if($hasSignedFile)DB::table('ppb_labor_reports')->where('id',$r)->update(['signed_path'=>'signed.pdf','signed_sha256'=>hash('sha256',$signed),'signed_at'=>$isSigned?'2026-12-25 10:00:00':null]);
            $before=DB::table('ppb_labor_reports')->where('id',$r)->first();
            $page=$this->get(self::URL)->assertOk();$x=$this->xpath($page->getContent());
            $actions=$x->query('//div[@data-document="labor"]/a');self::assertSame(2,$actions->length);
            self::assertSame(['預覽','下載'],array_map(fn($a)=>trim($a->textContent),iterator_to_array($actions)));
            self::assertSame(0,$x->query('//div[@data-document="signed"]')->length);
            foreach(['預覽空白','下載空白','預覽簽名','下載簽名'] as $oldLabel)$page->assertDontSee($oldLabel);
            foreach($actions as $action) {
                parse_str(parse_url($action->getAttribute('href'),PHP_URL_QUERY),$query);
                self::assertSame([],$query);
                $response=$this->get($action->getAttribute('href'))->assertOk()->assertHeader('Content-Type','application/pdf');
                self::assertSame($isSigned?$signed:$blank,file_get_contents($response->baseResponse->getFile()->getPathname()));
            }
            self::assertEquals($before,DB::table('ppb_labor_reports')->where('id',$r)->first());
            self::assertSame($blank,$disk->get('labor.pdf'));self::assertSame($signed,$disk->get('signed.pdf'));
        }
        Http::assertNothingSent();
    }
    public function test_one_pagination_counts_document_pairs_once_and_keeps_only_month(): void
    {
        $this->setupList();$names=array_slice(json_decode(file_get_contents(database_path('data/legacy-import-20261126/analysts.json')),true),0,23);
        foreach($names as $i=>$analyst) {
            $id=100+$i;DB::table('ppb_analysts')->insert(['id'=>$id,'name'=>$analyst['name'],'status'=>'active']);
            $this->salary($id,'2026-11');if($i%2===0)$this->report($id,'2026-11');
        }
        $this->report(7,'2026-10');
        $first=$this->get(self::URL.'?month=2026-11')->assertOk()->viewData('documents');
        $second=$this->get(self::URL.'?month=2026-11&page=2')->assertOk()->viewData('documents');
        self::assertSame(23,$first->total());self::assertCount(20,$first);self::assertCount(3,$second);
        self::assertEmpty(array_intersect($first->pluck('analyst_id')->all(),$second->pluck('analyst_id')->all()));
        parse_str(parse_url($first->url(2),PHP_URL_QUERY),$query);self::assertSame(['month'=>'2026-11','page'=>'2'],$query);
        self::assertSame(['2026-11','2026-10'],$this->get(self::URL)->viewData('months')->all());Http::assertNothingSent();
    }
    public function test_unambiguous_existing_send_rules_and_all_three_main_actions_are_retained(): void
    {
        $this->setupList();$this->salary(7,'2026-10');$r=$this->report(8,'2026-10');$s=$this->salary(8,'2026-10');
        $page=$this->get(self::URL.'?month=2026-10')->assertOk()->assertSee('產生上月勞務報酬單')->assertSee('全部產生上月報酬單')->assertSee('LINE 批次發送上月報酬單');$x=$this->xpath($page->getContent());
        self::assertSame(0,$x->query('//tr[@data-analyst-id="7"]//form')->length); // Salary-only old month was never sendable.
        self::assertSame(1,$x->query('//tr[@data-analyst-id="8"]//form')->length); // Existing historical signature entry remains.
        self::assertStringContainsString('/'.$r.'/send',$x->query('//tr[@data-analyst-id="8"]//form')->item(0)->getAttribute('action'));
        self::assertSame('5',$x->query('//tr[@data-analyst-id="8"]//input[@name="revision"]')->item(0)->getAttribute('value'));Http::assertNothingSent();
    }
    public function test_duplicate_legacy_documents_are_one_warning_row_without_arbitrary_file_or_send_links(): void
    {
        $this->setupList();$this->salary(7,'2026-11');$this->salary(7,'2026-11');$this->report(7,'2026-11');
        $page=$this->get(self::URL)->assertOk()->assertSee('資料重複，請核對');self::assertSame(1,$page->viewData('documents')->total());
        $x=$this->xpath($page->getContent());self::assertSame(0,$x->query('//div[@data-document="salary"]/a')->length);self::assertSame(0,$x->query('//tbody//form')->length);
        self::assertSame(2,DB::table('ppb_salary_documents')->count());Http::assertNothingSent();
    }
    public function test_legacy_filter_aliases_map_to_one_month_and_invalid_filters_and_nonowners_stay_rejected(): void
    {
        $this->setupList();$this->report(7,'2026-10');$this->salary(8,'2026-11');
        self::assertSame('2026-10',$this->get(self::URL.'?signature_month=2026-10')->viewData('month'));
        self::assertSame('2026-11',$this->get(self::URL.'?salary_month=2026-11&signature_month=2026-10')->viewData('month'));
        self::assertSame('2026-10',$this->get(self::URL.'?month=2026-10&salary_month=2026-11')->viewData('month'));
        $this->getJson(self::URL.'?month=2026-13')->assertUnprocessable();$this->getJson(self::URL.'?month[]=2026-11')->assertUnprocessable();
        $this->staff(owner:false);$this->get(self::URL)->assertForbidden();Http::assertNothingSent();
    }
    public function test_missing_salary_table_still_lists_report_metadata_without_generation_or_sending(): void
    {
        $this->setupList();$r=$this->report(7,'2026-11');Schema::drop('ppb_salary_documents');
        $page=$this->get(self::URL)->assertOk()->assertSee('報酬單資料表尚未建立');self::assertSame($r,$page->viewData('documents')->sole()->report_id);
        self::assertSame(0,$this->xpath($page->getContent())->query('//tbody//form')->length);Http::assertNothingSent();
    }
}
