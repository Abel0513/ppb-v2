<?php
namespace App\Services\Ppb\Labor;

use Illuminate\Support\Facades\DB;

/** Read-only union of document keys: no backfill or per-row queries. */
final class LaborDocumentList
{
    public function months(bool $salaryReady)
    {
        $months=DB::table('ppb_labor_reports')->select('salary_month')->whereNotNull('salary_month');
        if($salaryReady)$months->union(DB::table('ppb_salary_documents')->select('salary_month'));
        return DB::query()->fromSub($months,'months')->distinct()->orderByDesc('salary_month')->pluck('salary_month');
    }
    public function page(string $month,bool $salaryReady)
    {
        $keys=DB::table('ppb_labor_reports')->distinct()->select('analyst_id','salary_month')->where('salary_month',$month);
        if($salaryReady)$keys->union(DB::table('ppb_salary_documents')->select('analyst_id','salary_month')->where('salary_month',$month));
        $reports=DB::table('ppb_labor_reports')->selectRaw('analyst_id, salary_month, MAX(id) AS doc_id, COUNT(*) AS doc_count')
            ->where('salary_month',$month)->groupBy('analyst_id','salary_month');
        $query=DB::query()->fromSub($keys,'k')->join('ppb_analysts as a','a.id','=','k.analyst_id')
            ->leftJoinSub($reports,'rg',fn($j)=>$j->on('rg.analyst_id','=','k.analyst_id')->on('rg.salary_month','=','k.salary_month'))
            ->leftJoin('ppb_labor_reports as r',fn($j)=>$j->on('r.id','=','rg.doc_id')->where('rg.doc_count',1))
            ->select(['k.analyst_id','k.salary_month','a.name','a.display_name','r.id as report_id','r.revision as report_revision',
                'r.created_at as report_created_at','r.sent_at as report_sent_at','r.signed_at','r.signed_path',
                'r.expires_at as report_expires_at','r.send_started_at as report_send_started_at'])
            ->selectRaw('COALESCE(rg.doc_count,0) AS report_count');
        if($salaryReady) {
            $salaries=DB::table('ppb_salary_documents')->selectRaw('analyst_id, salary_month, MAX(id) AS doc_id, COUNT(*) AS doc_count')
                ->where('salary_month',$month)->groupBy('analyst_id','salary_month');
            $query->leftJoinSub($salaries,'dg',fn($j)=>$j->on('dg.analyst_id','=','k.analyst_id')->on('dg.salary_month','=','k.salary_month'))
                ->leftJoin('ppb_salary_documents as d',fn($j)=>$j->on('d.id','=','dg.doc_id')->where('dg.doc_count',1))
                ->addSelect(['d.id as salary_id','d.revision as salary_revision','d.created_at as salary_created_at','d.send_status','d.expires_at as salary_expires_at'])
                ->selectRaw('COALESCE(dg.doc_count,0) AS salary_count')->orderByRaw('COALESCE(d.created_at,r.created_at) DESC');
        } else {
            $query->selectRaw('NULL AS salary_id, NULL AS salary_revision, NULL AS salary_created_at, NULL AS send_status, NULL AS salary_expires_at, 0 AS salary_count')
                ->orderByDesc('r.created_at');
        }
        // Ambiguous legacy duplicates remain a single warning row; never pick an arbitrary PDF.
        return $query->orderBy('k.analyst_id')->paginate(20)->appends(['month'=>$month]);
    }
}
