<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborReports,SalaryDocuments,SalaryRewardData,SalaryRewardTemplate,LaborReportView};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Http,Storage};
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\{LineAdminFixture,LaborBundleFixture};
use Tests\TestCase;

class LaborCurrentDocumentTest extends TestCase
{
    use \Tests\Support\SignerFixture, \Tests\Support\HistoricalZeroDocuments;
    use LineAdminFixture,LaborBundleFixture;
    private const HOST='https://v2.csdatw.xyz';
    private const ADMIN=self::HOST.'/admin/labor-reports';
    private bool $withFees=false;
    private function setupCurrent(): int
    {
        $this->database();$this->staff();Storage::fake('labor_private');Http::preventStrayRequests();Http::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 23:20:00','Asia/Taipei'));
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元','display_name'=>null]);
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();$this->bundleSchemaAndSalary();
        $source=Mockery::mock(SalaryRewardData::class)->makePartial();$source->shouldReceive('build')->andReturnUsing(function($id,$month){
            $details=array_fill_keys(['short','long','video','absence'],['rows'=>[]]);$data=app(SalaryRewardTemplate::class)->data('元',$month,$details);
            if($this->withFees)$data['other_fees']=[['title'=>'TSAN','amount'=>5000,'include_in_labor'=>false],['title'=>'1234','amount'=>3333,'include_in_labor'=>true]];
            return ['month'=>$month,'data'=>$data,'notice'=>[]];
        });$this->app->instance(SalaryRewardData::class,$source);
        $this->completeSigner();
        return !$this->withFees ? $this->historicalZeroPair() : app(SalaryDocuments::class)->create(7,71,'2026-11');
    }
    private function signature(array $strokes): void
    {
        $this->withServerVariables(['REMOTE_ADDR'=>'198.51.100.23'])->withHeader('User-Agent','Mozilla/5.0 (Android)')
            ->postJson(self::HOST.'/labor-sign/submit',compact('strokes'))->assertOk();
    }
    private function text(string $path): string
    {
        $p=new Process(['pdftotext','-raw',$path,'-']);$p->mustRun();return $p->getOutput();
    }
    public function test_issued_legacy_report_without_settlement_accepts_profile_then_signature_on_same_link(): void
    {
        $this->withFees = true;
        $this->setupCurrent();
        $this->withFees = false; // A live recalculation would now return zero.
        $token = str_repeat('c', 64);
        DB::table('ppb_labor_reports')->update([
            'settlement_json' => null, 'token_hash' => hash('sha256', $token),
            'sent_at' => now(), 'expires_at' => now()->addDay(),
        ]);
        $before = DB::table('ppb_labor_reports')->sole();
        $open = fn () => $this->postJson(self::HOST.'/labor-sign/open', ['sign_token'=>$token])->assertOk()->json('profile');
        $url = $open();
        $details = $this->getJson($url)->assertOk()->json();
        $fields = ['phone'=>'0911111111', 'revision'=>$details['revision']] + $details['details'];
        $submit = $this->postJson($url, $fields)->assertOk()->assertJsonPath('missing', [])->json('submit');
        self::assertSame($url, $open());
        $this->postJson($url, ['action'=>'check'])->assertOk()->assertJsonPath('submit', $submit);
        $filled = DB::table('ppb_labor_reports')->sole();
        foreach (['id','salary_month','token_hash','sent_at','expires_at'] as $key) {
            self::assertSame($before->$key, $filled->$key);
        }
        self::assertSame($before->revision + 1, $filled->revision);
        self::assertSame(3333, json_decode($filled->settlement_json, true)['total']);
        $disk = Storage::disk('labor_private');
        $pdf = $this->text($disk->path($filled->blank_path));
        self::assertStringContainsString('0911111111', $pdf);
        self::assertStringContainsString('3,333', $pdf);
        $this->postJson($submit, ['strokes'=>[[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]])->assertOk();
        $signed = DB::table('ppb_labor_reports')->sole();
        self::assertNotNull($signed->signed_at);
        self::assertStringContainsString('3,333', $this->text($disk->path($signed->signed_path)));
        $this->postJson($url, $fields)->assertNotFound();
        self::assertEquals($signed, DB::table('ppb_labor_reports')->sole());
        Http::assertNothingSent();
    }

    public function test_current_unsigned_3333_is_viewed_in_admin_and_line_despite_retained_zero_signature_then_current_signed_version_is_viewed(): void
    {
        $salaryId=$this->setupCurrent();$r=DB::table('ppb_labor_reports')->sole();$token=str_repeat('a',64);$hash=hash('sha256',$token);
        DB::table('ppb_labor_reports')->where('id',$r->id)->update(['token_hash'=>$hash,'sent_at'=>now(),'expires_at'=>now()->addDays(7)]);
        $this->postJson(self::HOST.'/labor-sign/open',['sign_token'=>$token])->assertOk();$this->signature([[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]);
        $old=DB::table('ppb_labor_reports')->sole();$events=DB::table('ppb_labor_signature_events')->get();$disk=Storage::disk('labor_private');
        self::assertSame(0,json_decode($old->settlement_json,true)['total']);$oldPdf=$disk->get($old->signed_path);$oldPng=$disk->get($old->signature_path);
        DB::table('ppb_labor_reports')->where('id',$r->id)->update(['signed_at'=>null]);$this->withFees=true;
        app(SalaryDocuments::class)->generate(7,71,'2026-11',refreshUnsigned:true);$current=DB::table('ppb_labor_reports')->sole();
        self::assertNull($current->signed_at);self::assertSame($old->signed_path,$current->signed_path);self::assertSame(3333,json_decode($current->settlement_json,true)['total']);
        self::assertStringContainsString('3,333',$this->text($disk->path($current->blank_path)));self::assertStringNotContainsString('3,333',$this->text($disk->path($old->signed_path)));
        // Prepare an already-confirmed controlled viewing link in the fixture, without sending LINE.
        $read=str_repeat('b',64);DB::table('ppb_salary_documents')->where('id',$salaryId)->update(['send_status'=>'sent','sent_at'=>now(),'token_hash'=>hash('sha256',$read),'expires_at'=>now()->addDays(7)]);
        DB::table('ppb_labor_reports')->where('id',$r->id)->update(['sent_at'=>now(),'token_hash'=>$hash,'expires_at'=>now()->addDays(7)]);
        $view=app(LaborReportView::class)->token($salaryId,hash('sha256',$read),(int)$r->id,$hash);
        $this->postJson(self::HOST.'/labor-report/open',['document_token'=>$view])->assertOk();
        foreach([false,true] as $signed){
            if($signed){$this->postJson(self::HOST.'/labor-sign/open',['sign_token'=>$token])->assertOk();$this->signature([[[40,220],[200,40],[380,220],[550,40],[740,220],[850,40]]]);}
            $row=DB::table('ppb_labor_reports')->sole();$before=$row;$beforeEvents=DB::table('ppb_labor_signature_events')->get();
            $selected=$signed?$row->signed_path:$row->blank_path;
            $html=$this->get(self::ADMIN)->assertOk()->getContent();$dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$html);$xpath=new \DOMXPath($dom);
            $links=$xpath->query('//div[@data-document="labor"]/a');self::assertSame(2,$links->length);
            foreach($links as $link){self::assertNull(parse_url($link->getAttribute('href'),PHP_URL_QUERY));$response=$this->get($link->getAttribute('href'))->assertOk();self::assertSame($disk->get($selected),file_get_contents($response->baseResponse->getFile()->getPathname()));}
            foreach(['preview','download'] as $action)foreach(['','?kind=signed','?kind=blank'] as $query){
                $response=$this->get(self::ADMIN.'/'.$r->id.'/'.$action.$query)->assertOk()->assertHeader('Content-Type','application/pdf');
                self::assertSame($disk->path($selected),$response->baseResponse->getFile()->getPathname());self::assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
                self::assertStringStartsWith($action==='preview'?'inline;':'attachment;',$response->headers->get('Content-Disposition'));
            }
            $response=$this->get(self::HOST.'/labor-report/document')->assertOk();self::assertSame($disk->path($selected),$response->baseResponse->getFile()->getPathname());
            self::assertStringContainsString('3,333',$this->text($response->baseResponse->getFile()->getPathname()));
            self::assertSame($oldPdf,$disk->get($old->signed_path));self::assertSame($oldPng,$disk->get($old->signature_path));
            self::assertEquals($before,DB::table('ppb_labor_reports')->sole());self::assertEquals($beforeEvents,DB::table('ppb_labor_signature_events')->get());
            if(!$signed){
                $this->postJson(self::HOST.'/labor-sign/open',['sign_token'=>$token])->assertOk();$signing=$this->get(self::HOST.'/labor-sign/document')->assertOk();self::assertSame($disk->path($current->blank_path),$signing->baseResponse->getFile()->getPathname());
                self::assertEquals($events,DB::table('ppb_labor_signature_events')->get());
                if($dir=getenv('LABOR_CURRENT_EVIDENCE_DIR')){file_put_contents($dir.'/current-3333.pdf',$disk->get($selected));file_put_contents($dir.'/page.html',$html);}
            }
        }
        self::assertSame(2,DB::table('ppb_labor_signature_events')->count());Http::assertNothingSent();
    }
}
