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
    public function bundle(Request $request, \App\Services\Ppb\Labor\SignedLaborBundle $bundle)
    {
        $month = $request->validate(['month' => 'required|date_format:Y-m'])['month'];
        $selection = $bundle->select($month);
        if (!$request->boolean('download')) {
            return response()->json(['count' => count($selection['signed']), 'pending' => $selection['pending']]);
        }

        return response($bundle->pdf($selection['signed']), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="labor-'.$month.'.pdf"',
        ]);
    }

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
        $periods=\App\Services\Ppb\Labor\PayrollMonths::ready()
            ? DB::table('ppb_payroll_months')->select('kind','person_id','first_month','salary_month','accrued','sent_at','expires_at','token_hash')
                ->where('salary_month',$month)->get()->keyBy(fn($p)=>$p->kind.':'.$p->person_id)
            : collect();
        $staffDelivery=[];
        $staffIds=$documents->pluck('staff_id')->filter();
        if ($staffIds->isNotEmpty() && \Illuminate\Support\Facades\Schema::hasTable('ppb_staff_document_links')) {
            $contacts=DB::table('ppb_line_pending_contacts')->whereIn('staff_id',$staffIds)
                ->where('realm_hash',app(\App\Services\Ppb\Line\LineWebhook::class)->realm())->get()->keyBy('staff_id');
            $rows=app(\App\Services\Ppb\StaffPayroll::class)->staff($month);
            $links=DB::table('ppb_staff_document_links')->whereIn('staff_id',$staffIds)->where('salary_month',$month)
                ->latest('id')->get()->groupBy('staff_id');
            foreach ($staffIds as $id) {
                if (!isset($rows[$id])) continue;
                $contact=$contacts->get($id);
                $hash=app(\App\Services\Ppb\Labor\StaffDocuments::class)->fingerprint($rows[$id],$month);
                $current=$links->get($id,collect())->whereStrict('content_hash',$hash);
                $shared=$periods->get('staff:'.$id);
                $staffDelivery[$id]=[
                    'zero'=>$rows[$id]['total'] <= 0,
                    'carry'=>$rows[$id]['carry']??null,
                    'revision'=>$contact ? app(\App\Services\Ppb\Line\LinePendingContacts::class)->version($contact) : null,
                    'signed'=>$current->whereNotNull('signed_at')->isNotEmpty(),
                    'active'=>$shared?->token_hash && now()->lt($shared->expires_at) ? $shared : $current->whereNotNull('token_hash')->where('expires_at','>',now()->toDateTimeString())->first(),
                ];
            }
        }
        $writer = PpbAnalyst::find(PpbAnalyst::AUTO_WRITER_ID, ['id', 'name', 'display_name']);
        $savings = null;
        if ($writer) {
            try {
                $snapshot = app(\App\Services\Ppb\Labor\SalaryRewardData::class)->build($writer->id, $month);
                $savings = max(0, app(\App\Services\Ppb\Labor\SalaryRewardTemplate::class)->grandTotal($snapshot['data']));
            } catch (\Throwable $error) {
                // Keep document management available without reporting missing data as zero.
                report($error);
            }
        }
        $analysts=PpbAnalyst::whereKeyNot(PpbAnalyst::AUTO_WRITER_ID)->where('status','active')->orderBy('id')->get(['id','name','display_name']);
        return view('ppb.labor.index',compact('writer','savings','periods','staffDelivery','analysts','documents','salaryReady','month','months','previousMonth'));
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
        // Accept old bookmarked kind parameters, but never let them select a historical signature.
        $request->validate(['kind'=>['nullable','in:blank,signed']]);
        $row=DB::table('ppb_labor_reports')->where('id',$report)->first(); abort_unless($row,404);
        $path=$reports->viewFile($row);
        if ($inline) return response()->file($path,['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="labor-report-'.$row->id.'.pdf"']);
        return response()->download($path,'labor-report-'.$row->id.'.pdf',['Content-Type'=>'application/pdf']);
    }
}
