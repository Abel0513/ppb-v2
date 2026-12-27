<?php
namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Labor\{LaborReportView,LaborReports};
use Illuminate\Http\Request;

class LaborReportViewController
{
    public function show() { return view('ppb.labor.salary-link',['laborView'=>true]); }
    public function open(Request $request,LaborReportView $view)
    {
        $request->session()->forget('ppb_labor_view_grant');
        $data=$request->validate(['document_token'=>['required','string','max:2048']]);
        $grant=$view->open($data['document_token']);
        $request->session()->migrate(true);$request->session()->put('ppb_labor_view_grant',$grant);
        return response()->json(['ok'=>true]);
    }
    public function document(Request $request,LaborReportView $view,LaborReports $reports)
    {
        $report=$view->authorized($request->session()->get('ppb_labor_view_grant',[]));
        return response()->file($reports->viewFile($report),['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="labor-report.pdf"']);
    }
}
