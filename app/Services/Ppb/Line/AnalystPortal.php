<?php
namespace App\Services\Ppb\Line;

use App\Models\{PpbAssignment, PpbGame, PpbAnalyst};
use App\Services\Ppb\Evaluation\{EvaluationPerformance, EvaluationSubjects};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AnalystPortal
{
    public function version(PpbAssignment $assignment, ?object $row, PpbGame $game): string
    {
        return hash('sha256', json_encode([
            'line-manuscript-v1', $assignment->getAttributes(), $row,
            $game->getAttributes(),
        ], JSON_THROW_ON_ERROR));
    }

    private function rows(int $assignment)
    {
        return DB::table('ppb_submissions')->where('assignment_id', $assignment)->orderBy('id')->limit(2)->get();
    }

    private function owns(?object $row, PpbAssignment $assignment, int $id): bool
    {
        return !$row || ((int) $row->submitted_analyst_id === $id && (int) $row->game_id === (int) $assignment->game_id && $row->kind === $assignment->kind);
    }

    public function editable(PpbAssignment $assignment, PpbGame $game, ?object $row): bool
    {
        return $assignment->status === 'active' && $game->status === 'scheduled' && $game->recommended_at
            && $game->recommended_at->isFuture() && !$game->hasVerifiedWp() && !$game->hasUnresolvedWp()
            && (!$row || ($row->legacy_source_pick_id === null && in_array($row->status, ['draft', 'changes_requested'], true)));
    }

    public function picks(int $id, string $month): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, 'Asia/Taipei');
        $assignments = PpbAssignment::with('game')->where('current_analyst_id', $id)->where('status', 'active')
            ->whereIn('kind', ['pick', 'bonus', 'long'])->whereHas('game', fn ($q) => $q
                ->where('recommended_at', '>=', $start->utc())->where('recommended_at', '<', $start->addMonth()->utc()))
            ->orderBy('game_id')->orderBy('kind')->orderBy('slot_no')->limit(201)->get();
        abort_if($assignments->count() > 200, 503, 'LINE_PORTAL_COVERAGE_LIMIT');
        $out = [];
        foreach ($assignments as $a) {
            $rows = $this->rows($a->id); $row = $rows->count() === 1 ? $rows->first() : null; $game = $a->game;
            $own = $rows->count() <= 1 && $this->owns($row, $a, $id);
            $out[] = ['pick_id' => $a->id, 'gid' => $game->id, 'kind' => $a->kind, 'slot_no' => $a->slot_no,
                'date_label' => $game->recommended_at->timezone('Asia/Taipei')->format('m/d H:i'),
                'recommended_time' => $game->recommended_at->timezone('Asia/Taipei')->format('Y-m-d H:i'),
                'matchup' => $game->matchup_text ?: $game->home_team.' vs '.$game->away_team,
                'is_bonus' => (int) ($a->kind === 'bonus'), 'is_long' => (int) ($a->kind === 'long'),
                'is_substitute' => (int) ($a->original_analyst_id !== $a->current_analyst_id),
                'recommend_pick' => $own ? ($row?->recommend_pick ?? '') : '',
                'short_analysis' => $own ? ($row?->analysis_text ?? '') : '',
                // Same confirmed labels as the existing V2 game form, not a raw numeric code.
                'play_type' => [1 => '讓分', 2 => '不讓分', 3 => '大小分', 4 => '特殊玩法', 5 => '手動填寫'][$game->play_type] ?? '',
                'play_value' => $game->play_value,
                'editable' => $own && $this->editable($a, $game, $row),
                'revision_token' => $this->version($a, $row, $game)];
        }
        usort($out, fn ($a, $b) => [$a['recommended_time'], $a['gid'], $a['kind'], $a['slot_no']] <=> [$b['recommended_time'], $b['gid'], $b['kind'], $b['slot_no']]);
        return $out;
    }

    public function content(int $id, int $assignmentId): string
    {
        $a = PpbAssignment::whereKey($assignmentId)->where('current_analyst_id', $id)->where('status', 'active')->where('kind', 'long')->firstOrFail();
        $rows = $this->rows($a->id);
        abort_unless($rows->count() <= 1 && $this->owns($rows->first(), $a, $id), 409);
        return (string) ($rows->first()?->analysis_text ?? ''); // Only local text; never fetch a URL.
    }

    public function videos(int $id, string $month): array
    {
        $subject = app(EvaluationSubjects::class)->forNative($id); // Existing V2 lineage only; no legacy reader calls.
        $keys = array_unique(['v2:'.$id, $subject['type'].':'.$subject['id']]);
        $actor = PpbAnalyst::findOrFail($id);
        $names = [];
        foreach (array_unique([$actor->name, $actor->display_name]) as $name) {
            if (!$name) continue;
            $matches = PpbAnalyst::where(fn ($q) => $q->whereRaw('BINARY name = BINARY ?', [$name])->orWhereRaw('BINARY display_name = BINARY ?', [$name]))->limit(2)->get(['id']);
            if ($matches->count() === 1 && (int) $matches->first()->id === $id) $names[] = $name;
        }
        $date = CarbonImmutable::createFromFormat('!Y-m', $month, 'Asia/Taipei');
        $rows = DB::table('ppb_evaluation_videos')->where('cancelled', false)
            ->where('scheduled_at', '>=', $date->utc())->where('scheduled_at', '<', $date->addMonth()->utc())
            ->where(function ($q) use ($keys, $names) {
                foreach (range(1, 3) as $slot) $q->orWhereIn('guest_'.$slot, $keys);
                foreach ($names as $name) $q->orWhereRaw('BINARY host_name = BINARY ?', [$name])->orWhereRaw('BINARY editor_name = BINARY ?', [$name]);
            })
            ->orderBy('scheduled_at')->orderBy('id')->limit(51)->get();
        abort_if($rows->count() > 50, 503, 'LINE_VIDEO_COVERAGE_LIMIT');
        $maps = app(EvaluationSubjects::class)->mappings();
        $out = [];
        foreach ($rows as $row) {
            $guests = [];
            foreach (range(1, 3) as $slot) {
                $key = $row->{'guest_'.$slot}; $native = null;
                if (is_string($key) && preg_match('/^(legacy|v2):([1-9][0-9]*)$/D', $key, $m)) $native = $m[1] === 'v2' ? (int) $m[2] : ($maps[(int) $m[2]] ?? null);
                $profile = $native ? PpbAnalyst::find($native) : null;
                $guests[] = $profile ? ($profile->display_name ?: $profile->name) : ($key ? '尚未對應' : '');
            }
            $out[] = ['date' => CarbonImmutable::parse($row->scheduled_at, 'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i'),
                'week' => $row->week_no, 'matchup' => $row->sport_label, 'host_name' => $row->host_name,
                'editor' => $row->editor_name, 'guests' => $guests];
        }
        return $out;
    }

    public function stats(int $id, string $month): array
    {
        $query = DB::table('ppb_submissions as s')->join('ppb_games as g', 'g.id', '=', 's.game_id')
            ->join('ppb_assignments as a', 'a.id', '=', 's.assignment_id')
            ->whereColumn('a.game_id', 's.game_id')->whereColumn('a.kind', 's.kind')
            ->where('s.submitted_analyst_id', $id)->whereIn('s.status', ['submitted', 'approved', 'changes_requested', 'legacy_imported'])
            ->whereIn('s.kind', ['pick', 'bonus'])
            ->leftJoin('ppb_evaluation_ratings as r', fn ($q) => $q->on('r.source_id', '=', 's.id')->where('r.source_type', 'v2'))
            ->leftJoin('ppb_legacy_pick_contents as l', fn ($q) => $q->on('l.source_pick_id', '=', 's.legacy_source_pick_id')
                ->on('l.game_id', '=', 's.game_id')->on('l.kind', '=', 's.kind'));
        $rows = $query->orderByDesc('g.recommended_at')->orderByDesc('s.id')->limit(2001)
            ->get(['s.id', 's.kind', 's.status', 's.submitted_at', 's.legacy_source_pick_id', 'g.recommended_at',
                'a.original_analyst_id', 'r.result_state', 'l.legacy_is_win', 'l.legacy_is_substitute']);
        abort_if($rows->count() > 2000, 503, 'LINE_STATS_COVERAGE_LIMIT');
        $regular = []; $bonus = []; $recent = [];
        foreach ($rows as $row) {
            $legacy = $row->status === 'legacy_imported' && $row->legacy_source_pick_id !== null;
            if (!$legacy && ($row->legacy_source_pick_id !== null || !$row->submitted_at)) continue;
            $nonSub = $legacy ? $row->legacy_is_substitute !== null && (int) $row->legacy_is_substitute === 0 : (int) $row->original_analyst_id === $id;
            $result = $legacy ? $row->legacy_is_win : $row->result_state;
            if (!$nonSub || !in_array((int) $result, [1, 2], true)) continue;
            $value = ['is_win' => (int) $result];
            if ($row->kind === 'pick') $recent[] = $value;
            if (CarbonImmutable::parse($row->recommended_at, 'UTC')->tz('Asia/Taipei')->format('Y-m') === $month) {
                if ($row->kind === 'bonus') $bonus[] = $value; else $regular[] = $value;
            }
        }
        return (new EvaluationPerformance)->summarize(['regular' => $regular, 'bonus' => $bonus], array_slice($recent, 0, 20));
    }

    public function submit(int $id, int $assignmentId, string $kind, string $text, string $recommend, string $revision, string $requestId): void
    {
        $hint = PpbAssignment::whereKey($assignmentId)->where('current_analyst_id', $id)->firstOrFail();
        $hash = hash('sha256', json_encode([$id, $assignmentId, $kind, $text, $recommend, $revision], JSON_THROW_ON_ERROR));
        DB::transaction(function () use ($hint, $id, $assignmentId, $kind, $text, $recommend, $revision, $requestId, $hash) {
            $game = PpbGame::whereKey($hint->game_id)->lockForUpdate()->firstOrFail();
            $a = PpbAssignment::whereKey($assignmentId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $a->current_analyst_id === $id && $a->status === 'active' && $a->game_id === $game->id
                && ($kind === 'long' ? $a->kind === 'long' : in_array($a->kind, ['pick', 'bonus'], true)), 403);
            $event = DB::table('ppb_schedule_events')->where('game_id', $game->id)->where('event', 'line.manuscript_submitted')
                ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(detail_json) THEN detail_json ELSE '{}' END, '$.request_id')) = ?", [$requestId])->first();
            if ($event) {
                $receipt = json_decode($event->detail_json, true, 512, JSON_THROW_ON_ERROR);
                abort_unless(hash_equals($receipt['payload_sha256'], $hash), 409, 'LINE_REQUEST_CONFLICT');
                return;
            }
            // Current locking read uses the same game->assignment->submission order as W2.
            $rows = DB::table('ppb_submissions')->where('assignment_id', $a->id)->orderBy('id')->lockForUpdate()->limit(2)->get();
            abort_unless($rows->count() <= 1 && $this->owns($rows->first(), $a, $id), 409, 'LINE_SUBMISSION_CONFLICT');
            $row = $rows->first();
            abort_unless(hash_equals($this->version($a, $row, $game), $revision), 409, 'LINE_REVISION_STALE');
            $publication = $game->publications()->where('status', '!=', 'failed')->orderBy('id')->lockForUpdate()->first();
            abort_if($publication || $game->wp_locked_at !== null, 422, 'LINE_PUBLICATION_LOCKED');
            abort_unless($this->editable($a, $game, $row), 422, 'LINE_SUBMISSION_CLOSED');
            $values = ['recommend_pick' => $kind === 'long' ? null : $recommend, 'analysis_text' => $text,
                'status' => 'submitted', 'submitted_at' => now(), 'updated_at' => now(), 'last_edited_by_account_id' => null];
            if ($row) { DB::table('ppb_submissions')->where('id', $row->id)->update($values); $submissionId = $row->id; }
            else $submissionId = DB::table('ppb_submissions')->insertGetId($values + ['game_id' => $game->id,
                'assignment_id' => $a->id, 'submitted_analyst_id' => $id, 'kind' => $a->kind, 'content_body' => null,
                'legacy_source_pick_id' => null, 'created_at' => now()]);
            DB::table('ppb_schedule_events')->insert(['game_id' => $game->id, 'actor_id' => null,
                'event' => 'line.manuscript_submitted', 'detail_json' => json_encode(['actor_boundary' => 'line_analyst',
                    'analyst_id' => $id, 'assignment_id' => $a->id, 'submission_id' => $submissionId,
                    'request_id' => $requestId, 'payload_sha256' => $hash], JSON_THROW_ON_ERROR), 'created_at' => now()]);
        }, 3);
    }
}
