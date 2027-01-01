<?php

namespace App\Services\Ppb;

use App\Services\Ppb\Labor\PayrollMonths;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class StaffPayroll
{
    public const TYPES = ['admin' => '行政人員', 'temporary' => '臨時人員'];

    public const FIXED = ['短文分析', '遲到', '曠職', '長文分析', '影音費', '其他'];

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
            ->whereIn('staff_id', $people->pluck('id'))->orderBy('salary_month')->get()->groupBy('staff_id');
        $track = PayrollMonths::ready();
        $rows = [];
        foreach ($people as $person) {
            $history = $payments->get($person->id, collect());
            $pay = $history->last();
            $extras = $pay?->salary_month === $month ? json_decode($pay->extras, true, 512, JSON_THROW_ON_ERROR) : [];
            $base = $person->category === 'temporary' ? (int) ($pay?->base_amount ?? 0) : 0;
            $rows[$person->id] = ['id' => $person->id, 'category' => $person->category, 'name' => $person->name,
                'base' => $base, 'extras' => $extras, 'total' => $base + array_sum($extras)];
            if ($track) {
                $periods = $this->periods($person, $history);
                $rows[$person->id]['carry'] = $periods[$month] ?? null;
            }
        }

        return $rows;
    }

    public static function savedAmount(string $category, object $pay): int
    {
        return ($category === 'temporary' ? (int) $pay->base_amount : 0)
            + array_sum(json_decode($pay->extras, true, 512, JSON_THROW_ON_ERROR));
    }

    // Staff PDFs are rendered on demand. Replay only saved months, never projected pay.
    private function periods(object $person, iterable $payments): array
    {
        $periods = [];
        $first = null;
        $sum = 0;
        foreach ($payments as $pay) {
            $first ??= $pay->salary_month;
            $amount = self::savedAmount($person->category, $pay);
            $sum += $amount;
            $periods[$pay->salary_month] = ['first_month' => $first, 'salary_month' => $pay->salary_month, 'amount' => $amount, 'accrued' => $sum];
            if ($pay->salary_month < PayrollMonths::FIRST_MONTH || $sum >= PayrollMonths::LIMIT) {
                $first = null;
                $sum = 0;
            }
        }

        return $periods;
    }

    public function save(int $id, string $month, array $extras, int $actor): void
    {
        DB::transaction(function () use ($id, $month, $extras, $actor) {
            $person = DB::table('ppb_staff')->where('id', $id)->lockForUpdate()->first();
            abort_unless($person && $person->first_month <= $month && (! $person->last_month || $person->last_month >= $month), 404);
            $columns = collect($this->columns($month))->keyBy('id');
            $key = ['staff_id' => $id, 'salary_month' => $month];
            $old = DB::table('ppb_staff_pay')->where($key)->first();
            $amount = 0;
            if ($person->category === 'temporary') {
                $amount = $old?->base_amount ?? DB::table('ppb_staff_pay')
                    ->where('staff_id', $id)->where('salary_month', '<', $month)
                    ->orderByDesc('salary_month')->value('base_amount') ?? 0;
            }
            $values = $old ? json_decode($old->extras, true, 512, JSON_THROW_ON_ERROR) : [];
            foreach ($extras as $columnId => $value) {
                abort_unless($columns->has($columnId), 409, '薪資欄位已變更，請重新整理。');
                $title = $columns[$columnId]->title;
                if ($person->category === 'temporary' && $title === '行政費') {
                    continue;
                }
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
            if (PayrollMonths::ready()) {
                $payments = DB::table('ppb_staff_pay')->where('staff_id', $id)
                    ->where('salary_month', '>=', PayrollMonths::FIRST_MONTH)->orderBy('salary_month')->get();
                foreach ($this->periods($person, $payments) as $period) {
                    PayrollMonths::record('staff', $id, $period);
                }
            }
        });
    }

    public function sheet(array $analysts, array $staff): array
    {
        // 行政費仍是可管理的自訂欄位，只有合併表固定顯示。
        $headers = [...self::FIXED, '行政費'];
        $groups = ['分析師' => [], '行政人員' => [], '臨時人員' => []];
        foreach ($analysts as $row) {
            $values = ['短文分析' => $row['short_analysis'], '遲到' => $row['late_amount'], '曠職' => $row['absent_amount'],
                '長文分析' => $row['long_analysis'], '影音費' => $row['video_fee']];
            $values['行政費'] = $row['admin_fee'];
            $values['其他'] = $row['other_amount'] - $row['admin_fee'];
            $groups['分析師'][] = ['name' => $row['member_name'], 'values' => $values, 'total' => $row['total_salary']];
        }
        foreach ($staff as $row) {
            $values = $row['category'] === 'admin' ? array_fill_keys(self::FIXED, 0) : [];
            $values['行政費'] = $row['extras']['行政費'] ?? 0;
            $groups[self::TYPES[$row['category']]][] = ['name' => $row['name'],
                'values' => $values, 'total' => $row['total']];
        }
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
