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
        ksort($row['extras']);

        return hash('sha256', json_encode([$row, $month, config('ppb_labor.sheet_amount_limit')], JSON_THROW_ON_ERROR));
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
        if ($kind === 'labor' && ($signed = $this->signed($row, $month))) {
            return Storage::disk('labor_private')->get($signed->signed_path);
        }
        if ($kind === 'labor') {
            $settlement = app(LaborSettlement::class)->build($month, $row['total']);
            $bytes = app(LaborPdf::class)->withDefaults(['has_profile' => true, 'fields' => ['name' => $row['name']], 'settlement' => $settlement]);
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
