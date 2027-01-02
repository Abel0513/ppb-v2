<?php

namespace App\Services\Ppb\Line;

use App\Services\Ppb\AssignmentEligibility;
use App\Models\PpbAssignment;
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\Schedule\UploadLotteryNumber;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class WorkbenchAutosave
{
    /** D18 / ULF:716-753: current owner only, trim and overwrite both fields, including blanks. */
    public function save(int $analyst, array $data, bool $workbench = false): array
    {
        $hint = PpbAssignment::findOrFail($data['pick_id']);
        abort_unless($hint->status === 'active' && (int) $hint->current_analyst_id === $analyst && in_array($hint->kind, ['pick', 'bonus'], true), 404);
        $hint->loadMissing('game');
        try {
            [$assignmentId, $revision, $retry, $changed] = DB::transaction(function () use ($hint, $analyst, $data, $workbench) {
                $game = app(GameStartTime::class)->lockGame($hint->game);
                $a = PpbAssignment::whereKey($hint->id)->lockForUpdate()->firstOrFail();
                abort_unless($a->status === 'active' && (int) $a->current_analyst_id === $analyst && in_array($a->kind, ['pick', 'bonus'], true), 404);
                abort_unless((int) $a->game_id === (int) $game->id, 409);
                AssignmentEligibility::lock([$analyst]);
                $portal = app(AnalystPortal::class);
                $state = $portal->lockManuscriptState($a);
                $row = app(AssignmentManuscripts::class)->row($a, true);
                if ($row) {
                    abort_unless((int) $row->game_id === (int) $game->id && $row->kind === $a->kind && (int) $row->submitted_analyst_id === $analyst, 409, 'LINE_SUBMISSION_CONFLICT');
                }
                $open = $portal->open($a);
                $revision = $portal->version($a, $row, $game, $open);
                if (!hash_equals($revision, $data['revision_token'] ?? '')) {
                    abort_unless(hash_equals($portal->retryToken($a, $row, $game, $open), $data['retry_token'] ?? ''), 409, 'LINE_REVISION_STALE');
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                        'saved' => false, 'retry_revision_token' => $revision,
                        'message' => '稿件版本已更新，請保留內容後再試。',
                    ], 409));
                }
                if ($workbench) {
                    app(AnalystWorkbench::class)->assertWritable($analyst, $game);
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

                // Issue the revision for exactly the locked state we saved, before any external effects.
                $saved = DB::table('ppb_submissions')->where('assignment_id', $a->id)->sole();
                if ($values['recommend_pick'] !== $row?->recommend_pick || $values['analysis_text'] !== $row?->analysis_text
                    || $row?->status !== 'submitted') {
                    LateExpertUpdate::afterSave($game->id, $saved->id, $values['recommend_pick'], $values['analysis_text']);
                }
                return [(int) $a->id, $portal->version($a, $saved, $game, false), $portal->retryToken($a, $saved, $game, false),
                    $values['analysis_text'] !== '' && $values['analysis_text'] !== (string) $row?->analysis_text];
            }, 3);
        } catch (QueryException $e) {
            abort(503, 'LINE_AUTOSAVE_UNAVAILABLE');
        }
        if ($changed) {
            defer(static function () use ($assignmentId) {
                try {
                    app(LineManuscriptEffects::class)->run($assignmentId, 'short');
                } catch (\Throwable) {
                    // The write already committed. Scoring is recoverable via ppb:retry-manuscript-score.
                    \Illuminate\Support\Facades\Log::warning('自動儲存已完成，稿件評分待補評。', ['assignment_id' => $assignmentId]);
                }
            }, always: true);
        }
        if (!$workbench) {
            app(UploadLotteryNumber::class)->fillAfterResponse((int) $hint->game_id);
        }

        return ['revision_token' => $revision, 'retry_token' => $retry];
    }
}
