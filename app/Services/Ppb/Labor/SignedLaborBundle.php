<?php

namespace App\Services\Ppb\Labor;

use App\Services\Ppb\StaffPayroll;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;

final class SignedLaborBundle
{
    public function __construct(
        private LaborDocumentList $documents,
        private LaborReports $reports,
        private StaffDocuments $staffDocuments,
        private StaffPayroll $payroll,
    ) {}

    public function select(string $month): array
    {
        $rows = $this->documents->query($month, Schema::hasTable('ppb_salary_documents'))->get();
        $reports = DB::table('ppb_labor_reports')->where('salary_month', $month)
            ->whereNotNull('signed_at')->get()->keyBy('id');
        $amounts = PayrollMonths::ready()
            ? DB::table('ppb_payroll_months')->where('kind', 'analyst')->where('salary_month', $month)->pluck('accrued', 'person_id')
            : collect();
        $staff = $this->payroll->staff($month);
        $links = Schema::hasTable('ppb_staff_document_links')
            ? DB::table('ppb_staff_document_links')->where('salary_month', $month)
                ->whereNotNull('signed_at')->latest('id')->get()->groupBy('staff_id')
            : collect();

        $signed = $pending = [];
        foreach ($rows as $row) {
            if (! $row->staff_id) {
                // A salary document alone does not mean a signature is due.
                if (! $row->report_id) {
                    continue;
                }
                if ($report = $reports->get($row->report_id)) {
                    $signed[] = $report;
                } elseif ($amounts->get($row->analyst_id, PayrollMonths::LIMIT) >= PayrollMonths::LIMIT) {
                    $pending[] = '分析師 '.($row->display_name ?: $row->name);
                }

                continue;
            }

            $person = $staff[$row->staff_id] ?? null;
            if (! $person) {
                continue;
            }
            $hash = $this->staffDocuments->fingerprint($person, $month);
            $current = $links->get($row->staff_id, collect())->firstWhere('content_hash', '===', $hash);
            if ($current) {
                $signed[] = $current;
            } elseif ($person['total'] > 0 && (! isset($person['carry']) || $person['carry']['accrued'] >= PayrollMonths::LIMIT)) {
                $pending[] = StaffPayroll::TYPES[$row->category].' '.$row->name;
            }
        }

        return compact('signed', 'pending');
    }

    public function pdf(array $signed): string
    {
        abort_unless($signed, 422, '這個月份尚無已簽名的勞報單。');
        $pdf = new Fpdi('P', 'mm');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);
        foreach ($signed as $row) {
            abort_unless($row->signed_at && $row->signed_path, 409, '已簽名的檔案不完整，請核對勞報單。');
            $path = isset($row->staff_id) ? Storage::disk('labor_private')->path($row->signed_path)
                : $this->reports->viewFile($row);
            $pages = $pdf->setSourceFile($path);
            abort_if($pages < 1, 409, '勞報單沒有可合併的頁面。');
            for ($i = 1; $i <= $pages; $i++) {
                $page = $pdf->importPage($i);
                $size = $pdf->getTemplateSize($page);
                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useTemplate($page);
            }
        }

        return $pdf->Output('S');
    }
}
