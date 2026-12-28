<?php

namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Labor\LaborPdf;
use App\Services\Ppb\Labor\LaborSettlement;
use App\Services\Ppb\StaffPayroll;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Mpdf\Mpdf;

final class StaffPayrollController
{
    private const MONTH = ['required', 'date_format:Y-m', 'after_or_equal:2000-01', 'before_or_equal:2099-12'];

    public function person(Request $request)
    {
        $fromSalary = $request->routeIs('ppb.payroll.create');
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(StaffPayroll::TYPES))],
            'name' => ['required', 'string', 'max:80'],
            'first_month' => self::MONTH,
            'last_month' => ['nullable', 'date_format:Y-m', 'after_or_equal:first_month'],
        ]);
        $id = $request->route('staff');
        if ($id !== null) {
            DB::transaction(function () use ($id, $data) {
                $row = DB::table('ppb_staff')->where('id', $id)->lockForUpdate()->first();
                abort_unless($row && $row->category === $data['category'], 404);
                $months = DB::table('ppb_staff_pay')->where('staff_id', $id)->pluck('salary_month');
                abort_if($months->contains(fn ($m) => $m < $data['first_month'] || ($data['last_month'] ?? null) && $m > $data['last_month']), 422, '起訖月份不可排除已儲存薪資的月份。');
                DB::table('ppb_staff')->where('id', $id)->update($data + ['updated_at' => now()]);
            });
        } else {
            $id = DB::table('ppb_staff')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
        }

        $category = $data['category'];
        if ($fromSalary && ! $request->user('ppb')->hasPpbPermission('schedules.view')) {
            return redirect()->route('ppb.rating.salary.page', ['category' => $category, 'month' => $data['first_month']])
                ->with('status', '人員資料已儲存。');
        }

        return redirect()->to(route('ppb.analysts.index', compact('category')).'#staff-'.$id)
            ->with('status', '人員資料已儲存。');
    }

    public function column(Request $request, StaffPayroll $payroll)
    {
        $data = $request->validate(['month' => self::MONTH, 'title' => ['required', 'string', 'max:60',
            Rule::notIn([...StaffPayroll::FIXED, '成員', '其他', '當月總結'])], 'mode' => ['required', 'in:once,fixed,removed']]);
        $month = $data['month'];
        $title = $data['title'];
        if ($request->boolean('fixed')) {
            $data['mode'] = 'fixed';
        }
        if ($data['mode'] === 'removed') {
            foreach ($payroll->staff($month) as $row) {
                if (isset($row['extras'][$title])) {
                    return back()->withErrors(['title' => '請先清空該欄本月的人員金額再刪除。']);
                }
            }
        }
        DB::table('ppb_salary_columns')->updateOrInsert(['title' => $title, 'salary_month' => $month], ['mode' => $data['mode']]);

        return back()->with('status', '薪資欄位已更新。');
    }

    public function save(Request $request, int $staff, StaffPayroll $payroll)
    {
        $data = $request->validate(['month' => self::MONTH, 'base' => ['sometimes', 'required', 'integer', 'between:0,999999999'],
            'extras' => ['sometimes', 'array'], 'extras.*' => ['nullable', 'integer', 'between:-999999999,999999999']]);
        $payroll->save($staff, $data['month'], isset($data['base']) ? (int) $data['base'] : null, $data['extras'] ?? [], $request->user('ppb')->id);

        return back()->with('status', '當月薪資已儲存。');
    }

    public function document(Request $request, int $staff, string $kind, StaffPayroll $payroll)
    {
        $month = $request->validate(['month' => self::MONTH])['month'];

        return $this->pdf($payroll, $staff, $month, $kind, false);
    }

    public function savedDocument(Request $request, int $staff, string $kind, string $action, StaffPayroll $payroll)
    {
        $month = $request->validate(['month' => self::MONTH])['month'];
        abort_unless(DB::table('ppb_staff_pay')->where('staff_id', $staff)->where('salary_month', $month)->exists(), 404);

        return $this->pdf($payroll, $staff, $month, $kind, $action === 'download');
    }

    private function pdf(StaffPayroll $payroll, int $staff, string $month, string $kind, bool $download)
    {
        $row = $payroll->staff($month)[$staff] ?? null;
        abort_unless($row, 404);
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

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => ($download ? 'attachment' : 'inline')."; filename=\"$kind-$month-$staff.pdf\""]);
    }
}
