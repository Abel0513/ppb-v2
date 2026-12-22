<?php

namespace App\Services\Ppb\Line;

use App\Services\Ppb\AssignmentEligibility;
use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\Schedule\UploadLotteryNumber;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class WorkbenchAutosave
{
    /** D18 / ULF:716-753: current owner only, trim and overwrite both fields, including blanks. */
    public function save(int $analyst, array $data, bool $workbench = false): string
    {
        $hint = PpbAssignment::findOrFail($data['pick_id']);
        abort_unless($hint->status === 'active' && (int) $hint->current_analyst_id === $analyst && in_array($hint->kind, ['pick', 'bonus'], true), 404);
        $hint->loadMissing('game');
        try {
            [$assignment, $saved, $changed] = DB::transaction(function () use ($hint, $analyst, $data, $workbench) {
                $game = app(GameStartTime::class)->lockGame($hint->game);
                $a = PpbAssignment::whereKey($hint->id)->lockForUpdate()->firstOrFail();
                if (!$workbench) app(GameStartTime::class)->assertUploadOpen($game);
                abort_unless($a->status === 'active' && (int) $a->current_analyst_id === $analyst && in_array($a->kind, ['pick', 'bonus'], true), 404);
                abort_unless((int) $a->game_id === (int) $game->id, 409);
                AssignmentEligibility::lock([$analyst]);
                $portal = app(AnalystPortal::class);
                $state = $portal->lockPublication($a, $game);
                app(SubmissionDeadline::class)->assertOpen($a, $game, $analyst);
                $row = app(AssignmentManuscripts::class)->row($a, true);
                if ($row) {
                    abort_unless((int) $row->game_id === (int) $game->id && $row->kind === $a->kind && (int) $row->submitted_analyst_id === $analyst, 409, 'LINE_SUBMISSION_CONFLICT');
                }
                abort_if($row?->status === 'scheduled', 409, 'LINE_PUBLICATION_IN_PROGRESS');
                abort_unless(hash_equals($portal->version($a, $row, $game), $data['revision_token'] ?? ''), 409, 'LINE_REVISION_STALE');
                if ($workbench) {
                    app(AnalystWorkbench::class)->assertWritable($analyst, $game);
                } else {
                    abort_unless($portal->editable($a, $game, $row, 'short', autosave: true), 422);
                }
                if ($row && $row->assignment_id === null) {
                    DB::table('ppb_submissions')->where('id', $row->id)->whereNull('assignment_id')->update(['assignment_id' => $a->id]);
                }
                $values = ['submitted_analyst_id' => $analyst, 'recommend_pick' => trim((string) ($data['recommend_pick'] ?? '')),
                    'analysis_text' => trim((string) ($data['short_analysis'] ?? '')), 'status' => 'submitted', 'last_edited_by_account_id' => null, 'submitted_at' => now(), 'updated_at' => now()];
                if (! $row) {
                    DB::table('ppb_submissions')->insert($values + ['assignment_id' => $a->id, 'game_id' => $game->id, 'kind' => $a->kind, 'created_at' => now()]);
                } else {
                    DB::table('ppb_submissions')->where('id', $row->id)->update($values);
                }
                $portal->syncState($a, $row, $state, $values['analysis_text']);
                DB::table('ppb_manuscript_drafts')->where('assignment_id', $a->id)->where('analyst_id', $analyst)->delete();

                return [$a, DB::table('ppb_submissions')->where('assignment_id', $a->id)->sole(),
                    $values['analysis_text'] !== '' && $values['analysis_text'] !== (string) $row?->analysis_text];
            }, 3);
        } catch (QueryException $e) {
            abort(503, 'LINE_AUTOSAVE_UNAVAILABLE');
        }
        if ($changed) {
            try {
                app(LineManuscriptEffects::class)->run((int) $assignment->id, 'short');
            } catch (\Throwable) {
                // The write already committed. Scoring is recoverable via ppb:retry-manuscript-score.
                \Illuminate\Support\Facades\Log::warning('自動儲存已完成，稿件評分待補評。', ['assignment_id' => $assignment->id]);
            }
        }
        app(UploadLotteryNumber::class)->fill((int) $hint->game_id);

        // Number auto-fill may update the game. Never hand out a concurrent editor's manuscript token.
        return app(AnalystPortal::class)->version($assignment, $saved, $assignment->game);
    }
}
