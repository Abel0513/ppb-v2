<?php
namespace App\Services\Ppb\Labor;

use App\Services\Ppb\Line\LineMessaging;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One HTTP delivery, one claim for both documents; no private links in logs. */
final class LaborCardDelivery
{
    public function salary(int $id,int $revision): bool
    {
        $row=app(SalaryDocuments::class)->row($id);
        abort_unless($row->salary_month===app(SalaryRewardData::class)->previousMonth(),422,'只能發送上個月勞務報酬單，舊月份仍可預覽及下載。');
        return $this->deliver($row,$revision,null,null);
    }
    public function report(int $id,int $revision): bool
    {
        $report=DB::table('ppb_labor_reports')->where('id',$id)->first();abort_unless($report,404);
        $rows=DB::table('ppb_salary_documents')->where('analyst_id',$report->analyst_id)->where('salary_month',$report->salary_month)->limit(2)->get();
        abort_unless($rows->count()===1,422,'找不到唯一的同月份報酬單，請先產生報酬單。');
        // This entry retains the existing signature action's historical-month access.
        return $this->deliver($rows->first(),null,$id,$revision);
    }
    private function deliver(object $row,?int $salaryRevision,?int $reportId,?int $reportRevision): bool
    {
        $user=app(LaborRecipient::class)->forAnalyst((int)$row->analyst_id);
        $base=parse_url((string)config('app.url'));
        abort_unless(is_array($base)&&($base['scheme']??'')==='https'&&!empty($base['host'])
            &&!isset($base['user'])&&!isset($base['pass'])&&!isset($base['query'])&&!isset($base['fragment']),422,'文件網址必須使用自有 HTTPS 網域。');
        $readToken=bin2hex(random_bytes(32));$signToken=bin2hex(random_bytes(32));$claim=(string)Str::uuid();
        // Notice is computed at send time as before; no external HTTP inside this transaction.
        $notice=app(SalaryRewardData::class)->notice((int)$row->analyst_id,$row->salary_month);
        $claimed=DB::transaction(function()use($row,$salaryRevision,$reportId,$reportRevision,$claim){
            DB::table('ppb_analysts')->where('id',$row->analyst_id)->lockForUpdate()->first();
            $salary=DB::table('ppb_salary_documents')->where('id',$row->id)->lockForUpdate()->first();abort_unless($salary,404);
            abort_unless($salary->analyst_id===$row->analyst_id && $salary->salary_month===$row->salary_month,409,'報酬單狀態已變更，請重新整理。');
            if($salaryRevision!==null)abort_unless((int)$salary->revision===$salaryRevision,409,'報酬單狀態已變更，請重新整理。');
            $this->notBusy($salary);
            $reports=DB::table('ppb_labor_reports')->where('analyst_id',$salary->analyst_id)->where('salary_month',$salary->salary_month)->orderBy('id')->lockForUpdate()->limit(2)->get();
            abort_if($reports->count()>1,409,'同月份勞報單已有多筆紀錄，請核對後再發送。');
            $report=$reports->first();
            if(!$report) {
                abort_if($reportId!==null,409,'簽名狀態已變更，請重新整理。');
                $snapshot=json_decode($salary->snapshot_json,true,512,JSON_THROW_ON_ERROR);
                abort_unless(($snapshot['month']??null)===$salary->salary_month,503,'報酬單資料月份無法核對。');
                $id=app(LaborReports::class)->createWithDefaults((int)$salary->analyst_id,(int)$salary->created_by_account_id,$salary->salary_month,app(SalaryRewardTemplate::class)->laborTotal($snapshot['data']))['id'];
                $report=DB::table('ppb_labor_reports')->where('id',$id)->lockForUpdate()->first();
            }
            if($reportId!==null)abort_unless((int)$report->id===$reportId && (int)$report->revision===$reportRevision,409,'簽名狀態已變更，請重新整理。');
            $this->notBusy($report);
            app(SalaryDocuments::class)->file($salary);app(LaborReports::class)->viewFile($report);
            $values=['send_request_id'=>$claim,'send_started_at'=>now(),'token_hash'=>null,'expires_at'=>null,'sent_at'=>null,'updated_at'=>now()];
            DB::table('ppb_salary_documents')->where('id',$salary->id)->update($values+['send_status'=>'processing','revision'=>$salary->revision+1]);
            // Keep the previous signature intact until LINE and both claims confirm delivery.
            DB::table('ppb_labor_reports')->where('id',$report->id)->update($values+['revision'=>$report->revision+1]);
            return ['salary'=>$salary,'report'=>$report];
        },1);
        $salary=$claimed['salary'];$report=$claimed['report'];
        $ok=false;$confirmed=false;
        try {
            $snapshot=json_decode($salary->snapshot_json,true,512,JSON_THROW_ON_ERROR);
            $root=rtrim((string)config('app.url'),'/');
            $card=app(SalaryRewardCard::class)->message($snapshot['data']['analyst_name'],$salary->salary_month,$notice,
                $root.'/labor-salary#'.$readToken,$root.'/labor-report#'.app(LaborReportView::class)->token((int)$salary->id,hash('sha256',$readToken),(int)$report->id,hash('sha256',$signToken)),$root.'/labor-sign#'.$signToken);
            $ok=app(LineMessaging::class)->pushPrivateFlex($user,$card);
        } finally {
            $confirmed=DB::transaction(function()use($salary,$report,$claim,$ok,$readToken,$signToken){
                DB::table('ppb_analysts')->where('id',$salary->analyst_id)->lockForUpdate()->first();
                $s=DB::table('ppb_salary_documents')->where('id',$salary->id)->lockForUpdate()->first();
                $r=DB::table('ppb_labor_reports')->where('id',$report->id)->lockForUpdate()->first();
                $both=$s && $r && $s->send_request_id===$claim && $r->send_request_id===$claim;
                $delivered=$ok && $both;
                $values=['sent_at'=>$delivered?now():null,'expires_at'=>$delivered?now()->addDays(LaborReports::LINK_DAYS):null,
                    'send_request_id'=>null,'send_started_at'=>null,'updated_at'=>now()];
                // A lost/replaced claim never publishes half of a delivery's credentials.
                DB::table('ppb_salary_documents')->where('id',$salary->id)->where('send_request_id',$claim)
                    ->update($values+['send_status'=>$delivered?'sent':'unconfirmed','token_hash'=>$delivered?hash('sha256',$readToken):null]);
                DB::table('ppb_labor_reports')->where('id',$report->id)->where('send_request_id',$claim)
                    ->update($values+['token_hash'=>$delivered?hash('sha256',$signToken):null,
                        // Successful resend reopens this row; retain the previous PDF/PNG until re-signing.
                        ...($delivered?['signed_at'=>null]:[])]);
                return $delivered;
            },1);
        }
        return $confirmed;
    }
    private function notBusy(object $row): void
    {
        abort_if($row->send_started_at && CarbonImmutable::parse($row->send_started_at)->gt(now()->subMinutes(2)),409,'正在發送，請稍候再查詢。');
    }
}
