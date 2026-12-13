<?php

declare(strict_types=1);

namespace App\Services\Ppb\Evaluation;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** ADM:2173 single-pick read; mirrors load() source selection, never recalculates a report. */
class EvaluationRatingLookup
{
    public function __construct(private LegacyReader $reader, private EvaluationSubjects $subjects) {}

    public function find(array $subject, string $month, mixed $key): ?array
    {
        if (!is_string($key) || !preg_match('/^(legacy|v2):([1-9][0-9]*)$/D', $key, $match)) return null;
        if (strlen($match[2]) > strlen((string) PHP_INT_MAX)
            || (strlen($match[2]) === strlen((string) PHP_INT_MAX) && strcmp($match[2], (string) PHP_INT_MAX) > 0)) return null;
        $type = $match[1]; $id = (int) $match[2];
        $date = CarbonImmutable::createFromFormat('!Y-m', $month, 'Asia/Taipei');
        if ($type === 'legacy') {
            if ($subject['type'] !== 'legacy' || in_array($id, RemovedManuscripts::legacyIds(), true)) return null;
            // Exactly 12 columns: the existing fixed reader permits at most 12.
            // Same approved grants/domains as the snapshot, no private names/text.
            $rows = $this->reader->query(['operation' => 'select', 'table' => 'pay.pay_analyst_pick',
                'columns' => ['id', 'analyst_name', 'recommended_time', ...LegacyScheduleCalculator::RATING_FIELDS],
                'filters' => [
                    ['column' => 'id', 'op' => '=', 'value' => $id],
                    ['column' => 'analyst_name', 'op' => '=', 'value' => (int) $subject['id']],
                    ['column' => 'recommended_time', 'op' => '>=', 'value' => $date->toDateTimeString()],
                    ['column' => 'recommended_time', 'op' => '<=', 'value' => $date->endOfMonth()->toDateTimeString()],
                ], 'limit' => 1])['rows'];
            if (!$rows) return null;
            if (count($rows) !== 1) throw new \RuntimeException('RATING_LOOKUP_SOURCE_COUNT');
            $row = $rows[0];
            if ((int) $row['id'] !== $id || (int) $row['analyst_name'] !== (int) $subject['id']
                || $row['recommended_time'] < $date->toDateTimeString()
                || $row['recommended_time'] > $date->endOfMonth()->toDateTimeString()) return null;
            if (array_diff(LegacyScheduleCalculator::RATING_FIELDS, array_keys($row))) throw new \RuntimeException('RATING_LOOKUP_SOURCE_INCOMPLETE');
            $scores = array_intersect_key($row, array_flip(LegacyScheduleCalculator::RATING_FIELDS));
        } else {
            if (($subject['native_id'] ?? null) === null) return null;
            // load()->nativeRows excludes imported/replaced legacy_source_pick_id rows.
            // Do NOT use loadLocal()'s AI/content-based score defaults here: load() starts at zero.
            $row = $this->native($subject, false)->where('p.id', $id)
                ->whereBetween('g.recommended_at', [$date->utc()->toDateTimeString(), $date->endOfMonth()->utc()->toDateTimeString()])
                ->first(['p.id', 'p.submitted_analyst_id']);
            if (!$row || !$this->owns($subject, (int) $row->submitted_analyst_id)) return null;
            $scores = array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS, 0);
        }
        // Exactly the load() override rule: subject + source type/id, NOT override month.
        $override = DB::table('ppb_evaluation_ratings')->where('subject_type', $subject['type'])->where('subject_id', $subject['id'])
            ->where('source_type', $type)->where('source_id', $id)->first(LegacyScheduleCalculator::RATING_FIELDS);
        if ($override) foreach (LegacyScheduleCalculator::RATING_FIELDS as $field) $scores[$field] = (int) $override->$field;
        return $scores;
    }

    /** LocalEvaluationData's authored native months, without scores/ratings/videos/pay/history. */
    public function nativeMonths(array $subject, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if (($subject['native_id'] ?? null) === null || !$this->owns($subject, (int) $subject['native_id'])) return [];
        return $this->native($subject, true)->where('g.recommended_at', '>=', $start->utc()->toDateTimeString())
            ->where('g.recommended_at', '<', $end->utc()->toDateTimeString())->distinct()->pluck('g.recommended_at')
            ->map(fn ($time) => CarbonImmutable::parse($time, 'UTC')->tz('Asia/Taipei')->format('Y-m'))->unique()->values()->all();
    }

    private function owns(array $subject, int $native): bool
    {
        $reverse = array_flip($this->subjects->mappings());
        return (isset($reverse[$native]) ? 'legacy:'.$reverse[$native] : 'v2:'.$native) === $subject['type'].':'.$subject['id'];
    }

    private function native(array $subject, bool $local)
    {
        $query = DB::table('ppb_submissions as p')->join('ppb_games as g', 'g.id', '=', 'p.game_id')
            ->join('ppb_assignments as a', 'a.id', '=', 'p.assignment_id')
            ->whereColumn('a.game_id', 'p.game_id')->whereColumn('a.kind', 'p.kind')
            ->where('p.submitted_analyst_id', (int) $subject['native_id'])
            ->whereIn('p.kind', ['pick', 'bonus', 'long'])->whereIn('p.status', ['submitted', 'approved', 'changes_requested'])
            ->whereNotNull('p.submitted_at')->whereNotNull('p.submitted_analyst_id')->whereNotNull('g.recommended_at');
        if (!$local) return $query->whereNull('p.legacy_source_pick_id');
        // monthsData previously used loadLocal(): its live LINE replacements count as native too.
        return $query->where(function ($q) {
            $q->whereNull('p.legacy_source_pick_id');
            if (Schema::hasTable('ppb_line_manuscript_states')) $q->orWhereExists(fn ($q) => $q->selectRaw('1')->from('ppb_line_manuscript_states as lm')
                ->whereColumn('lm.assignment_id', 'p.assignment_id')->whereColumn('lm.legacy_source_pick_id', 'p.legacy_source_pick_id')->whereNotNull('lm.content_sha256'));
        });
    }
}
