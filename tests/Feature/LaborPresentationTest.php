<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborPdf,LaborReports};
use Illuminate\Support\Facades\{Auth,DB,Http,Storage};
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class LaborPresentationTest extends TestCase
{
    use LineAdminFixture, \Tests\Support\LaborBundleFixture;
    private const URL='https://v2.csdatw.xyz/admin/labor-reports';
    private function report(): object
    {
        $this->database(); $this->staff(); Storage::fake('labor_private');
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();
        $this->bundleSchemaAndSalary();
        $this->post(self::URL,['analyst_id'=>7])->assertRedirect(self::URL);
        return DB::table('ppb_labor_reports')->first();
    }
    public function test_owner_page_preserves_create_download_and_spacing_without_test_disclaimer(): void
    {
        $r=$this->report();
        $disk=app(LaborReports::class)->disk();
        $disk->put('signed.pdf',app(LaborPdf::class)->template());
        DB::table('ppb_labor_reports')->where('id',$r->id)->update(['signed_path'=>'signed.pdf','signed_sha256'=>LaborPdf::SHA,'signed_at'=>now()]);
        $response=$this->get(self::URL)->assertOk()->assertDontSee('第一階段只測試簽名')
            ->assertSee('勞報管理')->assertDontSee('勞保管理')->assertSee('報酬單與勞報')->assertSee('admin-user-edit-button',false)->assertSee('class="action"',false)
            ->assertSee('gap:15px',false)->assertSee('gap:12px',false);
        $dom=new \DOMDocument; @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent()); $x=new \DOMXPath($dom);
        self::assertSame(1,$x->query('//form[contains(@class,"labor-create-row")][@method="post"]/label[@for="laborAnalyst"]')->length);
        self::assertSame(1,$x->query('//form[contains(@class,"labor-create-row")]/select[@name="analyst_id"]')->length);
        self::assertSame(1,$x->query('//form[contains(@class,"labor-create-row")]/button[@type="submit"]')->length);
        self::assertSame(0,$x->query('//form[contains(@class,"labor-create-row")]/button[@formaction]')->length);
        self::assertSame(2,$x->query('//section[@aria-labelledby="laborDocumentsTitle"]//div[@data-document="labor" or @data-document="signed"]/a[contains(@href,"/download")]')->length);
        self::assertSame(2,$x->query('//section[@aria-labelledby="laborDocumentsTitle"]//div[@data-document="labor" or @data-document="signed"]/a[@data-labor-preview]')->length);
        self::assertSame(['預覽空白','下載空白','預覽簽名','下載簽名'],array_map(fn($a)=>trim($a->textContent),iterator_to_array($x->query('//section[@aria-labelledby="laborDocumentsTitle"]//div[@data-document="labor" or @data-document="signed"]/a'))));
        self::assertSame(1,$x->query('//dialog[@id="laborPdfDialog"]/iframe[@title="PDF 預覽"]')->length);
        self::assertSame(1,$x->query('//section[@aria-labelledby="laborDocumentsTitle"]//div[@class="labor-actions"]//form')->length);
        self::assertSame(7,$x->query('//section[@aria-labelledby="laborDocumentsTitle"]//div[@class="labor-actions"]//*[self::a or self::button][@class="link"]')->length);
        self::assertSame(0,$x->query('//tbody//button[contains(@class,"action")]')->length);
        self::assertSame(1,$x->query('//section[@aria-labelledby="laborDocumentsTitle"]/h2[@class="card-title"]')->length);
        Http::assertNothingSent();
    }
    public function test_preview_is_owner_only_inline_hash_checked_and_same_origin_only(): void
    {
        $r=$this->report(); $url=self::URL.'/'.$r->id.'/preview?kind=blank';
        $this->get($url)->assertOk()->assertHeader('Content-Type','application/pdf')
            ->assertHeader('X-Frame-Options','SAMEORIGIN')->assertHeader('Content-Security-Policy',"frame-ancestors 'self'")
            ->assertHeader('X-Robots-Tag','noindex, nofollow, noarchive');
        self::assertStringContainsString('no-store',$this->get($url)->headers->get('Cache-Control'));
        self::assertStringStartsWith('inline;',$this->get($url)->headers->get('Content-Disposition'));
        self::assertStringStartsWith('attachment;',$this->get(self::URL.'/'.$r->id.'/download?kind=blank')->headers->get('Content-Disposition'));
        $this->get(self::URL.'/'.$r->id.'/preview')->assertNotFound()->assertHeader('X-Frame-Options','DENY');
        $this->get(self::URL.'/9999/preview?kind=blank')->assertNotFound();
        $this->getJson(self::URL.'/'.$r->id.'/preview?kind=other')->assertUnprocessable();
        foreach ([true,false] as $manage) {
            $this->staff(manage:$manage,owner:false); $this->get($url)->assertForbidden();
        }
        Auth::guard('ppb')->logout(); $this->get($url)->assertRedirect('/admin/login');
        $this->staff(); app(LaborReports::class)->disk()->put($r->blank_path,'%PDF-tampered');
        $this->get($url)->assertStatus(503)->assertHeader('X-Frame-Options','DENY');
        Http::assertNothingSent();
    }
    public function test_signed_pdf_preview_is_also_inline_and_uses_signed_file(): void
    {
        $r=$this->report(); $disk=app(LaborReports::class)->disk();
        $disk->put('signed.pdf',app(LaborPdf::class)->template());
        DB::table('ppb_labor_reports')->where('id',$r->id)->update(['signed_path'=>'signed.pdf','signed_sha256'=>LaborPdf::SHA,'signed_at'=>now()]);
        $this->get(self::URL.'/'.$r->id.'/preview')->assertOk()->assertHeader('Content-Type','application/pdf')->assertHeader('X-Frame-Options','SAMEORIGIN');
        $disk->put('signed.pdf','corrupt');
        $this->get(self::URL.'/'.$r->id.'/preview')->assertStatus(503);
        Http::assertNothingSent();
    }
    public function test_authorized_pdf_byte_ranges_remain_embeddable_for_browser_preview(): void
    {
        $r=$this->report();
        $this->withHeader('Range','bytes=0-31')->get(self::URL.'/'.$r->id.'/preview?kind=blank')
            ->assertStatus(206)->assertHeader('X-Frame-Options','SAMEORIGIN')->assertHeader('Content-Security-Policy',"frame-ancestors 'self'");
        $this->staff(owner:false);
        $this->withHeader('Range','bytes=0-31')->get(self::URL.'/'.$r->id.'/preview?kind=blank')->assertForbidden()->assertHeader('X-Frame-Options','DENY');
        Http::assertNothingSent();
    }

    public function test_all_status_messages_render_unchanged_only_inside_the_deferred_dialog(): void
    {
        $this->report();
        foreach ([
            '空白勞報已產生，其他欄位未填寫。',
            '此筆勞報已簽署，沒有更新。',
            "上個月勞務報酬單已產生。\n已依最新勞報資料更新這張勞報單。\n舊簽名連結已失效，請重新發送簽名連結。\n缺少資料：聯絡電話、身分證圖片正面。",
            '簽名連結已透過 LINE 發送。',
            '未發送：LINE 開關或發送設定未就緒，或發送未獲確認。',
            '上個月勞務報酬單已產生。',
            '批次產生完成：成功 2，失敗 1。未發送 LINE。',
            '報酬單卡片已發送。',
            '未發送或發送未獲確認，請核對 LINE 設定及狀態。',
            '批次發送完成：成功 2，未確認／失敗 1。請核對狀態，不會自動重送。',
            '<img src=x onerror=alert(1)>',
        ] as $message) {
            $response=$this->withSession(['status'=>$message])->get(self::URL)->assertOk()->assertDontSee('<p role="status">',false);
            $dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());$x=new \DOMXPath($dom);
            self::assertSame(1,$x->query('//dialog[@id="laborStatusDialog"][@aria-labelledby="laborStatusTitle"][@aria-describedby="laborStatusMessage"]')->length);
            self::assertSame($message,$x->query('//dialog/p[@id="laborStatusMessage"]')->item(0)->textContent);
            self::assertSame(0,$x->query('//dialog[@id="laborStatusDialog"]//img')->length);
            self::assertSame(1,$x->query('//dialog//button[@id="laborStatusClose"][@type="button"]')->length);
            self::assertSame(1,$x->query('//script[contains(@src,"/assets/ppb/labor-status.js")][@defer]')->length);
        }
        Http::assertNothingSent();
    }
    public function test_status_is_flashed_once_and_validation_errors_still_use_the_existing_error_block(): void
    {
        $this->report();
        $this->get(self::URL)->assertOk()->assertSee('laborStatusDialog')->assertSee('勞報單已產生。');
        $this->get(self::URL)->assertOk()->assertDontSee('id="laborStatusDialog"',false)->assertDontSee('labor-status.js');
        // Preserve the existing $errors view contract; do not change redirect/middleware handling.
        $errors=(new \Illuminate\Support\ViewErrorBag)->put('default',new \Illuminate\Support\MessageBag(['analyst_id'=>'請選擇分析師。']));
        $data=$this->get(self::URL)->original->getData();
        $this->view('ppb.labor.index',$data+['errors'=>$errors])->assertSee('<div class="error">請選擇分析師。</div>',false);
        session()->put('status','報酬單卡片已發送。');
        $this->view('ppb.labor.index',$data+['errors'=>$errors])->assertSee('<div class="error">請選擇分析師。</div>',false)->assertSee('id="laborStatusDialog"',false);
        Http::assertNothingSent();
    }
    public function test_status_dialog_javascript_opens_and_closes_without_alert_or_requests(): void
    {
        $process=new \Symfony\Component\Process\Process(['node',base_path('tests/Support/labor-status-ui-test.cjs')],base_path());
        $process->run();self::assertTrue($process->isSuccessful(),$process->getOutput().$process->getErrorOutput());
    }

}
