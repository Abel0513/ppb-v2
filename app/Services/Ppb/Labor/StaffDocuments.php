<?php

namespace App\Services\Ppb\Labor;

use App\Services\Ppb\StaffPayroll;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;

final class StaffDocuments
{
    public function row(int $id, string $month): array
    {
        abort_unless(DB::table('ppb_staff_pay')->where(['staff_id' => $id, 'salary_month' => $month])->exists(), 404);

        return app(StaffPayroll::class)->staff($month)[$id] ?? abort(404);
    }

    public function fingerprint(array $row, string $month): string
    {
        // Keep existing signatures when no earlier amount is being carried in.
        if (($row['carry']['first_month'] ?? $month) === $month) {
            unset($row['carry']);
        }
        ksort($row['extras']);

        return hash('sha256', json_encode([$row, $month, config('ppb_labor.sheet_amount_limit')], JSON_THROW_ON_ERROR));
    }

    // The live signature form must see profile edits, but archived signatures retain their salary key.
    public function signingVersion(array $row, string $month): string
    {
        $salary = $this->fingerprint($row, $month);
        $profile = LaborProfile::Staff;
        $details = Schema::hasTable($profile->table()) ? $profile->details($row['id']) : null;
        return $details ? hash('sha256', json_encode([$salary, $details->details_encrypted,
            $details->front_path, $details->back_path], JSON_THROW_ON_ERROR)) : $salary;
    }

    public function signed(array $row, string $month): ?object
    {
        if (! Schema::hasTable('ppb_staff_document_links')) {
            return null;
        }

        return DB::table('ppb_staff_document_links')->where('staff_id', $row['id'])->where('salary_month', $month)
            ->where('content_hash', $this->fingerprint($row, $month))->whereNotNull('signed_path')->latest('id')->first();
    }

    public function bytes(array $row, string $month, string $kind): string
    {
        $signed = $kind === 'labor' ? $this->signed($row, $month) : null;
        abort_if(!$signed && $row['total'] <= 0, 422, PayrollMonths::ZERO_NOTICE);
        if ($kind === 'labor') {
            // Read archived signatures without issuing new sub-threshold documents.
            if (PayrollMonths::ready() && ! ($signed && $month < PayrollMonths::FIRST_MONTH)) {
                abort_unless(($row['carry']['accrued'] ?? 0) >= PayrollMonths::LIMIT, 422, '勞報累計未滿 500 元，僅提供報酬單。');
            }
            if ($signed) {
                return Storage::disk('labor_private')->get($signed->signed_path);
            }
            $settlement = app(LaborSettlement::class)->build($month, $row['carry']['accrued'] ?? $row['total']);
            $snapshot = app(LaborReportDefaults::class)->captureStaff($row['id'], $row['name']);
            $bytes = app(LaborPdf::class)->withDefaults($snapshot + ['settlement' => $settlement]);
        } else {
            $dir = storage_path('app/private/labor/mpdf');
            if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
                abort(503);
            }
            $pdf = new Mpdf(['mode' => 'zh-TW', 'format' => 'A4', 'default_font' => 'sun-exta', 'tempDir' => $dir]);
            $pdf->WriteHTML(view('ppb.rating.staff-reward', compact('row', 'month'))->render());
            $bytes = $pdf->Output('', 'S');
        }

        return $bytes;
    }
}
