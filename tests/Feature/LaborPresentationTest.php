<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborPdf,LaborReports};
use Illuminate\Support\Facades\{Auth,DB,Http,Storage};
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class LaborPresentationTest extends TestCase
{
    use LineAdminFixture;
    private const URL='https://v2.csdatw.xyz/admin/labor-reports';
    private function report(): object
    {
        $this->database(); $this->staff(); Storage::fake('labor_private');
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();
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
            ->assertSee('勞報管理')->assertDontSee('勞保管理')->assertSee('勞報簽署紀錄')->assertSee('admin-user-edit-button',false)->assertSee('class="action"',false)
            ->assertSee('gap:15px',false)->assertSee('gap:12px',false);
        $dom=new \DOMDocument; @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent()); $x=new \DOMXPath($dom);
        self::assertSame(1,$x->query('//form[contains(@class,"labor-create-row")][@method="post"]/label[@for="laborAnalyst"]')->length);
        self::assertSame(1,$x->query('//form[contains(@class,"labor-create-row")]/select[@name="analyst_id"]')->length);
        self::assertSame(2,$x->query('//form[contains(@class,"labor-create-row")]/button[@type="submit"]')->length);
        self::assertSame(1,$x->query('//form[contains(@class,"labor-create-row")]/button[@formaction]')->length);
        self::assertSame(2,$x->query('//div[@class="labor-actions"]/a[contains(@href,"/download")]')->length);
        self::assertSame(2,$x->query('//div[@class="labor-actions"]/a[@data-labor-preview]')->length);
        self::assertSame(['預覽空白','下載空白','預覽簽名','下載簽名'],array_map(fn($a)=>trim($a->textContent),iterator_to_array($x->query('//div[@class="labor-actions"]/a'))));
        self::assertSame(1,$x->query('//dialog[@id="laborPdfDialog"]/iframe[@title="PDF 預覽"]')->length);
        self::assertSame(1,$x->query('//div[@class="labor-actions"]//form')->length);
        self::assertSame(5,$x->query('//div[@class="labor-actions"]//*[self::a or self::button][@class="link"]')->length);
        self::assertSame(0,$x->query('//tbody//button[contains(@class,"action")]')->length);
        self::assertSame(1,$x->query('//section[@aria-labelledby="laborSignatureTitle"]/h2[@class="card-title"]')->length);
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

}
