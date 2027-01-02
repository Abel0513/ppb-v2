<?php
namespace App\Services\Ppb\Labor;
use App\Models\PpbAnalyst;

use App\Services\Ppb\Evaluation\RatingMonthCompletion;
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
    /** CLI only. No alternate recipient, no creation and no reopening a signature. */
    public function testUnsigned(int $analyst, string $month, bool $confirm): bool
    {
        abort_if($analyst === PpbAnalyst::AUTO_WRITER_ID, 422, '自動上稿帳號不可發送。');
        $key = ['analyst_id'=>$analyst, 'salary_month'=>$month];
        $reports = DB::table('ppb_labor_reports')->where($key)->limit(2)->get();
        $salaries = DB::table('ppb_salary_documents')->where($key)->limit(2)->get();
        abort_unless($reports->count() === 1 && $salaries->count() === 1, 422, '找不到唯一的同月勞報單及報酬單。');
        $report = $reports->first();
        $salary = $salaries->first();
        abort_if($report->signed_at, 409, '勞報單已簽名，不可測試發送。');
        $this->notBusy($report);
        $this->notBusy($salary);
        $snapshot = json_decode($salary->snapshot_json, true, 512, JSON_THROW_ON_ERROR);
        abort_unless(($snapshot['month'] ?? null) === $month, 409, '報酬單月份無法核對。');
        $data = $snapshot['data'];
        $template = app(SalaryRewardTemplate::class);
        abort_if($template->grandTotal($data) <= 0, 422, PayrollMonths::ZERO_NOTICE);
        if (PayrollMonths::ready()) {
            $amount = $data['carry']['accrued'] ?? $template->laborTotal($data);
            abort_if($amount < PayrollMonths::LIMIT, 422, '未達勞報簽名門檻。');
        }
        if (!$confirm) {
            if (!RatingMonthCompletion::allowsSalary($month)) {
                throw new RatingIncomplete();
            }
            app(LaborRecipient::class)->forAnalyst($analyst);
            app(SalaryDocuments::class)->file($salary);
            app(LaborReports::class)->viewFile($report);
            return false;
        }

        return $this->deliver($salary, $salary->revision, $report->id, $report->revision, unsignedOnly: true);
    }

    private function deliver(object $row,?int $salaryRevision,?int $reportId,?int $reportRevision,bool $unsignedOnly=false): bool
    {
        abort_if((int) $row->analyst_id === PpbAnalyst::AUTO_WRITER_ID, 422, '自動上稿帳號僅統計節省費用，不產生或發送單據。');
        if (! RatingMonthCompletion::allowsSalary($row->salary_month)) {
            throw new RatingIncomplete();
        }
        $user=app(LaborRecipient::class)->forAnalyst((int)$row->analyst_id);
        $base=parse_url((string)config('app.url'));
        abort_unless(is_array($base)&&($base['scheme']??'')==='https'&&!empty($base['host'])
            &&!isset($base['user'])&&!isset($base['pass'])&&!isset($base['query'])&&!isset($base['fragment']),422,'文件網址必須使用自有 HTTPS 網域。');
        $claim=(string)Str::uuid();
        // Notice is computed at send time as before; no external HTTP inside this transaction.
        $notice=app(SalaryRewardData::class)->notice((int)$row->analyst_id,$row->salary_month);
        $claimed=DB::transaction(function()use($row,$salaryRevision,$reportId,$reportRevision,$claim,$user,$unsignedOnly){
            DB::table('ppb_analysts')->where('id',$row->analyst_id)->lockForUpdate()->first();
            $salary=DB::table('ppb_salary_documents')->where('id',$row->id)->lockForUpdate()->first();abort_unless($salary,404);
            abort_unless($salary->analyst_id===$row->analyst_id && $salary->salary_month===$row->salary_month,409,'報酬單狀態已變更，請重新整理。');
            if($salaryRevision!==null)abort_unless((int)$salary->revision===$salaryRevision,409,'報酬單狀態已變更，請重新整理。');
            $this->notBusy($salary);
            $reports=DB::table('ppb_labor_reports')->where('analyst_id',$salary->analyst_id)->where('salary_month',$salary->salary_month)->orderBy('id')->lockForUpdate()->limit(2)->get();
            abort_if($reports->count()>1,409,'同月份勞報單已有多筆紀錄，請核對後再發送。');
            $report=$reports->first();
            if ($unsignedOnly) {
                abort_unless($report && !$report->signed_at, 409, '找不到未簽名的勞報單。');
            }
            $monthly=PayrollMonths::ready();
            $snapshot=json_decode($salary->snapshot_json,true,512,JSON_THROW_ON_ERROR);
            $period=$snapshot['data']['carry']??null;
            if ($monthly && !$period) {
                // A pre-migration issued document may already be signed. Do not re-settle its history.
                $amount=app(SalaryRewardTemplate::class)->laborTotal($snapshot['data']);
                $period=['first_month'=>$salary->salary_month,'salary_month'=>$salary->salary_month,'amount'=>$amount,'accrued'=>$amount];
                PayrollMonths::record('analyst',$salary->analyst_id,$period);
            }
            $salaryOnly=$monthly && $period['accrued']<PayrollMonths::LIMIT;
            if ($salaryOnly) $report=null;
            if(!$report && !$salaryOnly) {
                abort_if($reportId!==null,409,'簽名狀態已變更，請重新整理。');
                $snapshot=json_decode($salary->snapshot_json,true,512,JSON_THROW_ON_ERROR);
                abort_unless(($snapshot['month']??null)===$salary->salary_month,503,'報酬單資料月份無法核對。');
                abort_if(app(SalaryRewardTemplate::class)->grandTotal($snapshot['data']) <= 0, 422, PayrollMonths::ZERO_NOTICE);
                $id=app(LaborReports::class)->createWithDefaults((int)$salary->analyst_id,(int)$salary->created_by_account_id,$salary->salary_month,$period['accrued']??app(SalaryRewardTemplate::class)->laborTotal($snapshot['data']))['id'];
                $report=DB::table('ppb_labor_reports')->where('id',$id)->lockForUpdate()->first();
            }
            if($reportId!==null)abort_unless($report && (int)$report->id===$reportId && (int)$report->revision===$reportRevision,409,'簽名狀態已變更，請重新整理。');
            if($report) $this->notBusy($report);
            if ($monthly) abort_unless($user===app(LaborRecipient::class)->forAnalyst($salary->analyst_id),409,'綁定已變更，請重新整理。');
            $link=$monthly?PayrollMonths::issue('analyst',$salary->analyst_id,$salary->salary_month,$salary->created_by_account_id):null;
            app(SalaryDocuments::class)->file($salary);if($report) app(LaborReports::class)->viewFile($report);
            $values=['send_request_id'=>$claim,'send_started_at'=>now(),'token_hash'=>null,'expires_at'=>null,'sent_at'=>null,'updated_at'=>now()];
            DB::table('ppb_salary_documents')->where('id',$salary->id)->update($values+['send_status'=>'processing','revision'=>$salary->revision+1]);
            // Keep the previous signature intact until LINE and both claims confirm delivery.
            if($report) DB::table('ppb_labor_reports')->where('id',$report->id)->update($values+['revision'=>$report->revision+1]);
            return ['salary'=>$salary,'report'=>$report,'link'=>$link];
        },1);
        $salary=$claimed['salary'];$report=$claimed['report'];$link=$claimed['link'];
        $readToken=$link?null:bin2hex(random_bytes(32));
        $signToken=$link?null:bin2hex(random_bytes(32));
        $ok=false;$confirmed=false;
        try {
            $snapshot=json_decode($salary->snapshot_json,true,512,JSON_THROW_ON_ERROR);
            $root=rtrim((string)config('app.url'),'/');
            $card=app(SalaryRewardCard::class)->message($snapshot['data']['analyst_name'],$salary->salary_month,$notice,
                $link?$link[1].'.reward':$root.'/labor-salary#'.$readToken,
                $link?$link[1].'.labor':$root.'/labor-report#'.app(LaborReportView::class)->token((int)$salary->id,hash('sha256',$readToken),(int)$report->id,hash('sha256',$signToken)) ,$link?$link[1].'.sign':$root.'/labor-sign#'.$signToken);
            if (!$report) $card['contents']['footer']['contents']=array_slice($card['contents']['footer']['contents'],0,1);
            $ok=app(LineMessaging::class)->pushPrivateFlex($user,$card);
        } finally {
            $confirmed=DB::transaction(function()use($salary,$report,$claim,$ok,$readToken,$signToken,$link){
                DB::table('ppb_analysts')->where('id',$salary->analyst_id)->lockForUpdate()->first();
                $s=DB::table('ppb_salary_documents')->where('id',$salary->id)->lockForUpdate()->first();
                $r=$report?DB::table('ppb_labor_reports')->where('id',$report->id)->lockForUpdate()->first():null;
                $both=$s && $s->send_request_id===$claim && (!$report || ($r && $r->send_request_id===$claim));
                $delivered=$ok && $both;
                if ($link && $delivered) {
                    $shared=DB::table('ppb_payroll_months')->where('id',$link[0])->lockForUpdate()->first();
                    $delivered=$shared && hash_equals((string)$shared->token_hash,hash('sha256',parse_url($link[1],PHP_URL_FRAGMENT)));
                    if ($delivered) DB::table('ppb_payroll_months')->where('id',$link[0])->update(['sent_at'=>now()]);
                }
                $values=['sent_at'=>$delivered?now():null,'expires_at'=>$delivered?($shared->expires_at??now()->addDays(LaborReports::LINK_DAYS)):null,
                    'send_request_id'=>null,'send_started_at'=>null,'updated_at'=>now()];
                // A lost/replaced claim never publishes half of a delivery's credentials.
                DB::table('ppb_salary_documents')->where('id',$salary->id)->where('send_request_id',$claim)
                    ->update($values+['send_status'=>$delivered?'sent':'unconfirmed','token_hash'=>$delivered && !$link?hash('sha256',$readToken):null]);
                if($report) DB::table('ppb_labor_reports')->where('id',$report->id)->where('send_request_id',$claim)
                    ->update($values+['token_hash'=>$delivered && !$link?hash('sha256',$signToken):null,
                        // Successful resend reopens this row; retain the previous PDF/PNG until re-signing.
                        ...($delivered && !$link?['signed_at'=>null]:[])]);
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
