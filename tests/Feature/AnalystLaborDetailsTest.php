<?php
namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Http,Storage};
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class AnalystLaborDetailsTest extends TestCase
{
    use LineAdminFixture;
    private const URL='https://v2.csdatw.xyz/admin/analysts/7/labor-details';
    private function setupDetails(): void
    {
        $this->database(); $this->staff(); Storage::fake('labor_private'); Http::preventStrayRequests(); Http::fake();
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null]);
        (require database_path('migrations/2026_12_26_000036_create_ppb_analyst_labor_details.php'))->up();
    }
    private function fields(array $extra=[]): array
    {
        return $extra+['name'=>'元','phone'=>'','identity_number'=>'','registered_address'=>'','mailing_address'=>'','account'=>'','payment_method'=>'','nationality'=>''];
    }
    private function save(array $extra=[])
    {
        return $this->post(self::URL,$this->fields($extra),['Accept'=>'application/json']);
    }
    public function test_owner_opens_dialog_saves_and_reopens_one_private_record_without_changing_master(): void
    {
        $this->setupDetails(); $before=DB::table('ppb_analysts')->where('id',7)->first();
        $this->get('https://v2.csdatw.xyz/admin/analysts')->assertOk()->assertSee('data-analyst-labor',false)
            ->assertSee('id="analystLaborDialog"',false)->assertSee('勞報資料')->assertSee('身分證圖片正面')->assertSee('身分證圖片反面')
            ->assertSee('尚未上傳正面')->assertSee('尚未上傳反面')->assertSee('選檔後立即上傳並自動蓋章')
            ->assertSee('JPEG、PNG，每面最多 5 MiB；可分次上傳，重新上傳僅取代該面');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('details.name','元')->assertJsonPath('details.phone','')
            ->assertJsonPath('front_uploaded',false)->assertHeader('Cache-Control','no-store, private');
        $this->save(['name'=>'元（勞報）','phone'=>'0912345678','identity_number'=>'A123456789','registered_address'=>'戶籍資料',
            'mailing_address'=>'通訊資料','account'=>'銀行 分行 帳號 戶名','payment_method'=>'bank'])->assertOk()->assertJsonPath('message','勞報資料已儲存。');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('details.name','元（勞報）')->assertJsonPath('details.phone','0912345678')
            ->assertJsonPath('details.identity_number','A123456789')->assertJsonPath('details.account','銀行 分行 帳號 戶名')->assertJsonPath('details.payment_method','bank');
        $raw=DB::table('ppb_analyst_labor_details')->sole();self::assertStringNotContainsString('A123456789',$raw->details_encrypted);
        self::assertStringNotContainsString('0912345678',$raw->details_encrypted);
        $this->save(['name'=>'','payment_method'=>'cash'])->assertOk();
        self::assertSame(1,DB::table('ppb_analyst_labor_details')->count());
        $this->getJson(self::URL)->assertJsonPath('details.name','')->assertJsonPath('details.payment_method','cash')
            ->assertJsonPath('details.account','銀行 分行 帳號 戶名');
        $this->save(['payment_method'=>''])->assertOk();
        $this->getJson(self::URL)->assertJsonPath('details.account','銀行 分行 帳號 戶名');
        $this->save(['payment_method'=>'bank','account'=>''])->assertOk();
        $this->getJson(self::URL)->assertJsonPath('details.account','');
        self::assertEquals($before,DB::table('ppb_analysts')->where('id',7)->first());Http::assertNothingSent();
    }
    public function test_front_and_back_are_independent_private_images_and_replacement_changes_only_one_side(): void
    {
        $this->setupDetails();
        $this->save(['front'=>UploadedFile::fake()->image('front.png',50,30)])->assertOk();
        $one=DB::table('ppb_analyst_labor_details')->sole();self::assertNull($one->back_path);
        $this->save(['back'=>UploadedFile::fake()->image('back.jpg',960,600)])->assertOk();
        $two=DB::table('ppb_analyst_labor_details')->sole();self::assertSame($one->front_path,$two->front_path);
        $disk=Storage::disk('labor_private'); $back=$disk->get($two->back_path);
        $this->getJson(self::URL)->assertJsonPath('front_uploaded',true)->assertJsonPath('back_uploaded',true)->assertDontSee('analyst-details/');
        foreach (['front'=>'image/png','back'=>'image/jpeg'] as $side=>$mime) {
            $this->get(self::URL.'/images/'.$side)->assertOk()->assertHeader('Content-Type',$mime)
                ->assertHeader('Cache-Control','no-store, private')->assertHeader('X-Content-Type-Options','nosniff');
        }
        $this->save(['front'=>UploadedFile::fake()->image('replacement.png',80,50)])->assertOk();
        $three=DB::table('ppb_analyst_labor_details')->sole();self::assertNotSame($two->front_path,$three->front_path);
        self::assertSame($two->back_path,$three->back_path);self::assertSame($back,$disk->get($three->back_path));
        $disk->assertMissing($two->front_path);self::assertSame('private',$disk->getVisibility($three->front_path));
        $this->get('https://v2.csdatw.xyz/storage/'.$three->front_path)->assertForbidden();Http::assertNothingSent();
    }
    public function test_nonowners_cannot_see_button_read_write_or_read_either_image(): void
    {
        $this->setupDetails();$this->save(['front'=>UploadedFile::fake()->image('front.png'),'back'=>UploadedFile::fake()->image('back.png')])->assertOk();
        $before=DB::table('ppb_analyst_labor_details')->sole();
        foreach ([true,false] as $manage) {
            $this->staff(private:false,manage:$manage,owner:false);
            $page=$this->get('https://v2.csdatw.xyz/admin/analysts/7/edit');
            if ($manage) $page->assertOk()->assertDontSee('analystLaborOpen')->assertDontSee('analystLaborDialog');
            else $page->assertForbidden();
            $this->getJson(self::URL)->assertForbidden();$this->save()->assertForbidden();
            $this->postJson(self::URL.'/images/front',[])->assertForbidden();
            $this->get(self::URL.'/images/front')->assertForbidden();$this->get(self::URL.'/images/back')->assertForbidden();
        }
        self::assertEquals($before,DB::table('ppb_analyst_labor_details')->sole());Http::assertNothingSent();
    }
    public function test_upload_only_stamps_one_side_and_never_saves_pending_text(): void
    {
        $this->setupDetails();
        $file=UploadedFile::fake()->image('front.png',960,600);
        $this->postJson(self::URL.'/images/front',['front'=>$file,'phone'=>'not saved'])->assertOk();
        $disk=Storage::disk('labor_private');
        $row=DB::table('ppb_analyst_labor_details')->sole();
        $bytes=$disk->get($row->front_path);
        self::assertNotSame(hash('sha256',$file->getContent()),hash('sha256',$bytes));
        self::assertSame([1200,750],array_slice(getimagesizefromstring($bytes),0,2));
        self::assertSame([$row->front_path],$disk->allFiles());
        $this->getJson(self::URL)->assertJsonPath('details.phone','')->assertJsonPath('details.name','元');
        $this->save(['phone'=>'0912345678'])->assertOk();
        $this->postJson(self::URL.'/images/back',['back'=>UploadedFile::fake()->image('back.jpg',960,600)])->assertOk();
        $this->getJson(self::URL)->assertJsonPath('details.phone','0912345678')->assertJsonPath('back_uploaded',true);
        $this->postJson(self::URL.'/images/front',['front'=>UploadedFile::fake()->image('large.png')->size(5121)])->assertUnprocessable();
        self::assertSame($bytes,$disk->get($row->front_path));
        self::assertCount(2,$disk->allFiles());
    }

    public function test_invalid_images_and_payment_are_rejected_without_private_input_flashing_or_writes(): void
    {
        $this->setupDetails();
        $this->save(['front'=>UploadedFile::fake()->createWithContent('bad.svg','<svg/>')])->assertUnprocessable()->assertJsonValidationErrors('front');
        $this->save(['back'=>UploadedFile::fake()->image('large.png')->size(5121)])->assertUnprocessable()->assertJsonValidationErrors('back');
        $this->save(['payment_method'=>'other'])->assertUnprocessable()->assertJsonValidationErrors('payment_method')->assertSessionMissing('_old_input');
        self::assertSame(0,DB::table('ppb_analyst_labor_details')->count());self::assertSame([],Storage::disk('labor_private')->allFiles());
        $this->get(self::URL.'/images/front')->assertNotFound();Http::assertNothingSent();
    }
    public function test_nationality_is_optional_persisted_and_compatible_with_existing_encrypted_rows(): void
    {
        $this->setupDetails();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('details.nationality','');
        $this->save()->assertOk();
        $row=DB::table('ppb_analyst_labor_details')->sole();
        $old=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->details_encrypted),true);
        unset($old['nationality']);
        DB::table('ppb_analyst_labor_details')->where('id',$row->id)->update(['details_encrypted'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($old))]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('details.nationality','')->assertJsonPath('details.name','元');
        foreach (['domestic','foreign_183','foreign_under_183',''] as $value) {
            $this->save(['nationality'=>$value])->assertOk();
            $this->getJson(self::URL)->assertOk()->assertJsonPath('details.nationality',$value);
        }
        self::assertSame(1,DB::table('ppb_analyst_labor_details')->count());
        $this->save(['nationality'=>'other'])->assertUnprocessable()->assertJsonValidationErrors('nationality');
        $html=$this->get('https://v2.csdatw.xyz/admin/analysts')->assertOk()->getContent();
        $dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$html);$x=new \DOMXPath($dom);
        $options=[];foreach($x->query('//select[@name="nationality"]/option') as $option)$options[]=$option->textContent;
        self::assertSame(['未選擇','本國籍','外國籍（在台滿 183 天）','外國籍（在台未滿 183 天）'],$options);
        Http::assertNothingSent();
    }

    public function test_dialog_javascript_opens_saves_and_reopens_without_navigation(): void
    {
        $process=new \Symfony\Component\Process\Process(['node',base_path('tests/Support/analyst-labor-dialog-test.cjs')],base_path());
        $process->mustRun();self::assertStringContainsString('PASS',$process->getOutput());
    }
}
