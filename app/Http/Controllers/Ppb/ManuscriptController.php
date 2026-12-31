<?php
namespace App\Http\Controllers\Ppb;

use App\Http\Controllers\Controller;
use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Services\Ppb\LongManuscripts;
use App\Services\Ppb\ManuscriptFields;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * PPB W2 | 2026-11-06 | Manuscript creation, revision and editorial approval.
 * No WordPress writes. Imported historical submissions stay immutable.
 */
class ManuscriptController extends Controller
{
    /** Backend authority only. An account link is NOT a verified LINE identity. */
    private function identity(): int
    {
        $account = auth('ppb')->user();
        abort_unless($account && $account->is_active && $account->hasPpbPermission('schedules.manage'), 403,
            'BACKEND_MANUSCRIPT_PERMISSION_REQUIRED; ANALYST_IDENTITY_DELEGATION_UNAVAILABLE');
        return (int) $account->getAuthIdentifier();
    }

    private function canReview(PpbGame $game): bool
    {
        return (int)$game->reviewer_analyst_id > 0;
    }

    private function matchesAssignment(object $row, PpbAssignment $assignment): bool
    {
        return in_array($assignment->kind, ['pick','bonus','long'], true)
            && (int)$assignment->current_analyst_id > 0
            && (int) $row->game_id === (int) $assignment->game_id
            && (int) $row->assignment_id === (int) $assignment->id
            && $row->kind === $assignment->kind
            && $row->submitted_analyst_id !== null
            && (int) $row->submitted_analyst_id === (int) $assignment->current_analyst_id;
    }

    private function assertEditableGame(PpbGame $game, ?string $kind = null): void
    {
        if ($game->status === 'cancelled') {
            throw ValidationException::withMessages(['manuscript' => '已取消賽事的稿件僅供查看。']);
        }
        // ADM:1365-1426,1433-1439: backend edits normal/BONUS, never long content.

        // Retain current locking reads: a prior REPEATABLE READ snapshot cannot authorize a write.
        if ($game->hasUnresolvedWp(lock: true)) throw ValidationException::withMessages(['manuscript'=>'WP 發布結果待查，請先核對。']);
    }

    private function latestForAssignment(int $assignmentId): ?object
    {
        $rows = DB::table('ppb_submissions')->where('assignment_id', $assignmentId)
            ->orderBy('id')->limit(2)->lockForUpdate()->get();
        if ($rows->count() > 1) {
            throw ValidationException::withMessages(['manuscript' => '同一指派有多筆投稿，須先人工對帳，不可自動選擇或覆蓋。']);
        }
        return $rows->first();
    }

    private function event(int $gameId, int $accountId, string $kind, array $details): void
    {
        DB::table('ppb_schedule_events')->insert([
            'game_id' => $gameId,
            'actor_id' => $accountId,
            'event' => $kind,
            // Never copy submission body, recommendation or private reviewer notes to logs.
            'detail_json' => json_encode(['actor_boundary'=>'backend_management'] + $details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    public function index(Request $request, LongManuscripts $library): View
    {
        $this->identity();
        $filters = $request->validate(['q' => 'nullable|string|max:255', 'analyst' => 'nullable|integer|min:1']);

        return view('ppb.manuscripts-index', $library->listing($filters));
    }

    public function show(LongManuscripts $library, string $type, int $id): View
    {
        $this->identity();

        return view('ppb.manuscripts-show', $library->detail($type, $id));
    }

    /** Revision tokens per active assignment, as the removed per-game page computed them (used by the concurrency test worker). */
    public function tokens(PpbGame $game): array
    {
        $this->identity();
        $assignments = $game->assignments()->where('status', 'active')->get();
        $rows = DB::table('ppb_submissions')->where('game_id', $game->id)->orderBy('id')->get()->groupBy('assignment_id');
        $tokens = [];
        foreach ($assignments as $assignment) {
            $records = $rows->get($assignment->id, collect());
            $tokens[$assignment->id] = $records->count() <= 1 ? ManuscriptFields::admin($assignment, $records->first()) : 'conflict';
        }
        return $tokens;
    }

    public function save(Request $request, PpbAssignment $assignment): RedirectResponse
    {
        $accountId = $this->identity();
        $data = $request->validate([
            'mode' => ['required', Rule::in(['save', 'submit'])],
            'revision_token' => ['required', 'string', 'max:96'],
            'recommend_pick' => ['nullable', 'string', 'max:3000'],
            'analysis_text' => ['nullable', 'string', 'max:60000'],
        ]);
        $kind = $assignment->kind;
        abort_unless(in_array($kind, ['pick', 'bonus', 'long'], true), 422);
        // ADM:1433-1439: content editing is unavailable; editorial review remains separate.
        if($kind==='long')throw ValidationException::withMessages(['manuscript'=>'長文內容請由分析師透過 LINE／LIFF 上傳。']);
        $recommend = trim((string) ($data['recommend_pick'] ?? ''));
        $analysis = $kind === 'long'
            ? \App\Services\Ppb\Line\LongTextFormatter::normalize((string) ($data['analysis_text'] ?? ''))
            : trim((string) ($data['analysis_text'] ?? ''));
        try { DB::transaction(function () use ($assignment, $accountId, $data, $kind, $recommend, $analysis) {
            $game = PpbGame::whereKey($assignment->game_id)->lockForUpdate()->firstOrFail();
            $current = PpbAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== 'active' || $current->game_id !== $game->id || $current->kind !== $kind ||
                $current->current_analyst_id !== $assignment->current_analyst_id) {
                abort(409, '指派資料已異動，請重新整理後操作。');
            }
            $this->assertEditableGame($game,$kind);
            $row = $this->latestForAssignment($current->id);
            $revision = ManuscriptFields::admin($current, $row);
            $before = $data['revision_token'];
            abort_unless(strlen($before) === 96 && hash_equals(substr($revision, 0, 32), substr($before, 0, 32)), 409, '稿件或指派已更新，請重新讀取。');
            $proposal = (object) array_replace((array) $row, ['recommend_pick'=>$recommend, 'analysis_text'=>$analysis]);
            [$recommend, $analysis] = ManuscriptFields::merge(substr($before, 32), substr($revision, 32),
                substr(ManuscriptFields::admin($current, $proposal), 32), $row, $recommend, $analysis);
            if ($data['mode'] === 'submit') {
                if (trim($analysis) === '' || ($kind !== 'long' && $recommend === '')) {
                    throw ValidationException::withMessages(['analysis_text' => '正式送稿須填寫分析內容；短文與 BONUS 另須填寫推薦選擇。']);
                }
            }
            if ($row && ($row->status === 'legacy_imported' || $row->legacy_source_pick_id !== null)) {
                throw ValidationException::withMessages(['manuscript' => '歷史匯入稿件只能閱讀，不能用新版草稿覆蓋。']);
            }
            if ($row && !$this->matchesAssignment($row, $current)) {
                throw ValidationException::withMessages(['manuscript'=>'稿件來源與指派不一致，須先對帳。']);
            }
            if ($row && !in_array($row->status, ['draft', 'submitted', 'approved', 'changes_requested'], true)) {
                throw ValidationException::withMessages(['manuscript' => '這筆稿件已送審或屬於歷史資料，不能直接覆蓋。']);
            }
            $status = $data['mode'] === 'submit' ? 'submitted' : 'draft';
            $payload = [
                'recommend_pick' => $recommend !== '' ? $recommend : null,
                'analysis_text' => $analysis !== '' ? $analysis : null,
                'status' => $status,
                'submitted_at' => $status === 'submitted' ? now() : null,
                'last_edited_by_account_id' => $accountId,
                // Retain prior reviewer feedback when a returned manuscript is revised.
                // Only a fresh review decision may change reviewed_* and review_note.
                'updated_at' => now(),
            ];
            if ($row) {
                DB::table('ppb_submissions')->where('id', $row->id)->update($payload);
                $id = (int) $row->id;
            } else {
                $id = (int) DB::table('ppb_submissions')->insertGetId(array_merge($payload, [
                    'game_id' => $game->id,
                    'assignment_id' => $current->id,
                    'kind' => $current->kind,
                    'submitted_analyst_id' => $current->current_analyst_id,
                    'content_body' => null,
                    'legacy_source_pick_id' => null,
                    'reviewed_by_account_id' => null,
                    'reviewed_at' => null,
                    'review_note' => null,
                    'created_at' => now(),
                ]));
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('ppb_line_manuscript_states')) {
                $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $current->id)->lockForUpdate()->first();
                app(\App\Services\Ppb\Line\AnalystPortal::class)->syncState($current, $row, $state, $analysis, admin: true);
            }
            app(\App\Services\Ppb\Line\ManuscriptArchive::class)->record('assignment',$current->id,(int)$current->current_analyst_id,$kind,'admin',$analysis);
            $this->event($game->id, $accountId,
                $status === 'submitted' ? 'manuscript.submitted' : 'manuscript.draft_saved',
                ['submission_id' => $id, 'assignment_id' => $current->id, 'kind' => $kind]
            );
        }, 3); } catch (\Illuminate\Database\QueryException $e) { app(\App\Services\Ppb\Line\ManuscriptArchive::class)->unavailable(); }
        // ADM:1482-1485: existing Expert only; external effects run after the save transaction.
        if ($data['mode'] === 'submit') app(\App\Services\Ppb\Line\ExpertPublisher::class)->republishExisting(PpbGame::findOrFail($assignment->game_id));
        return redirect()->route('ppb.manuscripts.index')
            ->with('status', $data['mode'] === 'submit' ? '稿件已正式送審。' : '草稿已儲存。');
    }

    public function review(Request $request, int $submission): RedirectResponse
    {
        $accountId = $this->identity();
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'changes_requested'])],
            'revision_token' => ['required', 'string', 'max:96'],
            'review_note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($data['decision'] === 'changes_requested' && trim((string) ($data['review_note'] ?? '')) === '') {
            throw ValidationException::withMessages(['review_note' => '退回修改須填寫原因。']);
        }
        $note = trim((string) ($data['review_note'] ?? ''));
        $gameId = DB::transaction(function () use ($submission, $accountId, $data, $note) {
            $first = DB::table('ppb_submissions')->where('id', $submission)->first();
            abort_unless($first, 404);
            $game = PpbGame::whereKey($first->game_id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canReview($game), 403);
            $this->assertEditableGame($game,$first->kind);
            $assignment = $first->assignment_id
                ? PpbAssignment::whereKey($first->assignment_id)->lockForUpdate()->first() : null;
            $row = DB::table('ppb_submissions')->where('id', $submission)->lockForUpdate()->first();
            if ($row && $assignment && (int)$row->game_id===(int)$game->id
                && (int)$row->assignment_id===(int)$assignment->id) {
                abort_unless(strlen($data['revision_token']) === 96 && hash_equals(substr(ManuscriptFields::admin($assignment, $row), 0, 32), substr($data['revision_token'], 0, 32)),409,
                    '稿件或指派已更新，請重新讀取後核稿。');
            }
            if (!$row || $row->status !== 'submitted' || !$row->assignment_id || $row->legacy_source_pick_id !== null) {
                throw ValidationException::withMessages(['manuscript' => '只有新版已送審的稿件可核稿；歷史資料不得直接變更。']);
            }
            if (!$assignment || (int)$row->game_id !== (int)$game->id
                || $assignment->status !== 'active' || !$this->matchesAssignment($row, $assignment)) {
                throw ValidationException::withMessages(['manuscript' => '稿件指派資訊不一致，禁止核稿。']);
            }
            $this->latestForAssignment($assignment->id); // Duplicates require reconciliation, not choosing one.
            DB::table('ppb_submissions')->where('id', $row->id)->update([
                'status' => $data['decision'],
                'review_note' => $note !== '' ? $note : null,
                'reviewed_by_account_id' => $accountId,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);
            $this->event($game->id, $accountId,
                $data['decision'] === 'approved' ? 'manuscript.review_approved' : 'manuscript.review_changes',
                ['submission_id' => $row->id, 'assignment_id' => $row->assignment_id, 'decision' => $data['decision']]
            );
            return (int) $game->id;
        }, 3);
        return redirect()->route('ppb.manuscripts.index')
            ->with('status', $data['decision'] === 'approved' ? '稿件已核准。' : '已退回修改。');
    }
}
