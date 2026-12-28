<?php

namespace App\Services\Ppb;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class StaffPayroll
{
    public const TYPES = ['admin' => '行政人員', 'temporary' => '臨時人員'];

    public const BASE = ['admin' => '固定薪資', 'temporary' => '勞保薪資'];

    public const FIXED = ['短文分析', '累計短文', '遲到', '曠職', '長文分析', '影音費', '累計影音', '固定薪資', '勞保薪資'];

    // The latest instruction at or before this month wins. A one-month instruction expires.
    public function columns(string $month): array
    {
        if (! Schema::hasTable('ppb_salary_columns')) {
            return [];
        }
        $recorded = [];
        // Later months can already have entries when a fixed column is retired retroactively.
        foreach (DB::table('ppb_staff_pay')->where('salary_month', $month)->pluck('extras') as $json) {
            $recorded += json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        }

        return DB::table('ppb_salary_columns')->where('salary_month', '<=', $month)
            ->orderBy('salary_month')->orderBy('id')->get()->keyBy('title')
            ->filter(fn ($c) => isset($recorded[$c->title]) || $c->mode === 'fixed' || ($c->mode === 'once' && $c->salary_month === $month))
            ->all();
    }

    public function staff(string $month): array
    {
        if (! Schema::hasTable('ppb_staff')) {
            return [];
        }
        $people = DB::table('ppb_staff')->where('first_month', '<=', $month)
            ->where(fn ($q) => $q->whereNull('last_month')->orWhere('last_month', '>=', $month))
            ->orderBy('id')->get();
        $payments = DB::table('ppb_staff_pay')->where('salary_month', '<=', $month)
            ->whereIn('staff_id', $people->pluck('id'))->orderBy('salary_month')->get()->keyBy('staff_id');
        $rows = [];
        foreach ($people as $person) {
            $pay = $payments->get($person->id);
            $extras = $pay?->salary_month === $month ? json_decode($pay->extras, true, 512, JSON_THROW_ON_ERROR) : [];
            $base = (int) ($pay?->base_amount ?? 0);
            $rows[$person->id] = ['id' => $person->id, 'category' => $person->category, 'name' => $person->name,
                'base' => $base, 'extras' => $extras, 'total' => $base + array_sum($extras)];
        }

        return $rows;
    }

    public function save(int $id, string $month, ?int $amount, array $extras, int $actor): void
    {
        DB::transaction(function () use ($id, $month, $amount, $extras, $actor) {
            $person = DB::table('ppb_staff')->where('id', $id)->lockForUpdate()->first();
            abort_unless($person && $person->first_month <= $month && (! $person->last_month || $person->last_month >= $month), 404);
            $columns = collect($this->columns($month))->keyBy('id');
            $key = ['staff_id' => $id, 'salary_month' => $month];
            $old = DB::table('ppb_staff_pay')->where($key)->first();
            if ($person->category === 'admin') {
                // Keep the effective base even when an older form submits a stale amount.
                $amount = $old?->base_amount ?? DB::table('ppb_staff_pay')
                    ->where('staff_id', $id)->where('salary_month', '<', $month)
                    ->orderByDesc('salary_month')->value('base_amount') ?? 0;
            } elseif ($amount === null) {
                throw ValidationException::withMessages(['base' => '請填寫勞保薪資。']);
            }
            $values = $old ? json_decode($old->extras, true, 512, JSON_THROW_ON_ERROR) : [];
            foreach ($extras as $columnId => $value) {
                abort_unless($columns->has($columnId), 409, '薪資欄位已變更，請重新整理。');
                $title = $columns[$columnId]->title;
                if ((int) $value === 0) {
                    unset($values[$title]);
                } else {
                    $values[$title] = (int) $value;
                }
            }
            DB::table('ppb_staff_pay')->updateOrInsert($key, [
                'base_amount' => $amount, 'extras' => json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'updated_by_account_id' => $actor, 'created_at' => $old?->created_at ?? now(), 'updated_at' => now(),
            ]);
        });
    }

    public function sheet(string $month, array $analysts, array $staff, array $columns): array
    {
        $fees = app(SalaryOtherFees::class)->ready()
            ? DB::table('ppb_salary_other_fees')->where('salary_month', $month)->get()->groupBy('analyst_id')
            : collect();
        $groups = ['分析師' => [], '行政人員' => [], '臨時人員' => []];
        $titles = array_keys($columns);
        foreach ($analysts as $row) {
            $values = ['短文分析' => $row['short_analysis'], '遲到' => $row['late_amount'], '曠職' => $row['absent_amount'],
                '長文分析' => $row['long_analysis'], '影音費' => $row['video_fee']];
            foreach ($fees->get($row['native_id'] ?? 0, []) as $fee) {
                $name = isset($columns[$fee->title]) || in_array($fee->title, ['累計短文', '累計影音'], true) ? $fee->title : '其他';
                $values[$name] = ($values[$name] ?? 0) + $fee->amount;
            }
            $groups['分析師'][] = ['name' => $row['member_name'], 'values' => $values, 'total' => $row['total_salary']];
        }
        foreach ($staff as $row) {

            $groups[self::TYPES[$row['category']]][] = ['name' => $row['name'],
                'values' => [self::BASE[$row['category']] => $row['base']] + $row['extras'], 'total' => $row['total']];
        }
        $headers = array_unique([...self::FIXED, ...$titles, '其他']);
        $totals = [];
        foreach ($groups as $category => $rows) {
            foreach ($headers as $header) {
                $totals[$category][$header] = array_sum(array_column(array_column($rows, 'values'), $header));
            }
            $totals[$category]['當月總結'] = array_sum(array_column($rows, 'total'));
        }
        $grand = [];
        foreach ([...$headers, '當月總結'] as $header) {
            $grand[$header] = array_sum(array_column($totals, $header));
        }

        return compact('groups', 'headers', 'totals', 'grand');
    }
}
