<?php

namespace App\Services\Ppb\Evaluation;

use App\Models\PpbAnalyst;
use App\Models\PpbEvaluation;
use App\Services\Ppb\LegacyDisplayLabels;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** V2 copies and native records for schedule administration. */
class LocalEvaluationData
{
    public function __construct(private EvaluationSubjects $subjects) {}

    public function mappings(): array
    {
        return $this->subjects->mappings();
    }

    public function roster(): array
    {
        $maps = $this->subjects->mappings();
        $reverse = array_flip($maps);
        $roster = [];
        foreach (PpbAnalyst::whereIn('user_type', [0, 1])->orderBy('id')
            ->get(['id', 'name', 'display_name', 'rating_level', 'analyst_level']) as $analyst) {
            $legacy = $reverse[$analyst->id] ?? null;
            $key = $legacy === null ? 'v2:'.$analyst->id : 'legacy:'.$legacy;
            $roster[$key] = ['type' => $legacy === null ? 'v2' : 'legacy', 'id' => $legacy ?? $analyst->id,
                'native_id' => $analyst->id, 'label' => $analyst->display_name ?: $analyst->name,
                'rating_level' => $analyst->getRawOriginal('rating_level'), 'analyst_level' => $analyst->analyst_level];
        }
        $legacyIds = DB::table('ppb_legacy_pick_contents')->distinct()->orderBy('legacy_analyst_id')->pluck('legacy_analyst_id');
        foreach ($legacyIds as $id) {
            if (isset($maps[$id])) continue;
            $roster['legacy:'.$id] = ['type' => 'legacy', 'id' => (int) $id, 'native_id' => null,
                'label' => LegacyDisplayLabels::unmappedAnalyst((int) $id)];
        }
        return $roster;
    }

    public function ready(): bool
    {
        return Schema::hasTable('ppb_evaluation_attendance') && Schema::hasTable('ppb_evaluations')
            && Schema::hasTable('ppb_evaluation_videos') && Schema::hasTable('ppb_evaluation_ratings');
    }

    // Imported picks are dated in Taipei. Native game times are stored in UTC.
    public function archiveTimeExpression(): string
    {
        $hasTime = \App\Support\Ppb\RequestMemo::remember('evaluation.archive_time', fn () =>
            Schema::hasColumn('ppb_legacy_pick_contents', 'legacy_recommended_time'));
        $gameTime = DB::getDriverName() === 'sqlite'
            ? "datetime(g.recommended_at, '+8 hours')" : 'DATE_ADD(g.recommended_at, INTERVAL 8 HOUR)';
        return $hasTime ? "COALESCE(p.legacy_recommended_time, $gameTime)" : $gameTime;
    }

    public function records(?CarbonImmutable $start = null, ?CarbonImmutable $end = null, bool $attendanceOnly = false, ?int $gameId = null, ?array $longSubject = null)
    {
        $range = fn ($query) => $query->when($gameId !== null, fn ($q) => $q->where('g.id', $gameId))
            ->when($start, fn ($q) => $q->where('g.recommended_at', '>=', $start->utc()->toDateTimeString()))
            ->when($end, fn ($q) => $q->where('g.recommended_at', '<', $end->utc()->toDateTimeString()));
        // Page-only range scope; all existing callers retain the unchanged default selection.
        $longNativeId=$longSubject['native_id']??(($longSubject['type']??null)==='v2'?$longSubject['id']:null);
        $lineMetadata = Schema::hasTable('ppb_line_manuscript_states');
        $native = $range(DB::table('ppb_submissions as p')->join('ppb_games as g', 'g.id', '=', 'p.game_id')
            ->join('ppb_assignments as a', 'a.id', '=', 'p.assignment_id')
            ->whereColumn('a.game_id', 'p.game_id')->whereColumn('a.kind', 'p.kind')
            ->when($longSubject!==null,fn($q)=>$q->where('p.kind','long')->when($longNativeId!==null,fn($q)=>$q->where('p.submitted_analyst_id',$longNativeId),fn($q)=>$q->whereRaw('1 = 0')))
            ->whereIn('p.kind', ['pick', 'bonus', 'long'])->where(function ($q) use ($lineMetadata) {
                $q->whereNull('p.legacy_source_pick_id');
                if ($lineMetadata) $q->orWhereExists(fn ($q) => $q->selectRaw('1')->from('ppb_line_manuscript_states as lm')
                    ->whereColumn('lm.assignment_id', 'p.assignment_id')->whereColumn('lm.legacy_source_pick_id', 'p.legacy_source_pick_id')->whereNotNull('lm.content_sha256'));
            })
            ->whereIn('p.status', \App\Services\Ppb\ManuscriptStatus::NATIVE)
            ->whereNotNull('p.submitted_at')->whereNotNull('p.submitted_analyst_id'))
            ->orderBy('p.id')->get(['p.id', 'p.game_id', 'p.kind', 'p.assignment_id', 'p.submitted_analyst_id',
                'p.status', 'p.submitted_at', ...($attendanceOnly ? [] : ['p.recommend_pick', 'p.analysis_text', 'p.content_body']),
                'a.original_analyst_id', 'g.recommended_at', 'g.game_type', 'g.game_number', 'g.market_type']);
        $removed=$attendanceOnly?[]:RemovedManuscripts::legacyIds();
        $legacy = $attendanceOnly ? collect() : DB::table('ppb_legacy_pick_contents as p')
            ->when($gameId !== null, fn ($q) => $q->where('g.id', $gameId))
            ->when($start, fn ($q) => $q->where(DB::raw($this->archiveTimeExpression()), '>=', $start->tz('Asia/Taipei')->toDateTimeString()))
            ->when($end, fn ($q) => $q->where(DB::raw($this->archiveTimeExpression()), '<', $end->tz('Asia/Taipei')->toDateTimeString()))
            ->when($longSubject!==null,fn($q)=>$q->where('p.kind','long')->when(($longSubject['type']??null)==='legacy',fn($q)=>$q->where('p.legacy_analyst_id',$longSubject['id']),fn($q)=>$q->whereRaw('1 = 0')))
            ->when($removed,fn($q)=>$q->whereIntegerNotInRaw('p.source_pick_id',$removed))
            ->join('ppb_games as g', 'g.id', '=', 'p.game_id')
            ->when($lineMetadata, fn ($q) => $q->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ppb_line_manuscript_states as lm')
                ->whereColumn('lm.legacy_source_pick_id', 'p.source_pick_id')->whereNotNull('lm.content_sha256')))
            ->leftJoin('ppb_submissions as s', fn ($q) => $q->on('s.legacy_source_pick_id', '=', 'p.source_pick_id')
                ->on('s.game_id', '=', 'p.game_id')->on('s.kind', '=', 'p.kind')->where('s.status', 'legacy_imported'))
            ->orderBy('p.source_pick_id')->get(['p.*', 's.content_body', 's.assignment_id', 's.id as waiver_submission_id', 'g.recommended_at',
                'g.game_type', 'g.game_number', 'g.market_type']);
        $reverse = array_flip($this->subjects->mappings());
        $key = fn ($id) => isset($reverse[$id]) ? 'legacy:'.$reverse[$id] : 'v2:'.$id;
        // Some archives have no imported submission linked to the current slot.
        // Resolve those through the same verified analyst mapping used on the card.
        $legacyBySlot = $legacy->groupBy(fn ($row) => $row->game_id.':'.$row->kind.':'.$row->legacy_analyst_id);
        $activeBySlot = $legacy->isEmpty() ? collect() : DB::table('ppb_assignments')
            ->whereIntegerInRaw('game_id', $legacy->pluck('game_id')->unique()->all())
            ->where('status', 'active')->get(['id', 'game_id', 'kind', 'current_analyst_id'])
            ->groupBy(fn ($row) => $row->game_id.':'.$row->kind.':'.($reverse[$row->current_analyst_id] ?? ''));
        $ai = $lineMetadata && !$attendanceOnly ? DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $native->pluck('assignment_id')->all())->whereNotNull('content_sha256')->get()->keyBy('assignment_id') : collect();
        $waivers=AttendanceWaivers::rows();$clearedSlots=AttendanceWaivers::clearedAssignments();
        $responsible = NativeAttribution::responsible($native);
        // PickResults precedence (ADM:2113-2140 toggles stored in V2) applies to every records() reader.
        return app(\App\Services\Ppb\PickResults::class)->applyToRecords($native->map(function ($row) use ($key, $attendanceOnly, $ai, $responsible) {
            $owner = $responsible[$row->assignment_id] ?? $row->original_analyst_id;
            $substitute = $owner != $row->submitted_analyst_id;
            $record = $this->record($row, 'v2', $row->id, $key($row->submitted_analyst_id),
                $substitute ? $key($owner) : null, $substitute, 0,
                $attendanceOnly ? null : hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)));
            $scores = $ai->get($row->assignment_id);
            if ($scores && hash_equals($scores->content_sha256, hash('sha256', (string) $row->analysis_text))) {
                if (($scores->score_defaults_sha256 ?? null) === $scores->content_sha256) {
                    if ($scores->score_typos !== null && $scores->score_tone !== null) {
                        $record = array_replace($record, LegacyScheduleCalculator::SHORT_DEFAULTS);
                    } elseif ($scores->score_typos === null && $scores->score_tone === null
                        && trim((string) $row->analysis_text) !== ''
                        && ($row->kind === 'long' || trim((string) $row->recommend_pick) !== '')) {
                        $record = array_replace($record, LegacyScheduleCalculator::MANUSCRIPT_DEFAULTS);
                    }
                }
                if ($scores->score_typos !== null) $record['score_typos'] = (int) $scores->score_typos;
                if ($scores->score_tone !== null) $record['score_language_appropriateness'] = (int) $scores->score_tone;
            }
            return $record;
        })->concat($legacy->map(function ($row) use ($legacyBySlot, $activeBySlot) {
            $slot = $row->game_id.':'.$row->kind.':'.$row->legacy_analyst_id;
            $active = $activeBySlot->get($slot, collect());
            if (!$active->contains('id', $row->assignment_id) && $active->count() === 1 && $legacyBySlot[$slot]->count() === 1) {
                $row->assignment_id = $active->first()->id;
            }
            $json = json_decode((string) $row->content_body, true);
            if (!($json['_ppb_legacy_pick_v1'] ?? false)) $json = [];
            return array_replace($this->record($row, 'legacy', $row->source_pick_id, 'legacy:'.$row->legacy_analyst_id,
                $row->legacy_is_substitute > 1 ? 'legacy:'.$row->legacy_is_substitute : null,
                $row->legacy_is_substitute != 0, $json['is_win'] ?? $row->legacy_is_win, $row->source_sha256),
                array_intersect_key($json, array_flip(LegacyScheduleCalculator::RATING_FIELDS)),['_waiver_submission_id'=>$row->waiver_submission_id,'_waiver_assignment_id'=>$row->assignment_id??null]);
        }))->map(function($p)use($waivers,$clearedSlots){$id=$p['_waiver_submission_id']??($p['_source_type']==='v2'?$p['_source_id']:null);if($id&&$waivers->contains(fn($w)=>(int)$w->submission_id===(int)$id&&$w->subject_type.':'.$w->subject_id===$p['_absence_key'])){$p['_is_substitution']=false;$p['_absence_key']=null;}
            elseif(!empty($p['_waiver_assignment_id'])&&isset($clearedSlots[(int)$p['_waiver_assignment_id']])){$p['_is_substitution']=false;$p['_absence_key']=null;}
            return $p;}));
    }

    private function record(object $row, string $type, int $id, string $author, ?string $absent, bool $substitute, ?int $result, ?string $hash): array
    {
        return array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS, 0) + [
            '_source_type' => $type, '_source_id' => $id, '_author_key' => $author, '_absence_key' => $absent,
            '_is_substitution' => $substitute, '_schedule_key' => 'v2:'.$row->game_id, '_game_id' => (int) $row->game_id,
            '_assignment_id' => (int) $row->assignment_id, '_kind' => $row->kind,
            '_display_code' => ((int) $row->game_type === 1 ? 'G' : 'E').$row->game_number,
            '_game_code' => ((int) $row->game_type === 1 ? 'G' : 'E').$row->game_number,
            '_manuscript_sha256' => $hash, 'market_type' => (int) $row->market_type,
            'recommended_time' => $row->legacy_recommended_time ?? CarbonImmutable::parse($row->recommended_at, 'UTC')->tz('Asia/Taipei')->toDateTimeString(),
            'is_long' => (int) ($row->kind === 'long'), 'is_bonus' => (int) ($row->kind === 'bonus'), 'is_win' => $result,
        ];
    }

    public function corrections(?CarbonImmutable $start = null, ?CarbonImmutable $end = null, ?int $gameId = null)
    {
        return DB::table('ppb_evaluation_attendance as a')->join('ppb_games as g', 'g.id', '=', 'a.game_id')
            ->when($gameId !== null, fn ($q) => $q->where('a.game_id', $gameId))
            ->when($start, fn ($q) => $q->where('g.recommended_at', '>=', $start->utc()->toDateTimeString()))
            ->when($end, fn ($q) => $q->where('g.recommended_at', '<', $end->utc()->toDateTimeString()))
            ->orderBy('a.game_id')->orderBy('a.id')->get(['a.*', 'g.recommended_at']);
    }

    public function context(CarbonImmutable $date): array
    {
        $start = $date->subMonths(2);
        $end = $date->addMonth();
        $all = $this->records($start, $end);

        $monthRecords = $this->records($start, $end, true);
        $corrections = $this->corrections($start, $end);
        $waived = $corrections->whereNull('attendance_status')->whereNotNull('waived_submission_id')
            ->concat(AttendanceWaivers::rows())->keyBy(fn ($row) => $row->subject_type.':'.$row->subject_id.':'.$row->waived_submission_id);
        $all = $all->map(function ($row) use ($waived) {
            if ($row['_source_type']==='v2' && $waived->has($row['_absence_key'].':'.$row['_source_id'])) {
                $row['_is_substitution']=false;
                $row['_absence_key']=null;
            }
            return $row;
        });
        $absences = $all->filter(fn($r)=>$r['_absence_key'] && $r['_absence_key']!==$r['_author_key'])->groupBy('_absence_key');
        return [
            'records' => $all->groupBy('_author_key'), 'absences'=>$absences,
            'attendance' => collect((new EvaluationInputs)->attendanceRows($monthRecords, $corrections))
                ->groupBy(fn ($row) => $row['subject_type'].':'.$row['subject_id']),
            'waived' => $waived,
            'ratings' => DB::table('ppb_evaluation_ratings')->where('source_type', 'monthly')
                ->orWhere(function ($query) use ($all) {
                    foreach (['legacy','v2'] as $type) {
                        $ids = $all->where('_source_type', $type)->pluck('_source_id')->all();
                        $query->orWhere(fn ($q) => $q->where('source_type', $type)->whereIntegerInRaw('source_id', $ids));
                    }
                })->orderBy('id')->get()->groupBy(fn ($row) => $row->subject_type.':'.$row->subject_id),
            'evaluations' => PpbEvaluation::whereBetween('month', [$date->subMonths(3)->format('Y-m'), $date->format('Y-m')])
                ->orderBy('month')->get()->groupBy(fn ($row) => $row->subject_type.':'.$row->subject_id),
            'videos' => DB::table('ppb_evaluation_videos')->where('scheduled_at', '>=', $start->utc()->toDateTimeString())
                ->where('scheduled_at', '<', $end->utc()->toDateTimeString())->orderBy('id')->get(),
        ];
    }
}
