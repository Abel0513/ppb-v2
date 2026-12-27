<?php
namespace App\Http\Controllers\Ppb;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Schema};

/** Owner-only (same LaborAccess route middleware); never expose private paths or tokens. */
final class LaborSignatureHistoryController
{
    public function __invoke(Request $request,int $report)
    {
        $request->validate(['page'=>['sometimes','integer','min:1']]);
        $row=DB::table('ppb_labor_reports as r')->join('ppb_analysts as a','a.id','=','r.analyst_id')
            ->where('r.id',$report)->first(['r.id','r.salary_month','r.signed_at','a.name','a.display_name']);abort_unless($row,404);
        $ready=Schema::hasTable('ppb_labor_signature_events');
        $events=$ready?DB::table('ppb_labor_signature_events')->where('labor_report_id',$report)->orderByDesc('id')->paginate(10):null;
        return response()->json(['analyst'=>$row->display_name?:$row->name,'salary_month'=>$row->salary_month,'ready'=>$ready,
            'current_signed_at'=>$row->signed_at?CarbonImmutable::parse($row->signed_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i:s'):null,
            'events'=>$events?$events->getCollection()->map(fn($e)=>['id'=>(int)$e->id,'report_revision'=>(int)$e->report_revision,
                'signed_at'=>CarbonImmutable::parse($e->signed_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i:s'),
                'ip_address'=>$e->ip_address,'user_agent'=>$e->user_agent,
                'signature_sha256'=>$e->signature_sha256,'signed_sha256'=>$e->signed_sha256])->all():[],
            'page'=>$events?->currentPage()??1,'last_page'=>$events?->lastPage()??1,'total'=>$events?->total()??0],200,['Cache-Control'=>'private, no-store']);
    }
}
