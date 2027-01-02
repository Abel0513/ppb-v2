<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborReportView,SalaryDocuments,SalaryRewardData,SalaryRewardTemplate,SalaryRewardPdf};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Http,Storage};
use Illuminate\Http\UploadedFile;
use Mockery;
use Tests\Support\{LineAdminFixture,LaborBundleFixture};
use Tests\TestCase;

class LaborRegenerationContentTest extends TestCase
{
    use LineAdminFixture,LaborBundleFixture;
    private const HOST='https://v2.csdatw.xyz';
    private const URL=self::HOST.'/admin/labor-reports/salary';
    private array $fees=[['title'=>'稿費','amount'=>600,'include_in_labor'=>false]];
    private function setupContent(): int
    {
        $this->database();$this->staff();Storage::fake('labor_private');Http::preventStrayRequests();Http::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00:00','Asia/Taipei'));
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null]);
        foreach(['2026_12_25_000033_create_ppb_labor_reports.php','2026_12_26_000036_create_ppb_analyst_labor_details.php'] as $file)(require database_path('migrations/'.$file))->up();
        $this->bundleSchemaAndSalary();
        $source=Mockery::mock(SalaryRewardData::class)->makePartial();$source->shouldReceive('build')->andReturnUsing(function($id,$month){
            $data=app(SalaryRewardTemplate::class)->data('元',$month,array_fill_keys(['short','long','video','absence'],['rows'=>[]]));
            $data['other_fees']=$this->fees;return ['month'=>$month,'data'=>$data,'notice'=>[]];
        });$this->app->instance(SalaryRewardData::class,$source);
        return app(SalaryDocuments::class)->create(7,71,'2026-11');
    }
    private function issue(int $id): array
    {
        $salary=str_repeat('a',64);$sign=str_repeat('b',64);
        DB::table('ppb_salary_documents')->where('id',$id)->update(['send_status'=>'sent','sent_at'=>now(),'token_hash'=>hash('sha256',$salary),'expires_at'=>now()->addDays(7)]);
        DB::table('ppb_labor_reports')->update(['sent_at'=>now(),'token_hash'=>hash('sha256',$sign),'expires_at'=>now()->addDays(7)]);
        $r=DB::table('ppb_labor_reports')->sole();
        return [$salary,$sign,app(LaborReportView::class)->token($id,hash('sha256',$salary),(int)$r->id,hash('sha256',$sign))];
    }
    private function regenerate(): void
    {
        $this->post(self::URL,['analyst_id'=>7])->assertRedirect();Http::assertNothingSent();
    }
    private function assertGrants(array $tokens): void
    {
        $this->postJson(self::HOST.'/labor-salary/open',['document_token'=>$tokens[0]])->assertOk();
        $this->postJson(self::HOST.'/labor-sign/open',['sign_token'=>$tokens[1]])->assertOk();
        $this->postJson(self::HOST.'/labor-report/open',['document_token'=>$tokens[2]])->assertOk();
        $this->get(self::HOST.'/labor-report/document')->assertOk();
    }
    public function test_equal_content_keeps_both_rows_files_delivery_and_all_existing_grants_without_rendering(): void
    {
        $id=$this->setupContent();$tokens=$this->issue($id);
        $before=[DB::table('ppb_salary_documents')->sole(),DB::table('ppb_labor_reports')->sole()];$files=Storage::disk('labor_private')->allFiles();
        $this->mock(SalaryRewardPdf::class)->shouldNotReceive('render');
        $this->partialMock(\App\Services\Ppb\Labor\LaborPdf::class)->shouldNotReceive('withDefaults');
        $this->regenerate();self::assertStringContainsString('勞報內容相同',session('status'));
        self::assertEquals($before,[DB::table('ppb_salary_documents')->sole(),DB::table('ppb_labor_reports')->sole()]);
        self::assertSame($files,Storage::disk('labor_private')->allFiles());$this->assertGrants($tokens);
    }
    public function test_only_excluded_fees_refresh_salary_but_keep_labor_and_its_delivery_and_view_and_sign_grants(): void
    {
        $id=$this->setupContent();$tokens=$this->issue($id);$before=DB::table('ppb_labor_reports')->sole();$salary=app(SalaryDocuments::class)->row($id);
        $this->fees=[['id'=>1,'title'=>'TSAN','amount'=>5000,'include_in_labor'=>false,'revision'=>1]];
        $this->regenerate();$after=app(SalaryDocuments::class)->row($id);
        self::assertEquals($before,DB::table('ppb_labor_reports')->sole());self::assertNotSame($salary->pdf_path,$after->pdf_path);
        foreach(['send_status','sent_at','token_hash','expires_at'] as $field)self::assertSame($salary->$field,$after->$field);
        $data=json_decode($after->snapshot_json,true)['data'];self::assertSame(5000,app(SalaryRewardTemplate::class)->grandTotal($data));self::assertSame(0,app(SalaryRewardTemplate::class)->laborTotal($data));
        $p=new \Symfony\Component\Process\Process(['pdftotext','-raw',app(SalaryDocuments::class)->file($after),'-']);$p->mustRun();self::assertStringContainsString('TSAN（不記勞報）',$p->getOutput());self::assertStringContainsString('5,000',$p->getOutput());
        $this->assertGrants($tokens);
        // Source-only ID/revision changes are not printed content changes.
        $this->fees[0]['id']=999;$this->fees[0]['revision']=6;$this->regenerate();self::assertEquals($after,app(SalaryDocuments::class)->row($id));
    }
    public function test_legacy_without_content_snapshot_regenerates_once_then_preserves_current_pending_not_old_signature(): void
    {
        $id=$this->setupContent();$r=DB::table('ppb_labor_reports')->sole();$settlement=json_decode($r->settlement_json,true);unset($settlement['content_snapshot_encrypted']);
        Storage::disk('labor_private')->put('old-signed.pdf','retained signed history');
        DB::table('ppb_labor_reports')->update(['settlement_json'=>json_encode($settlement),'signed_path'=>'old-signed.pdf','signed_sha256'=>hash('sha256','retained signed history')]);
        $tokens=$this->issue($id);$this->regenerate();$new=DB::table('ppb_labor_reports')->sole();
        self::assertSame($r->id,$new->id);self::assertSame($r->created_at,$new->created_at);self::assertSame($r->revision+1,$new->revision);self::assertNotSame($r->blank_path,$new->blank_path);self::assertNull($new->token_hash);
        self::assertIsString(json_decode($new->settlement_json,true)['content_snapshot_encrypted']);self::assertSame('old-signed.pdf',$new->signed_path);
        self::assertSame('retained signed history',Storage::disk('labor_private')->get('old-signed.pdf'));
        $tokens=$this->issue($id);$pending=DB::table('ppb_labor_reports')->sole();$this->regenerate();self::assertEquals($pending,DB::table('ppb_labor_reports')->sole());$this->assertGrants($tokens);
    }
    public function test_changed_printed_profile_images_and_included_amount_rebuild_and_revoke_only_when_changed(): void
    {
        $id=$this->setupContent();$this->issue($id);
        $profile=['name'=>'元','phone'=>'0912345678','identity_number'=>'','registered_address'=>'','mailing_address'=>'','account'=>'','nationality'=>'domestic','payment_method'=>'bank'];
        $this->postJson(self::HOST.'/admin/analysts/7/labor-details',$profile)->assertOk();
        $before=DB::table('ppb_labor_reports')->sole();$this->regenerate();$after=DB::table('ppb_labor_reports')->sole();
        self::assertNotSame($before->blank_path,$after->blank_path);self::assertNull($after->token_hash);
        self::assertStringNotContainsString('0912345678',$after->settlement_json);
        $this->regenerate();self::assertEquals($after,DB::table('ppb_labor_reports')->sole());
        foreach(['front','back'] as $side){
            $this->issue($id);$before=DB::table('ppb_labor_reports')->sole();
            $this->post(self::HOST.'/admin/analysts/7/labor-details',$profile+[$side=>UploadedFile::fake()->image($side.'.png',20,20)],['Accept'=>'application/json'])->assertOk();
            $this->regenerate();$after=DB::table('ppb_labor_reports')->sole();self::assertSame($before->revision+1,$after->revision);self::assertNull($after->token_hash);
        }
        $this->fees=[['title'=>'1234','amount'=>3333,'include_in_labor'=>true]];$tokens=$this->issue($id);$before=DB::table('ppb_labor_reports')->sole();$this->regenerate();$after=DB::table('ppb_labor_reports')->sole();
        self::assertSame(3333,json_decode($after->settlement_json,true)['total']);self::assertSame($before->revision+1,$after->revision);
        self::assertNull($after->sent_at);self::assertNull($after->token_hash);self::assertNull($after->expires_at);
        self::assertSame('not_sent',app(SalaryDocuments::class)->row($id)->send_status);self::assertNull(app(SalaryDocuments::class)->row($id)->token_hash);
        $this->postJson(self::HOST.'/labor-sign/open',['sign_token'=>$tokens[1]])->assertNotFound();
    }
}
