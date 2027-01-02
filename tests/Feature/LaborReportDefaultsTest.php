<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborReports,LaborReportDefaults};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Http,Storage};
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class LaborReportDefaultsTest extends TestCase
{
    use LineAdminFixture, \Tests\Support\LaborBundleFixture;
    private const URL='https://v2.csdatw.xyz/admin/labor-reports';
    private function setupDefaults(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-27 09:00:00','Asia/Taipei'));
        $this->database();$this->staff();Storage::fake('labor_private');Http::preventStrayRequests();Http::fake();
        foreach (['2026_12_25_000033_create_ppb_labor_reports.php','2026_12_26_000036_create_ppb_analyst_labor_details.php'] as $file)
            (require database_path('migrations/'.$file))->up();
        $this->bundleSchemaAndSalary();
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null]);
        DB::table('ppb_analysts')->where('id',8)->update(['name'=>'子乃花','display_name'=>null]);
    }
    private function fields(array $extra=[]): array
    {
        return $extra+['name'=>'元','phone'=>'0912345678','identity_number'=>'A123456789','registered_address'=>'臺北市戶籍路一號',
            'mailing_address'=>'臺北市通訊路二號','account'=>'銀行 分行 帳號 戶名','payment_method'=>'bank','nationality'=>'foreign_183'];
    }
    private function image(string $name,int $r,int $g,int $b): UploadedFile
    {
        $im=imagecreatetruecolor(100,60);imagefill($im,0,0,imagecolorallocate($im,$r,$g,$b));ob_start();imagepng($im);$bytes=ob_get_clean();imagedestroy($im);
        return UploadedFile::fake()->createWithContent($name,$bytes);
    }
    private function profile(int $id,array $data): void
    {
        $this->post('https://v2.csdatw.xyz/admin/analysts/'.$id.'/labor-details',$data,['Accept'=>'application/json'])->assertOk();
    }
    private function text(object $row): string
    {
        $p=new \Symfony\Component\Process\Process(['pdftotext','-raw',Storage::disk('labor_private')->path($row->blank_path),'-']);
        $p->mustRun();return $p->getOutput();
    }
    public function test_complete_profile_is_imported_into_new_pdf_and_front_back_remain_distinct(): void
    {
        $this->setupDefaults();
        $this->profile(7,$this->fields(['front'=>$this->image('front.png',220,20,20),'back'=>$this->image('back.png',20,20,220)]));
        $this->post(self::URL,['analyst_id'=>7])->assertRedirect()->assertSessionHas('status',"上個月勞務報酬單已產生。\n勞報單已產生。已導入勞報資料。");
        $row=DB::table('ppb_labor_reports')->sole();$disk=Storage::disk('labor_private');$text=$this->text($row);
        foreach (['元','0912345678','A123456789','臺北市戶籍路一號','臺北市通訊路二號','銀行','戶名','2026 年 11 月 1 日'] as $word) self::assertStringContainsString($word,$text);
        self::assertSame(hash('sha256',$disk->get($row->blank_path)),$row->template_sha256);self::assertSame('private',$disk->getVisibility($row->blank_path));
        $out=$disk->path('rendered');(new \Symfony\Component\Process\Process(['pdftoppm','-singlefile','-scale-to','1000','-png',$disk->path($row->blank_path),$out]))->mustRun();
        $im=imagecreatefrompng($out.'.png');$w=imagesx($im);$h=imagesy($im);
        $left=imagecolorsforindex($im,imagecolorat($im,(int)($w*.25),(int)($h*.84)));
        $right=imagecolorsforindex($im,imagecolorat($im,(int)($w*.75),(int)($h*.84)));
        self::assertGreaterThan(180,$left['red']);self::assertLessThan(60,$left['blue']);
        self::assertGreaterThan(180,$right['blue']);self::assertLessThan(60,$right['red']);
        $ink=static function(float $x,float $y) use ($im,$w,$h): int {
            $count=0;
            for($dx=.6;$dx<2.9;$dx+=.2)for($dy=.6;$dy<2.9;$dy+=.2) {
                $rgb=imagecolorsforindex($im,imagecolorat($im,(int)(($x+$dx)/210.015*$w),(int)(($y+$dy)/297.011*$h)));
                if(max($rgb['red'],$rgb['green'],$rgb['blue'])<100)$count++;
            }
            return $count;
        };
        self::assertLessThan(4,$ink(56.2,36.6),'domestic must not retain template tick');
        self::assertGreaterThan(5,$ink(81.6,36.6),'saved foreign >=183 must be checked');
        self::assertLessThan(4,$ink(143.1,36.6),'other nationality must remain empty');
        self::assertGreaterThan(5,$ink(37.8,151.2),'bank payment must be checked');
        self::assertLessThan(4,$ink(104.8,151.2),'cash must remain empty');imagedestroy($im);
        $this->get(self::URL.'/'.$row->id.'/preview?kind=blank')->assertOk();Http::assertNothingSent();
    }
    public function test_partial_profile_imports_only_saved_data_and_warns_about_each_missing_field(): void
    {
        $this->setupDefaults();
        $data=array_fill_keys(['name','phone','identity_number','registered_address','mailing_address','account','payment_method','nationality'],'');
        $data['name']='子乃花';$data['phone']='0987654321';$data['front']=$this->image('front.png',220,20,20);
        $this->profile(8,$data);
        $response=$this->post(self::URL,['analyst_id'=>8])->assertRedirect();
        $status=session('status');self::assertStringContainsString('缺少資料：身分證、戶籍地址、通訊地址、支領方式、國籍、身分證圖片反面。',$status);
        self::assertStringNotContainsString('身分證圖片正面',$status);self::assertStringNotContainsString('0987654321',$status);
        $text=$this->text(DB::table('ppb_labor_reports')->sole());self::assertStringContainsString('子乃花',$text);self::assertStringContainsString('0987654321',$text);
        self::assertStringNotContainsString('A123456789',$text);Http::assertNothingSent();
    }
    public function test_only_bank_transfer_requires_an_account(): void
    {
        $this->setupDefaults();
        foreach (['cash', '', 'bank'] as $method) {
            $this->profile(7, $this->fields(['payment_method'=>$method, 'account'=>'']));
            $missing = app(LaborReportDefaults::class)->capture(7)['missing'];
            self::assertSame($method === 'bank', in_array('帳戶', $missing, true));
            self::assertSame($method === '', in_array('支領方式', $missing, true));
        }
        Http::assertNothingSent();
    }

    public function test_no_profile_does_not_infer_master_name_and_lists_applicable_missing_fields(): void
    {
        $this->setupDefaults();
        DB::table('ppb_analysts')->insert(['id'=>35,'name'=>'七七','status'=>'active']);
        $this->post(self::URL,['analyst_id'=>35])->assertRedirect();
        self::assertSame("上個月勞務報酬單已產生。\n勞報單已產生。" . "\n缺少資料：".implode('、',array_diff_key(LaborReportDefaults::LABELS,['account'=>true])).'。',session('status'));
        self::assertStringNotContainsString('七七',$this->text(DB::table('ppb_labor_reports')->sole()));Http::assertNothingSent();
    }
    public function test_existing_signed_record_and_pdf_never_change_after_profile_edits(): void
    {
        $this->setupDefaults();$this->profile(7,$this->fields());$id=app(LaborReports::class)->create(7,71);
        DB::table('ppb_labor_reports')->where('id',$id)->update(['signed_at'=>now(),'signed_path'=>'retained.pdf','signature_path'=>'retained.png']);
        $before=DB::table('ppb_labor_reports')->sole();$bytes=Storage::disk('labor_private')->get($before->blank_path);
        $this->profile(7,$this->fields(['name'=>'已改姓名','phone'=>'']));
        $this->post(self::URL,['analyst_id'=>7])->assertRedirect()->assertSessionHas('status',"上個月勞務報酬單已產生。\n此筆勞報已簽署，沒有更新。");
        self::assertSame(1,DB::table('ppb_labor_reports')->count());self::assertEquals($before,DB::table('ppb_labor_reports')->sole());
        self::assertSame($bytes,Storage::disk('labor_private')->get($before->blank_path));Http::assertNothingSent();
    }
    public function test_imported_pdf_keeps_its_data_when_signed_without_sending_line(): void
    {
        $this->setupDefaults();
        $this->profile(7,$this->fields(['front'=>$this->image('front.png',220,20,20),'back'=>$this->image('back.png',20,20,220)]));
        $this->profile(7,$this->fields(['nationality'=>'domestic','payment_method'=>'cash']));
        $reports=app(LaborReports::class);$id=$reports->create(7,71);$hash=str_repeat('a',64);
        DB::table('ppb_labor_reports')->where('id',$id)->update(['token_hash'=>$hash,'sent_at'=>now(),'expires_at'=>now()->addDay()]);
        $reports->sign(['id'=>$id,'hash'=>$hash],[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]);
        $row=DB::table('ppb_labor_reports')->sole();self::assertNotNull($row->signed_at);
        $p=new \Symfony\Component\Process\Process(['pdftotext','-raw',Storage::disk('labor_private')->path($row->signed_path),'-']);$p->mustRun();
        self::assertStringContainsString('元',$p->getOutput());self::assertStringContainsString('0912345678',$p->getOutput());Http::assertNothingSent();
    }

    public function test_nonowner_cannot_generate_or_read_imported_private_pdf(): void
    {
        $this->setupDefaults();$this->profile(7,$this->fields());$id=app(LaborReports::class)->create(7,71);
        $this->staff(owner:false);
        $this->post(self::URL,['analyst_id'=>7])->assertForbidden();$this->get(self::URL.'/'.$id.'/preview?kind=blank')->assertForbidden();
        $this->get(self::URL.'/'.$id.'/download?kind=blank')->assertForbidden();self::assertSame(1,DB::table('ppb_labor_reports')->count());Http::assertNothingSent();
    }
    public function test_unsigned_refresh_is_explicit_same_row_and_uses_latest_fields_and_images(): void
    {
        $this->setupDefaults();$this->profile(7,$this->fields(['front'=>$this->image('front.png',220,20,20),'back'=>$this->image('back.png',20,20,220)]));
        $id=app(LaborReports::class)->create(7,71);$before=DB::table('ppb_labor_reports')->sole();$disk=Storage::disk('labor_private');$old=$disk->get($before->blank_path);
        $this->profile(7,$this->fields(['name'=>'元新資料','phone'=>'0987654321','account'=>'新銀行 新帳戶','payment_method'=>'cash','nationality'=>'foreign_under_183','front'=>$this->image('new-front.png',20,220,20)]));
        self::assertEquals($before,DB::table('ppb_labor_reports')->sole());self::assertSame($old,$disk->get($before->blank_path));
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-27 10:00:00','Asia/Taipei'));
        $this->post(self::URL,['analyst_id'=>7])->assertRedirect()->assertSessionHas('status',"上個月勞務報酬單已產生。\n已依最新勞報資料更新這張勞報單。");
        $after=DB::table('ppb_labor_reports')->sole();self::assertSame($id,(int)$after->id);self::assertSame($before->created_at,$after->created_at);self::assertSame($before->created_by_account_id,$after->created_by_account_id);
        self::assertSame($before->revision+1,$after->revision);self::assertNotSame($before->blank_path,$after->blank_path);self::assertNull($after->sent_at);
        self::assertSame(hash('sha256',$disk->get($after->blank_path)),$after->template_sha256);
        $text=$this->text($after);foreach(['元新資料','0987654321','新銀行','新帳戶'] as $word)self::assertStringContainsString($word,$text);
        self::assertStringNotContainsString('0912345678',$text);
        $out=$disk->path('refresh-render');(new \Symfony\Component\Process\Process(['pdftoppm','-singlefile','-scale-to','1000','-png',$disk->path($after->blank_path),$out]))->mustRun();
        $im=imagecreatefrompng($out.'.png');$w=imagesx($im);$h=imagesy($im);
        $left=imagecolorsforindex($im,imagecolorat($im,(int)($w*.25),(int)($h*.84)));$right=imagecolorsforindex($im,imagecolorat($im,(int)($w*.75),(int)($h*.84)));
        self::assertGreaterThan(180,$left['green']);self::assertGreaterThan(180,$right['blue']);
        foreach ([[143.1,36.6],[104.8,151.2]] as [$x,$y]) {
            $ink=0;for($dx=.6;$dx<2.9;$dx+=.2)for($dy=.6;$dy<2.9;$dy+=.2){$rgb=imagecolorsforindex($im,imagecolorat($im,(int)(($x+$dx)/210.015*$w),(int)(($y+$dy)/297.011*$h)));if(max($rgb['red'],$rgb['green'],$rgb['blue'])<100)$ink++;}
            self::assertGreaterThan(5,$ink,'latest nationality/payment must be checked');
        }
        imagedestroy($im);self::assertSame(1,DB::table('ppb_labor_reports')->count());Http::assertNothingSent();
    }
    public function test_refresh_revokes_delivered_token_and_already_open_session_and_lists_missing_fields(): void
    {
        $this->setupDefaults();$this->profile(7,$this->fields());$id=app(LaborReports::class)->create(7,71);$token=str_repeat('b',64);
        DB::table('ppb_labor_reports')->where('id',$id)->update(['token_hash'=>hash('sha256',$token),'sent_at'=>now(),'expires_at'=>now()->addDay()]);
        $this->postJson('https://v2.csdatw.xyz/labor-sign/open',['sign_token'=>$token])->assertOk();
        $this->profile(7,$this->fields(['phone'=>'']));
        $this->post(self::URL,['analyst_id'=>7])->assertRedirect()->assertSessionHas('status',"上個月勞務報酬單已產生。\n已依最新勞報資料更新這張勞報單。\n舊簽名連結已失效，請重新發送簽名連結。\n缺少資料：聯絡電話、身分證圖片正面、身分證圖片反面。");
        $after=DB::table('ppb_labor_reports')->sole();self::assertNull($after->token_hash);self::assertNull($after->expires_at);self::assertNull($after->sent_at);
        $this->get('https://v2.csdatw.xyz/labor-sign/document')->assertNotFound();
        $this->postJson('https://v2.csdatw.xyz/labor-sign/submit',['strokes'=>[[[50,150],[150,60]]]])->assertNotFound();
        $this->postJson('https://v2.csdatw.xyz/labor-sign/open',['sign_token'=>$token])->assertNotFound();Http::assertNothingSent();
    }
    public function test_refresh_after_resend_keeps_previous_signed_pdf_and_signature(): void
    {
        $this->setupDefaults();
        $this->profile(7,$this->fields(['front'=>$this->image('front.png',220,20,20),'back'=>$this->image('back.png',20,20,220)]));
        $id=app(LaborReports::class)->create(7,71);$hash=str_repeat('a',64);$reports=app(LaborReports::class);
        DB::table('ppb_labor_reports')->where('id',$id)->update(['token_hash'=>$hash,'sent_at'=>now(),'expires_at'=>now()->addDay()]);
        $reports->sign(['id'=>$id,'hash'=>$hash],[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]);
        $signed=DB::table('ppb_labor_reports')->sole();$disk=Storage::disk('labor_private');$pdf=$disk->get($signed->signed_path);$png=$disk->get($signed->signature_path);
        // Confirmed resend clears signed_at, but keeps the previous private signature files.
        DB::table('ppb_labor_reports')->where('id',$id)->update(['signed_at'=>null]);
        $this->profile(7,$this->fields());$this->post(self::URL,['analyst_id'=>7])->assertRedirect();
        $after=DB::table('ppb_labor_reports')->sole();
        foreach(['signed_path','signature_path','signed_sha256','signature_sha256','created_at'] as $field)self::assertSame($signed->$field,$after->$field);
        self::assertSame($pdf,$disk->get($after->signed_path));self::assertSame($png,$disk->get($after->signature_path));self::assertNull($after->signed_at);self::assertSame(1,DB::table('ppb_labor_reports')->count());Http::assertNothingSent();
    }
    public function test_refresh_failure_keeps_document_revision_and_link_and_send_in_progress_blocks_refresh(): void
    {
        $this->setupDefaults();$id=app(LaborReports::class)->create(7,71);
        DB::table('ppb_labor_reports')->where('id',$id)->update(['token_hash'=>str_repeat('a',64),'sent_at'=>now(),'expires_at'=>now()->addDay()]);
        $before=DB::table('ppb_labor_reports')->sole();$files=Storage::disk('labor_private')->allFiles();
        $this->profile(7,$this->fields()); // Change printed contents so rendering is required.
        $this->partialMock(\App\Services\Ppb\Labor\LaborPdf::class)->shouldReceive('withDefaults')->once()->andThrow(new \RuntimeException('synthetic PDF failure'));
        $this->post(self::URL,['analyst_id'=>7])->assertStatus(503);self::assertEquals($before,DB::table('ppb_labor_reports')->sole());self::assertSame($files,Storage::disk('labor_private')->allFiles());
        DB::table('ppb_labor_reports')->where('id',$id)->update(['send_request_id'=>'in-flight','send_started_at'=>now()]);$sending=DB::table('ppb_labor_reports')->sole();
        $this->post(self::URL,['analyst_id'=>7])->assertConflict();self::assertEquals($sending,DB::table('ppb_labor_reports')->sole());Http::assertNothingSent();
    }

}
