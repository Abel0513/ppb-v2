<?php
namespace App\Services\Ppb\Labor;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Crypt,DB};

/** Separate read-only capability, bound to both delivery hashes; no extra DB column. */
final class LaborReportView
{
    public function token(int $salaryId,string $salaryHash,int $reportId,string $reportHash): string
    {
        return Crypt::encryptString(json_encode(['purpose'=>'labor-report-view','salary'=>['id'=>$salaryId,'hash'=>$salaryHash],
            'report_id'=>$reportId,'report_hash'=>$reportHash],JSON_THROW_ON_ERROR));
    }
    public function open(string $token): array
    {
        $decoded=base64_decode($token,true);
        abort_unless(is_string($decoded) && base64_encode($decoded)===$token,404,'文件連結無效。');
        try { $grant=json_decode(Crypt::decryptString($token),true,512,JSON_THROW_ON_ERROR); }
        catch(\Throwable){abort(404,'文件連結無效。');}
        abort_unless(is_array($grant) && ($grant['purpose']??null)==='labor-report-view',404,'文件連結無效。');
        $this->authorized($grant);
        return $grant;
    }
    public function authorized(array $grant): object
    {
        abort_unless(($grant['purpose']??null)==='labor-report-view' && is_array($grant['salary']??null),404,'文件連結無效。');
        $salary=app(SalaryDocuments::class)->authorized($grant['salary']);
        $report=DB::table('ppb_labor_reports')->where('id',$grant['report_id']??0)
            ->where('analyst_id',$salary->analyst_id)->where('salary_month',$salary->salary_month)->first();
        abort_unless($report && is_string($grant['report_hash']??null) && is_string($report->token_hash)
            && hash_equals($report->token_hash,$grant['report_hash']),404,'文件連結無效。');
        abort_unless($report->sent_at && !$report->send_request_id,404,'文件連結無效。');
        abort_if(!$report->expires_at || CarbonImmutable::parse($report->expires_at)->lte(now()),410,'文件連結已過期。');
        // signed_at is intentionally allowed; viewing never consumes or reopens a signature.
        return $report;
    }
}
