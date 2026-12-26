<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborReports,LaborReportDefaults};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Http,Storage};
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class LaborReportDefaultsTest extends TestCase
{
    use LineAdminFixture;
    private const URL='https://v2.csdatw.xyz/admin/labor-reports';
    private function setupDefaults(): void
    {
        $this->database();$this->staff();Storage::fake('labor_private');Http::preventStrayRequests();Http::fake();
        foreach (['2026_12_25_000033_create_ppb_labor_reports.php','2026_12_26_000036_create_ppb_analyst_labor_details.php'] as $file)
            (require database_path('migrations/'.$file))->up();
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
        $p=new \Symfony\Component\Process\Process(['pdftotext','-layout',Storage::disk('labor_private')->path($row->blank_path),'-']);
        $p->mustRun();return $p->getOutput();
    }
    public function test_complete_profile_is_imported_into_new_pdf_and_front_back_remain_distinct(): void
    {
        $this->setupDefaults();
        $this->profile(7,$this->fields(['front'=>$this->image('front.png',220,20,20),'back'=>$this->image('back.png',20,20,220)]));
        $this->post(self::URL,['analyst_id'=>7])->assertRedirect()->assertSessionHas('status','勞報已產生。已導入勞報資料。');
        $row=DB::table('ppb_labor_reports')->sole();$disk=Storage::disk('labor_private');$text=$this->text($row);
        foreach (['元','0912345678','A123456789','臺北市戶籍路一號','臺北市通訊路二號','銀行','戶名','2025'] as $word) self::assertStringContainsString($word,$text);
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
        $status=session('status');self::assertStringContainsString('缺少資料：身分證、戶籍地址、通訊地址、帳戶、支領方式、國籍、身分證圖片反面。',$status);
        self::assertStringNotContainsString('身分證圖片正面',$status);self::assertStringNotContainsString('0987654321',$status);
        $text=$this->text(DB::table('ppb_labor_reports')->sole());self::assertStringContainsString('子乃花',$text);self::assertStringContainsString('0987654321',$text);
        self::assertStringNotContainsString('A123456789',$text);Http::assertNothingSent();
    }
    public function test_no_profile_does_not_infer_master_name_and_lists_all_missing_fields(): void
    {
        $this->setupDefaults();
        DB::table('ppb_analysts')->insert(['id'=>35,'name'=>'七七','status'=>'active']);
        $this->post(self::URL,['analyst_id'=>35])->assertRedirect();
        self::assertSame('勞報已產生。' . "\n缺少資料：".implode('、',LaborReportDefaults::LABELS).'。',session('status'));
        self::assertStringNotContainsString('七七',$this->text(DB::table('ppb_labor_reports')->sole()));Http::assertNothingSent();
    }
    public function test_existing_signed_record_and_pdf_never_change_after_profile_edits(): void
    {
        $this->setupDefaults();$this->profile(7,$this->fields());$id=app(LaborReports::class)->create(7,71);
        DB::table('ppb_labor_reports')->where('id',$id)->update(['signed_at'=>now(),'signed_path'=>'retained.pdf','signature_path'=>'retained.png']);
        $before=DB::table('ppb_labor_reports')->sole();$bytes=Storage::disk('labor_private')->get($before->blank_path);
        $this->profile(7,$this->fields(['name'=>'已改姓名','phone'=>'']));
        $this->post(self::URL,['analyst_id'=>7])->assertRedirect()->assertSessionHas('status','已沿用既有簽署紀錄，未重新導入勞報資料。');
        self::assertSame(1,DB::table('ppb_labor_reports')->count());self::assertEquals($before,DB::table('ppb_labor_reports')->sole());
        self::assertSame($bytes,Storage::disk('labor_private')->get($before->blank_path));Http::assertNothingSent();
    }
    public function test_imported_pdf_keeps_its_data_when_signed_without_sending_line(): void
    {
        $this->setupDefaults();$this->profile(7,$this->fields(['nationality'=>'domestic','payment_method'=>'cash']));
        $reports=app(LaborReports::class);$id=$reports->create(7,71);$hash=str_repeat('a',64);
        DB::table('ppb_labor_reports')->where('id',$id)->update(['token_hash'=>$hash,'sent_at'=>now(),'expires_at'=>now()->addDay()]);
        $reports->sign(['id'=>$id,'hash'=>$hash],[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]);
        $row=DB::table('ppb_labor_reports')->sole();self::assertNotNull($row->signed_at);
        $p=new \Symfony\Component\Process\Process(['pdftotext','-layout',Storage::disk('labor_private')->path($row->signed_path),'-']);$p->mustRun();
        self::assertStringContainsString('元',$p->getOutput());self::assertStringContainsString('0912345678',$p->getOutput());Http::assertNothingSent();
    }

    public function test_nonowner_cannot_generate_or_read_imported_private_pdf(): void
    {
        $this->setupDefaults();$this->profile(7,$this->fields());$id=app(LaborReports::class)->create(7,71);
        $this->staff(owner:false);
        $this->post(self::URL,['analyst_id'=>7])->assertForbidden();$this->get(self::URL.'/'.$id.'/preview?kind=blank')->assertForbidden();
        $this->get(self::URL.'/'.$id.'/download?kind=blank')->assertForbidden();self::assertSame(1,DB::table('ppb_labor_reports')->count());Http::assertNothingSent();
    }
}
