<?php
namespace App\Http\Controllers\Ppb;

use App\Models\PpbAnalyst;
use App\Services\Ppb\Labor\LaborReports;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Validation\ValidationException;

class LaborController
{
    public function index(Request $request)
    {
        abort_unless(\Illuminate\Support\Facades\Schema::hasTable('ppb_labor_reports'),503,'勞報簽名資料表尚未建立，請依既有 migration 閘門處理。');
        $previousMonth=app(\App\Services\Ppb\Labor\SalaryRewardData::class)->previousMonth();
        $input=$request->validate(['salary_month'=>['nullable','date_format:Y-m'],'signature_month'=>['nullable','date_format:Y-m']]);
        $salaryMonth=$input['salary_month']??$previousMonth;
        $signatureMonths=DB::table('ppb_labor_reports')->whereNotNull('created_at')->distinct()->pluck('created_at')
            ->map(fn($at)=>\Carbon\CarbonImmutable::parse($at,'UTC')->tz('Asia/Taipei')->format('Y-m'))->unique()->sortDesc()->values();
        $signatureMonth=$input['signature_month']??$previousMonth;
        $signatureMonths=$signatureMonths->push($previousMonth)->push($signatureMonth)->unique()->sortDesc()->values();
        $signatureStart=\Carbon\CarbonImmutable::createFromFormat('!Y-m',$signatureMonth,'Asia/Taipei');
        $analysts=PpbAnalyst::where('status','active')->orderBy('id')->get(['id','name','display_name']);
        $reports=DB::table('ppb_labor_reports as r')->join('ppb_analysts as a','a.id','=','r.analyst_id')
            ->where('r.created_at','>=',$signatureStart->utc()->toDateTimeString())->where('r.created_at','<',$signatureStart->addMonth()->utc()->toDateTimeString())
            ->orderByDesc('r.id')->select(['r.id','r.analyst_id','r.revision','r.sent_at','r.signed_at','r.signed_path','r.created_at','r.expires_at','r.send_started_at','a.name','a.display_name'])->paginate(20)->appends(['signature_month'=>$signatureMonth,'salary_month'=>$salaryMonth]+$request->only('salary_page'));
        $salaryReady=\Illuminate\Support\Facades\Schema::hasTable('ppb_salary_documents');
        $salaryMonths=($salaryReady?DB::table('ppb_salary_documents')->distinct()->pluck('salary_month'):collect())
            ->push($previousMonth)->push($salaryMonth)->unique()->sortDesc()->values();
        $salaryDocuments=$salaryReady?DB::table('ppb_salary_documents as d')->join('ppb_analysts as a','a.id','=','d.analyst_id')
            ->where('d.salary_month',$salaryMonth)->orderByDesc('d.id')->select(['d.id','d.salary_month','d.created_at','d.send_status','d.sent_at','d.expires_at','d.revision','a.name','a.display_name'])->paginate(20,['*'],'salary_page')->appends(['salary_month'=>$salaryMonth,'signature_month'=>$signatureMonth]+$request->only('page')):null;
        return view('ppb.labor.index',compact('analysts','reports','salaryReady','salaryDocuments','salaryMonth','salaryMonths','signatureMonth','signatureMonths'));
    }
    public function create(Request $request,LaborReports $reports)
    {
        $data=$request->validate(['analyst_id'=>['required','integer','min:1']]);
        try { $result=$reports->createWithDefaults((int)$data['analyst_id'],(int)$request->user('ppb')->id); }
        catch (HttpExceptionInterface|ValidationException $e) { throw $e; }
        catch (\Throwable) { abort(503,'勞報暫時無法產生，請確認私人儲存空間及資料表已就緒。'); }
        $message=$result['created']?'勞報已產生。':($result['updated']?'已依最新勞報資料更新這張勞報單。':'此筆勞報已簽署，沒有更新。');
        if ($result['updated'] && $result['link_invalidated']) $message.="\n舊簽名連結已失效，請重新發送簽名連結。";
        if ($result['created'] || $result['updated']) {
            if ($result['missing']) $message.="\n缺少資料：".implode('、',$result['missing']).'。';
            elseif ($result['created']) $message.='已導入勞報資料。';
        }
        return redirect()->route('ppb.labor.index')->with('status',$message);
    }
    public function send(Request $request,int $report,LaborReports $reports)
    {
        $data=$request->validate(['revision'=>['required','integer','min:1']]);
        try { $sent=$reports->send($report,(int)$data['revision']); }
        catch (HttpExceptionInterface|ValidationException $e) { throw $e; }
        catch (\Throwable) { abort(503,'發送結果未確認，請重新整理後再查詢；未記錄私人連結。'); }
        return redirect()->route('ppb.labor.index')->with('status',$sent?'簽名連結已透過 LINE 發送。':'未發送：LINE 開關或發送設定未就緒，或發送未獲確認。');
    }
    public function download(Request $request,int $report,LaborReports $reports)
    {
        return $this->document($request,$report,$reports,false);
    }
    public function preview(Request $request,int $report,LaborReports $reports)
    {
        return $this->document($request,$report,$reports,true);
    }
    private function document(Request $request,int $report,LaborReports $reports,bool $inline)
    {
        $kind=$request->validate(['kind'=>['nullable','in:blank,signed']])['kind']??'signed';
        $row=DB::table('ppb_labor_reports')->where('id',$report)->first(); abort_unless($row,404);
        $path=$kind==='blank'?$row->blank_path:$row->signed_path;
        $sha=$kind==='blank'?$row->template_sha256:$row->signed_sha256;
        abort_unless($path && $sha,404);
        try { abort_unless(hash_equals($sha,hash('sha256',$reports->disk()->get($path))),503); }
        catch (\Throwable) { abort(503,'檔案暫時無法核對。'); }
        if ($inline) return response()->file($reports->disk()->path($path),['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="labor-report-'.$row->id.'.pdf"']);
        return response()->download($reports->disk()->path($path),'labor-report-'.$row->id.'.pdf',['Content-Type'=>'application/pdf']);
    }
}
