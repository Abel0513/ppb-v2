<?php

namespace Tests\Support;

use App\Models\PpbAssignment;
use Illuminate\Support\Facades\DB;

/**
 * Owner 2026-12-16 removed the per-game 賽事稿件審核 page that used to render the
 * manuscript revision tokens. Tests that post to the kept save/review endpoints
 * compute the same token the page produced (ManuscriptController::revision()).
 */
trait ManuscriptRevision
{
    private function manuscriptToken(int $assignmentId): string
    {
        $assignment = PpbAssignment::findOrFail($assignmentId);
        $rows = DB::table('ppb_submissions')->where('assignment_id', $assignmentId)->orderBy('id')->limit(2)->get();
        if ($rows->count() > 1) return 'conflict';
        $row = $rows->first();
        $fields = ['id','game_id','assignment_id','kind','submitted_analyst_id','status',
            'recommend_pick','analysis_text','content_body','submitted_at','updated_at',
            'legacy_source_pick_id','reviewed_by_account_id','reviewed_at','review_note'];
        return hash('sha256', json_encode([
            'format'=>'ppb-manuscript-revision-v2',
            'assignment'=>[(int)$assignment->id,(int)$assignment->game_id,$assignment->kind,
                $assignment->slot_no,(int)$assignment->original_analyst_id,
                (int)$assignment->current_analyst_id,$assignment->status,(string)$assignment->updated_at],
            'submission'=>$row ? array_map(fn($field)=>$row->$field ?? null,$fields) : null,
        ], JSON_THROW_ON_ERROR));
    }
}
