<?php
namespace App\Services\Ppb\Evaluation;

use Illuminate\Support\Facades\DB;

/** One author/original/waiver rule for native monthly, recent and analyst portal reads. */
class NativeAttribution
{
    public function context(iterable $rows, ?array $mappings = null): array
    {
        $ids = []; foreach ($rows as $row) $ids[] = (int) $row->game_id;
        return ['reverse' => array_flip($mappings ?? app(EvaluationSubjects::class)->mappings()),
            'waivers' => DB::table('ppb_evaluation_attendance')->whereIn('game_id', array_unique($ids))
                ->whereNull('attendance_status')->whereNotNull('waived_submission_id')->get()->concat(AttendanceWaivers::rows(array_unique($ids))),
            // C2 gap / ADM:626-633: substitute slots cleared by an attendance delete when no manuscript row existed.
            'cleared_assignments' => AttendanceWaivers::clearedAssignments(array_unique($ids))];
    }

    public function resolve(object $row, array $context): array
    {
        $key = fn (int $id) => isset($context['reverse'][$id]) ? 'legacy:'.$context['reverse'][$id] : 'v2:'.$id;
        $author = $key((int) $row->submitted_analyst_id); $original = $key((int) $row->original_analyst_id);
        $waived = false;
        foreach ($context['waivers'] as $w) {
            if ((int) $w->game_id === (int) $row->game_id && (int) $w->waived_submission_id === (int) $row->id
                && $w->subject_type.':'.$w->subject_id === $original) { $waived = true; break; }
        }
        if (!$waived && isset($row->assignment_id, $context['cleared_assignments'][(int) $row->assignment_id])) $waived = true;
        $sub = $author !== $original && !$waived;
        return ['author_key' => $author, 'original_key' => $original, 'is_substitution' => $sub, 'absence_key' => $sub ? $original : null, 'waived' => $waived];
    }
}
