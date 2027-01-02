<?php

namespace Tests\Support;

use App\Services\Ppb\Labor\{LaborReports, SalaryRewardData, SalaryRewardPdf, SalaryRewardTemplate};
use Illuminate\Support\Facades\{DB, Storage};

trait HistoricalZeroDocuments
{
    /** Import an old fixture pair without using the new generation gate. */
    private function historicalZeroPair(): int
    {
        $month = '2026-11';
        $snapshot = app(SalaryRewardData::class)->build(7, $month);
        self::assertSame(0, app(SalaryRewardTemplate::class)->grandTotal($snapshot['data']));
        $bytes = app(SalaryRewardPdf::class)->render($snapshot['data']);
        Storage::disk('labor_private')->put('salary/legacy.pdf', $bytes);
        app(LaborReports::class)->createWithDefaults(7, 71, $month, 0);
        return DB::table('ppb_salary_documents')->insertGetId([
            'analyst_id'=>7, 'salary_month'=>$month, 'created_by_account_id'=>71,
            'pdf_path'=>'salary/legacy.pdf', 'pdf_sha256'=>hash('sha256', $bytes),
            'filename'=>'legacy.pdf', 'snapshot_json'=>json_encode($snapshot, JSON_THROW_ON_ERROR),
            'created_at'=>now(), 'updated_at'=>now(),
        ]);
    }
}
