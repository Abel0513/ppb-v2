<?php

namespace App\Services\Ppb\Line;

use App\Models\PpbAssignment;
use App\Services\Ppb\ManuscriptStatus;
use App\Services\Ppb\Evaluation\AttendanceWaivers;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SubmissionDeadline
{
    public static function batch(CarbonImmutable $now): CarbonImmutable
    {
        return $now->setTime($now->hour < 13 ? 11 : 16, 0);
    }

    // Include the earliest game in the batch even when its usual one-hour edit window expired.
    public function missing(PpbAssignment $a): bool
    {
        if ($a->kind === 'long' && !($a->game->has_long_article ?? true)) return false;
        if (! $a->current_analyst_id || (int) $a->current_analyst_id !== (int) $a->original_analyst_id
            || app(AnalystPortal::class)->open($a)
            || DB::table('ppb_substitutions')->where('assignment_id', $a->id)->exists()) {
            return false;
        }
        $row = app(AssignmentManuscripts::class)->row($a);
        if ($row && !\App\Services\Ppb\ManuscriptStatus::formal($row->status)) return $row->status === 'draft';
        if ($row?->legacy_source_pick_id) {
            $legacy = DB::table('ppb_legacy_pick_contents')->where('source_pick_id', $row->legacy_source_pick_id)
                ->where('game_id', $a->game_id)->where('kind', $a->kind)->first();
            if ($legacy?->legacy_is_substitute) {
                return false;
            }
            if ($row->status === 'legacy_imported') {
                if (in_array($a->kind, ['pick', 'bonus'], true)) return ManuscriptStatus::incomplete($legacy?->recommend_pick, $legacy?->short_analysis);
                return trim((string) $legacy?->recommend_pick) === '' && trim((string) $legacy?->short_analysis) === '';
            }
        }

        if (in_array($a->kind, ['pick', 'bonus'], true)) return ManuscriptStatus::incomplete($row?->recommend_pick, $row?->analysis_text);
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
}
