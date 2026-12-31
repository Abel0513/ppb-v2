<?php

namespace Tests\Support;

use App\Models\PpbAssignment;
use Illuminate\Support\Facades\DB;

/**
 * Owner 2026-12-16 removed the per-game 賽事稿件審核 page that used to render the
 * manuscript revision tokens. Tests that post to the kept save/review endpoints
 * compute the same token the page produced (ManuscriptFields::admin()).
 */
trait ManuscriptRevision
{
    private function manuscriptToken(int $assignmentId): string
    {
        $assignment = PpbAssignment::findOrFail($assignmentId);
        $rows = DB::table('ppb_submissions')->where('assignment_id', $assignmentId)->orderBy('id')->limit(2)->get();
        if ($rows->count() > 1) return 'conflict';
        return \App\Services\Ppb\ManuscriptFields::admin($assignment, $rows->first());
    }
}
