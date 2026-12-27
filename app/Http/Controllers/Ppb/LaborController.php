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
        $input=$request->validate(['month'=>['nullable','date_format:Y-m'],'salary_month'=>['nullable','date_format:Y-m'],'signature_month'=>['nullable','date_format:Y-m']]);
        // Old bookmarked filters map to one month; new UI and pagination use only month/page.
        $month=$input['month']??$input['salary_month']??$input['signature_month']??$previousMonth;
        abort_unless(\Illuminate\Support\Facades\Schema::hasColumn('ppb_labor_reports','salary_month'),503,'勞報月份資料表尚未更新，請依既有 migration 閘門處理。');
        $salaryReady=\Illuminate\Support\Facades\Schema::hasTable('ppb_salary_documents');
        $list=app(\App\Services\Ppb\Labor\LaborDocumentList::class);
        $months=$list->months($salaryReady)->push($previousMonth)->push($month)->unique()->sortDesc()->values();
        $documents=$list->page($month,$salaryReady);
        $analysts=PpbAnalyst::where('status','active')->orderBy('id')->get(['id','name','display_name']);
        return view('ppb.labor.index',compact('analysts','documents','salaryReady','month','months','previousMonth'));
    }

    public function create(Request $request,LaborReports $reports)
    {
        // Compatibility for already-open old forms: this action now generates both documents.
        return app(SalaryDocumentController::class)->create($request,app(\App\Services\Ppb\Labor\SalaryDocuments::class));
    }
    public function send(Request $request,int $report,LaborReports $reports)
    {
        $data=$request->validate(['revision'=>['required','integer','min:1']]);
        try { $sent=$reports->send($report,(int)$data['revision']); }
        catch (HttpExceptionInterface|ValidationException $e) { throw $e; }
        catch (\Throwable) { abort(503,'發送結果未確認，請重新整理後再查詢；未記錄私人連結。'); }
        return redirect()->route('ppb.labor.index')->with('status',$sent?'報酬單與勞報單卡片已透過 LINE 發送。':'未發送：LINE 開關或發送設定未就緒，或發送未獲確認。');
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
