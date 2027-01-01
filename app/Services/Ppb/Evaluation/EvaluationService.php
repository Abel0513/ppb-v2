<?php

declare(strict_types=1);

namespace App\Services\Ppb\Evaluation;

use App\Services\Ppb\Labor\PayrollMonths;
use App\Services\Ppb\PickResults;
use App\Support\Ppb\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** All reports share the local evaluation context. All writes target V2 tables. */
class EvaluationService
{
    public function __construct(private LocalEvaluationData $data, private LegacyMonthSelector $selector, private EvaluationReport $report, private LegacyRatingCalculator $rating) {}

    public function loadLocal(array $subject, string $month, ?array $context = null, bool $includePayDetails = false): array
    {
        $date = CarbonImmutable::createFromFormat('!Y-m', $month, 'Asia/Taipei');
        $context ??= $this->data->context($date);
        $key = $subject['type'].':'.$subject['id'];
        $allRatings = $context['ratings']->get($key, collect());
        $levels = $allRatings->where('source_type', 'monthly')->keyBy('month');
        $subject['current_rating_level'] = app(CurrentRating::class)->resolve($subject,
            $levels->map(fn ($r) => ['rating_month' => $r->month, 'rating_level' => $r->rating_level])->all());
        $ratings = $allRatings->keyBy(fn ($row) => $row->source_type.':'.$row->source_id);
        $local = $context['evaluations']->get($key, collect())->keyBy('month');
        $records = $context['records']->get($key, collect())->map(function ($pick) use ($ratings, $context) {
            $type = $pick['_source_type'];
            $id = $pick['_source_id'];
            $rating = $ratings->get($type.':'.$id);
            if ($rating) {
                foreach (LegacyScheduleCalculator::RATING_FIELDS as $field) {
                    $pick[$field] = (int) $rating->$field;
                }
                if ($type === 'v2' && $rating->result_state !== null) {
                    $pick['is_win'] = (int) $rating->result_state;
                }
            }
            if ($type === 'v2' && $context['waived']->has($pick['_absence_key'].':'.$id)) {
                $pick['_is_substitution'] = false;
                $pick['_absence_key'] = null;
            }

            return $pick;
        });
        // PickResults precedence: a stored V2 toggle (ADM:2113-2140) wins over the rating's result_state.
        $records = app(PickResults::class)->applyToRecords($records);
        $other = ($context['absences'] ?? collect())->get($key, collect())->reject(fn ($p) => $p['_source_type'] === 'v2' && $context['waived']->has($key.':'.$p['_source_id']));
        // Substitutes' content is private to their author. Only the absence belongs to this report.
        $selection = $records->concat($other->map(fn ($row) => array_replace($row, ['_manuscript_sha256' => null])));
        $schedules = $selection->keyBy('_schedule_key')->all();
        $videos = $context['videos']->filter(fn ($v) => in_array($key, [$v->guest_1, $v->guest_2, $v->guest_3], true));
        $attendance = $context['attendance']->get($key, collect());
        $level = function ($period) use ($local, $levels) {
            $prior = CarbonImmutable::parse($period.'-01')->subMonth()->format('Y-m');
            $value = $local->get($prior)?->next_rating_level ?? $levels->get($period)?->rating_level;

            return $value === null ? null : (int) $value;
        };
        $history = $manuals = $inputs = [];
        foreach ([$date->subMonths(2), $date->subMonth(), $date] as $period) {
            $name = $period->format('Y-m');
            $manual = $this->report->defaults($name);
            $manuals[$name] = array_replace($manual, array_intersect_key($local->get($name)?->getAttributes() ?? [], $manual));
            $selected = $this->selector->select($selection->all(), $key, $name, $schedules);
            $absences = $attendance->filter(fn ($row) => str_starts_with($row['recommended_time'], $name))->values()->all();
            $monthVideos = $videos->filter(fn ($v) => $v->scheduled_at >= $period->utc()->toDateTimeString()
                && $v->scheduled_at < $period->addMonth()->utc()->toDateTimeString());
            $inputs[$name] = ['video_count' => $monthVideos->count(), 'attendance' => $absences, 'videos' => $monthVideos->map(fn ($v) => (array) $v)->values()->all()];
            $grade = $level($name);
            $history[$name] = $this->report->calculate($selected, $manuals[$name], $schedules, $absences,
                $monthVideos->count(), $grade) + ['has_monthly_evaluation' => $local->has($name), 'level' => $grade, 'selected' => $selected];
            $history[$name]['salary']['total'] = PayrollMonths::analystAmount($name, $history[$name]['salary']['total']);
        }
        $current = $history[$month];
        $previous = $history[$date->subMonth()->format('Y-m')];
        $recent = collect($this->archiveRecent($subject))
            ->concat($this->nativeRecent($subject))
            ->sortByDesc(fn ($row) => [$row['recommended_time'], $row['_source_type'], $row['id']])->take(20)->values()->all();
        $current['performance'] = (new EvaluationPerformance)->summarize($current['selected'], $recent);
        // verify_rating_update.py::run: missing month and profile start at C.
        // Keep level nullable: shortPickPay separately defaults a missing month to A.
        $current['rating_base'] = (int) ($current['level'] ?? $subject['rating_level'] ?? 0);
        if (in_array($current['rating_base'], [0, 1, 2, 3], true)) {
            $current['next_rating'] = $this->rating->rating($current['rating_base'], $previous['level'],
                (int) $current['rating']['total_score'], (int) $previous['rating']['total_score']);
        }
        $dependencies = array_map(fn ($row) => array_intersect_key($row, array_flip(['view', 'rating', 'salary', 'level', 'selected'])), $history);

        return [
            'saved_next_rating' => $local->get($month)?->next_rating_level, 'recent' => $recent, 'source_rows' => $records->count(),
            'has_monthly_evaluation' => $local->has($month), 'subject' => $subject, 'current' => $current, 'history' => $history, 'manual' => $manuals[$month], 'inputs' => $inputs[$month],
            'recorded_next_level' => $level($date->addMonth()->format('Y-m')), 'revision' => $local->get($month)?->revision ?? 0,
            'source_sha256' => hash('sha256', json_encode([$key, $month, $records->all(), $inputs, $dependencies,
                ...(($revisions = app(PickResults::class)->revisionFingerprint($records->all())) !== [] ? [$revisions] : [])],
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
        ] + ($includePayDetails ? ['_pay_details' => ['schedules' => $schedules, 'attendance' => array_map(fn ($a) => $a + ['_detail_schedule_key' => isset($a['gid']) ? 'v2:'.$a['gid'] : 'missing'], $inputs[$month]['attendance']), 'videos' => $inputs[$month]['videos'], 'legacy_video_count' => 0, 'native_video_count' => count($inputs[$month]['videos'])]] : []);
    }

    public function load(array $subject, string $month, bool $includePayDetails = false): array
    {
        $date = CarbonImmutable::createFromFormat('!Y-m', $month, 'Asia/Taipei');
        if (! $date || $date->format('Y-m') !== $month) {
            throw new \InvalidArgumentException('Invalid month.');
        }
        $report = $this->loadLocal($subject, $month, null, $includePayDetails);
        $salaryEvent = DB::table('ppb_evaluation_events as ev')->join('ppb_evaluations as e', 'e.id', '=', 'ev.evaluation_id')
            ->where('e.subject_type', $subject['type'])->where('e.subject_id', $subject['id'])->where('e.month', $month)
            ->where('ev.operation', 'salary_snapshot')->orderByDesc('ev.id')->first(['ev.request_id', 'ev.after_json', 'ev.created_at']);
        $savedSalary = null;
        if ($salaryEvent) {
            $saved = json_decode($salaryEvent->after_json, true, 512, JSON_THROW_ON_ERROR);
            $savedSalary = ['request_id' => $salaryEvent->request_id, 'created_at' => $salaryEvent->created_at,
                'revision' => (int) $saved['evaluation']['revision'], 'snapshot' => $saved['salary_snapshot']];
        }
        $report['inputs']['games'] = (new EvaluationInputs)->games($subject, $date);

        return $report + [
            'month' => $month, 'previous_month' => $date->subMonth()->format('Y-m'),
            'earlier_month' => $date->subMonths(2)->format('Y-m'),
            'previous' => $report['history'][$date->subMonth()->format('Y-m')],
            'native_attendance_video_supported' => true, 'saved_salary' => $savedSalary,
        ];
    }

    private function archiveRecent(array $subject): array
    {
        if ($subject['type'] !== 'legacy') {
            return [];
        }
        $removed = RemovedManuscripts::legacyIds();
        $stored = app(PickResults::class)->available();
        $result = $stored ? 'COALESCE(pr.result_state, p.legacy_is_win)' : 'p.legacy_is_win';
        $time = $this->data->archiveTimeExpression();

        return DB::table('ppb_legacy_pick_contents as p')
            ->join('ppb_games as g', 'g.id', '=', 'p.game_id')
            ->when($stored, fn ($q) => $q->leftJoin('ppb_pick_results as pr', fn ($j) => $j
                ->on('pr.source_id', '=', 'p.source_pick_id')->where('pr.source_type', 'legacy')))
            ->where('p.legacy_analyst_id', $subject['id'])->where('p.kind', 'pick')
            ->where('p.legacy_is_substitute', 0)->whereIn(DB::raw($result), [1, 2])
            ->when($removed, fn ($q) => $q->whereIntegerNotInRaw('p.source_pick_id', $removed))
            ->when(RequestMemo::hasTable('ppb_line_manuscript_states'), fn ($q) => $q
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ppb_line_manuscript_states as lm')
                    ->whereColumn('lm.legacy_source_pick_id', 'p.source_pick_id')->whereNotNull('lm.content_sha256')))
            ->orderByDesc(DB::raw($time))->orderByDesc('p.source_pick_id')->limit(20)
            ->get(['p.source_pick_id', DB::raw("$time as pick_time"), DB::raw("$result as is_win")])
            ->map(fn ($row) => ['id' => (int) $row->source_pick_id, '_source_type' => 'legacy',
                'recommended_time' => $row->pick_time,
                'is_win' => (int) $row->is_win])->all();
    }

    private function nativeRecent(array $subject): array
    {
        if (($subject['native_id'] ?? null) === null) {
            return [];
        }
        $query = DB::table('ppb_submissions as p')->join('ppb_games as g', 'g.id', '=', 'p.game_id')->join('ppb_assignments as a', 'a.id', '=', 'p.assignment_id')
            ->leftJoin('ppb_evaluation_ratings as r', fn ($q) => $q->on('r.source_id', '=', 'p.id')->where('r.source_type', 'v2')
                ->where('r.subject_type', $subject['type'])->where('r.subject_id', $subject['id']))
            ->when($stored = app(PickResults::class)->available(), fn ($q) => PickResults::joinOverrides($q, 'p'))
            ->whereColumn('a.game_id', 'p.game_id')->whereColumn('a.kind', 'p.kind')
            ->where('p.submitted_analyst_id', (int) $subject['native_id'])
            ->where(function ($q) {
                $q->whereNull('p.legacy_source_pick_id');
                if (RequestMemo::hasTable('ppb_line_manuscript_states')) {
                    $q->orWhereExists(fn ($q) => $q->selectRaw('1')->from('ppb_line_manuscript_states as lm')
                        ->whereColumn('lm.assignment_id', 'p.assignment_id')->whereColumn('lm.legacy_source_pick_id', 'p.legacy_source_pick_id')
                        ->whereNotNull('lm.content_sha256'));
                }
            })->whereIn('p.status', ['submitted', 'approved', 'changes_requested'])->whereNotNull('p.submitted_at')->whereNotNull('g.recommended_at')->where('p.kind', 'pick')
            ->whereIn(DB::raw($stored ? 'COALESCE(pra.result_state, prl.result_state, r.result_state)' : 'r.result_state'), [1, 2])
            ->orderByDesc('g.recommended_at')->orderByDesc('p.id');
        $attribution = app(NativeAttribution::class);
        $mappings = $this->data->mappings();
        $recent = [];
        $cursor = null;
        $batchSize = 500;
        do {
            $page = clone $query;
            // Seek by both ordering columns so equal-time rows cannot be skipped or repeated.
            if ($cursor !== null) {
                $page->where(fn ($q) => $q->where('g.recommended_at', '<', $cursor['time'])
                    ->orWhere(fn ($tie) => $tie->where('g.recommended_at', $cursor['time'])->where('p.id', '<', $cursor['id'])));
            }
            $rows = $page->limit($batchSize)->get(['p.id', 'p.assignment_id', 'p.game_id', 'p.submitted_analyst_id', 'a.original_analyst_id', 'g.recommended_at',
                DB::raw(($stored ? 'COALESCE(pra.result_state, prl.result_state, r.result_state)' : 'r.result_state').' as result_state')]);
            $context = $attribution->context($rows, $mappings);
            foreach ($rows as $row) {
                if ($attribution->resolve($row, $context)['is_substitution']) {
                    continue;
                }
                $recent[] = ['id' => (int) $row->id, 'recommended_time' => CarbonImmutable::parse($row->recommended_at, 'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i:s'), 'is_win' => (int) $row->result_state, '_source_type' => 'v2'];
                if (count($recent) === 20) {
                    return $recent;
                }
            }
            if ($rows->isNotEmpty()) {
                $cursor = ['time' => $rows->last()->recommended_at, 'id' => (int) $rows->last()->id];
            }
        } while ($rows->count() === $batchSize);

        return $recent;
    }
}
