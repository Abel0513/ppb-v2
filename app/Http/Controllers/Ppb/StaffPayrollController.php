<?php

namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Labor\PayrollMonths;
use App\Services\Ppb\Line\LineBindingAdmin;
use App\Services\Ppb\StaffPayroll;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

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

    public function destroy(Request $request, int $staff, LineBindingAdmin $bindings)
    {
        $category = $request->validate([
            'category' => ['required', 'string', Rule::in(array_keys(StaffPayroll::TYPES))],
        ])['category'];
        $actor = $request->user('ppb');

        $error = DB::transaction(function () use ($staff, $category, $actor, $bindings) {
            // Salary saves, link issuance and LINE changes lock the same parent first.
            $person = DB::table('ppb_staff')->where('id', $staff)->lockForUpdate()->first();
            abort_unless($person && $person->category === $category, 404);

            if (DB::table('ppb_staff_pay')->where('staff_id', $staff)->exists()
                || (Schema::hasTable('ppb_staff_document_links') && DB::table('ppb_staff_document_links')->where('staff_id', $staff)->exists())
                || (PayrollMonths::ready() && PayrollMonths::person('staff', $staff)->exists())) {
                return "「{$person->name}」已有歷史薪資或勞報單紀錄，無法刪除。請編輯人員並設定「最後計薪月」。";
            }

            if (Schema::hasTable('ppb_staff_labor_details') && DB::table('ppb_staff_labor_details')->where('staff_id', $staff)->exists()) {
                return "「{$person->name}」已有勞報資料，無法刪除。請編輯人員並設定「最後計薪月」。";
            }

            if (Schema::hasColumn('ppb_line_pending_contacts', 'staff_id')) {
                $contacts = DB::table('ppb_line_pending_contacts')->where('staff_id', $staff);
                if ($contacts->exists()) {
                    if (! $actor->roles()->where('code', 'owner')->exists() || $bindings->blocked(false)) {
                        return '此人員已綁定 LINE，請由有權限的管理員解除綁定後再刪除。';
                    }
                    $contacts->update(['staff_id' => null, 'status' => 'pending', 'updated_at' => now()]);
                    DB::table('ppb_auth_audits')->insert(['account_id' => $actor->id, 'event' => "staff-line:unbind#$staff",
                        'ip' => null, 'user_agent' => null, 'created_at' => now()]);
                }
            }
            DB::table('ppb_staff')->where('id', $staff)->delete();

            return null;
        });

        $redirect = redirect()->route('ppb.analysts.index', compact('category'));

        return $error ? $redirect->withErrors(['staff' => $error]) : $redirect->with('status', '人員已刪除。');
    }

    public function column(Request $request, StaffPayroll $payroll)
    {
        $data = $request->validate(['month' => self::MONTH, 'title' => ['required', 'string', 'max:60',
            Rule::notIn([...StaffPayroll::FIXED, '成員', '累計短文', '累計影音', '固定薪資', '勞保薪資', '當月總結'])], 'mode' => ['required', 'in:once,fixed,removed']]);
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
        $data = $request->validate(['month' => self::MONTH,
            'extras' => ['sometimes', 'array'], 'extras.*' => ['nullable', 'integer', 'between:-999999999,999999999']]);
        $payroll->save($staff, $data['month'], $data['extras'] ?? [], $request->user('ppb')->id);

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
        $bytes = app(\App\Services\Ppb\Labor\StaffDocuments::class)->bytes($row,$month,$kind);

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => ($download ? 'attachment' : 'inline')."; filename=\"$kind-$month-$staff.pdf\""]);
    }
}
