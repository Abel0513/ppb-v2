<?php

namespace App\Services\Ppb\PublicPages;

use App\Models\PpbAnalyst;
use Illuminate\Support\Collection;
use RuntimeException;

final class WordPressRanking
{
    public function __construct(private AnalystResults $results) {}

    /** Build the entire replacement before deleting anything on WordPress. */
    public function entries(string $month): array
    {
        $analysts = PpbAnalyst::whereIn('user_type', [0, 1])->orderBy('id')->get(['id', 'name']);
        // rows() resolves native/imported authors, Taipei timestamps and V2 result overrides.
        $byAuthor = $this->results->rows()->groupBy('submitted_analyst_id');
        $entries = [];
        foreach ($analysts as $analyst) {
            if ($analyst->name === '暫存') {
                continue;
            }
            if (trim((string) $analyst->name) === '') {
                throw new RuntimeException("Missing analyst name id={$analyst->id}");
            }

            $rows = $byAuthor->get($analyst->id, collect());
            $regular = $rows->where('kind', 'pick');
            $monthly = $this->record($regular->where('month', $month));
            $bonus = $this->record($rows->where('kind', 'bonus')->where('month', $month));
            // WordPress takes ten rows across all months before counting wins and losses.
            $latest = $regular->take(10);
            $ten = $latest->count() === 10 ? $this->record($latest, 10) : null;
            $entries[$analyst->id] = [
                'analyst' => $analyst->name,
                'monthly_rate' => $monthly['rate'] ?? '0%',
                'monthly_record' => $monthly['record'],
                'last10_rate' => $ten['rate'] ?? '未達10場',
                'last10_record' => $ten['record'] ?? '未達10場',
                'bonus_rate' => $bonus['rate'] ?? '未分析',
            ];
        }

        return $entries;
    }

    private function record(Collection $rows, ?int $denominator = null): array
    {
        $wins = $rows->where('win', 1)->count();
        $losses = $rows->where('win', 2)->count();
        $denominator ??= $wins + $losses;

        return [
            'rate' => $denominator ? round($wins / $denominator * 100).'%' : null,
            'record' => "$wins-$losses",
        ];
    }
}
