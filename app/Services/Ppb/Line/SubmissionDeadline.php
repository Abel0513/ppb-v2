<?php

namespace App\Services\Ppb\Line;

use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Services\Ppb\Evaluation\AttendanceWaivers;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SubmissionDeadline
{
    public const LOCKED = '已曠職，上稿已鎖定。';

    public static function batch(CarbonImmutable $now): CarbonImmutable
    {
        return $now->setTime($now->hour < 13 ? 11 : 16, 0);
    }

    // Include the earliest game in the batch even when its usual one-hour edit window expired.
    public static function lowerBound(CarbonImmutable $now): CarbonImmutable
    {
        $local = $now->setTimezone('Asia/Taipei');
        $batch = self::batch($local);
        if ($local->betweenIncluded($batch->subMinutes(30), $batch->addMinutes(30))) {
            return $batch->subMinutes(90)->utc();
        }

        return $now->subHour();
    }

    public function missing(PpbAssignment $a): bool
    {
        if (! $a->current_analyst_id || (int) $a->current_analyst_id !== (int) $a->original_analyst_id
            || app(AnalystPortal::class)->open($a)
            || DB::table('ppb_substitutions')->where('assignment_id', $a->id)->exists()) {
            return false;
        }
        $row = app(AssignmentManuscripts::class)->row($a);
        if ($row?->legacy_source_pick_id) {
            $legacy = DB::table('ppb_legacy_pick_contents')->where('source_pick_id', $row->legacy_source_pick_id)
                ->where('game_id', $a->game_id)->where('kind', $a->kind)->first();
            if ($legacy?->legacy_is_substitute) {
                return false;
            }
            if ($row->status === 'legacy_imported') {
                return trim((string) $legacy?->recommend_pick) === '' && trim((string) $legacy?->short_analysis) === '';
            }
        }

        return trim((string) $row?->recommend_pick) === '' && trim((string) $row?->analysis_text) === '';
    }

    private function waived(PpbAssignment $a, array $subject, ?object $old): bool
    {
        return ($old && $old->attendance_status === null && $old->waived_submission_id !== null)
            || AttendanceWaivers::rows([$a->game_id])->contains(fn ($w) => $w->subject_type === $subject['type'] && (int) $w->subject_id === (int) $subject['id']);
    }

    /** Called with game and assignments locked. Stage zero only checks eligibility. */
    public function record(PpbAssignment $a, int $stage): bool
    {
        $gameId = (int) $a->game_id;
        $id = (int) $a->current_analyst_id;
        $subject = app(EvaluationSubjects::class)->forNative($id);
        $key = ['game_id' => $gameId, 'subject_type' => $subject['type'], 'subject_id' => $subject['id']];
        $query = DB::table('ppb_evaluation_attendance')->where($key);
        $old = $query->lockForUpdate()->first();
        if ($this->waived($a, $subject, $old)) {
            if ($stage) {
                LineAudit::event($gameId, 'late.skipped', ['code' => 'WAIVER_UNVERIFIED', 'assignment_id' => $a->id]);
            }

            return false;
        }
        if ((int) $old?->attendance_status > $stage) {
            return false;
        }
        if ($stage) {
            if ((int) $old?->attendance_status !== $stage) {
                $values = ['attendance_status' => $stage, 'revision' => (int) $old?->revision + 1, 'updated_at' => now()];
                if ($old) {
                    $query->update($values);
                } else {
                    $query->insert($key + $values + ['created_at' => now()]);
                }
            }
            $event = $stage === 1 ? 'late.recorded' : 'absence.recorded';
            if (! $this->recorded($a, $event)) {
                LineAudit::event($gameId, $event, ['assignment_id' => $a->id, 'analyst_id' => $id]);
            }
        }

        return true;
    }

    private function recorded(PpbAssignment $a, string $event): bool
    {
        // Historical detail_json is TEXT and may contain invalid JSON.
        return DB::table('ppb_schedule_events')->where('game_id', $a->game_id)->where('event', $event)
            ->pluck('detail_json')->contains(function ($json) use ($a) {
                $data = json_decode((string) $json, true);

                return ($data['assignment_id'] ?? null) === (int) $a->id
                    && ($data['analyst_id'] ?? null) === (int) $a->original_analyst_id;
            });
    }

    /** List-only snapshot. Writes still recheck locked() against current rows. */
    public function listLocks($assignments, int $id, $linked, $unlinked, $legacy, $states, $waivers): array
    {
        $mine = $assignments->where('current_analyst_id', $id)->where('original_analyst_id', $id);
        $games = $mine->pluck('game_id')->unique();
        $locked = [];
        foreach (DB::table('ppb_schedule_events')->whereIn('game_id', $games)->where('event', 'absence.recorded')->get() as $event) {
            $data = json_decode((string) $event->detail_json, true);
            if (($data['analyst_id'] ?? null) === $id && is_int($data['assignment_id'] ?? null)) {
                $locked[$event->game_id][$data['assignment_id']] = true;
            }
        }
        $closed = $mine->filter(fn ($a) => self::batchClosed($a->game));
        if ($closed->isEmpty()) return $locked;

        $subject = app(EvaluationSubjects::class)->forNative($id);
        $waived = $waivers->where('subject_type', $subject['type'])->where('subject_id', $subject['id'])->pluck('game_id')
            ->merge(DB::table('ppb_evaluation_attendance')->whereIn('game_id', $games)
                ->where('subject_type', $subject['type'])->where('subject_id', $subject['id'])
                ->whereNull('attendance_status')->whereNotNull('waived_submission_id')->pluck('game_id'))->flip();
        $substituted = DB::table('ppb_substitutions')->whereIn('assignment_id', $closed->modelKeys())->pluck('assignment_id')->flip();
        $counts = $unlinked->isEmpty() ? collect() : PpbAssignment::whereIn('game_id', $games)
            ->where('current_analyst_id', $id)->get(['game_id', 'kind'])->countBy(fn ($a) => $a->game_id.':'.$a->kind);
        foreach ($closed as $a) {
            if (isset($waived[$a->game_id]) || isset($substituted[$a->id]) || ($states[$a->id]->open_substitute ?? false)) continue;
            $key = $a->game_id.':'.$a->kind;
            $rows = $linked->get($a->id);
            if (!$rows && $unlinked->has($key)) {
                $rows = $unlinked->get($key);
                abort_if($counts->get($key) !== 1, 409, 'LINE_SUBMISSION_CONFLICT');
            }
            abort_if($rows && $rows->count() > 1, 409, 'LINE_SUBMISSION_CONFLICT');
            $row = $rows?->first();
            $old = $legacy->get($row?->legacy_source_pick_id);
            if ($old && ($old->game_id != $a->game_id || $old->kind !== $a->kind)) $old = null;
            if ($old?->legacy_is_substitute) continue;
            $imported = $row?->legacy_source_pick_id && $row->status === 'legacy_imported';
            if (trim((string) ($imported ? $old?->recommend_pick : $row?->recommend_pick)) === ''
                && trim((string) ($imported ? $old?->short_analysis : $row?->analysis_text)) === '') {
                $locked[$a->game_id][$a->id] = true;
            }
        }
        return $locked;
    }

    public function locked(PpbAssignment $a, PpbGame $game, int $id): bool
    {
        if ((int) $a->original_analyst_id !== $id || (int) $a->current_analyst_id !== $id) {
            return false;
        }

        // Attendance is per game/analyst. Only the missed assignment is locked.
        if ($this->recorded($a, 'absence.recorded')) {
            return true;
        }

        // Block concurrent uploads while the batch is still acquiring game locks.
        if (! self::batchClosed($game) || ! $this->missing($a)) {
            return false;
        }

        $subject = app(EvaluationSubjects::class)->forNative($id);
        $old = DB::table('ppb_evaluation_attendance')->where('game_id', $game->id)
            ->where('subject_type', $subject['type'])->where('subject_id', $subject['id'])->first();

        return ! $this->waived($a, $subject, $old);
    }

    public static function batchClosed(PpbGame $game): bool
    {
        $now = CarbonImmutable::now('Asia/Taipei');
        $batch = self::batch($now);

        return $now->gte($batch->addMinutes(30)) && $game->status === 'scheduled'
            && $game->recommended_at?->betweenIncluded($batch->subMinutes(90), $batch->addMinutes(90));
    }

    public function assertOpen(PpbAssignment $a, PpbGame $game, int $id): void
    {
        abort_if($this->locked($a, $game, $id), 423, self::LOCKED);
    }
}
