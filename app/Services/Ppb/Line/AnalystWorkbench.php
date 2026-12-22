<?php

namespace App\Services\Ppb\Line;

use App\Services\Ppb\AssignmentEligibility;
use App\Models\PpbAnalyst;
use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Services\Ppb\Evaluation\AttendanceWaivers;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\LegacyDisplayLabels;
use App\Services\Ppb\PublicPages\ThinkPageWindow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AnalystWorkbench
{
    private function assignedGames(int $analyst): Builder
    {
        $mine = PpbAssignment::where('current_analyst_id', $analyst)->where('status', 'active')
            ->whereIn('kind', ['pick', 'bonus', 'long']);
        if (\Illuminate\Support\Facades\Schema::hasColumn('ppb_games', 'has_long_article')) {
            $mine->where(fn ($q) => $q->where('kind', '!=', 'long')->orWhere('ppb_games.has_long_article', true));
        }
        return PpbGame::whereIn('id', $mine->select('game_id'))->whereIn('status', ['scheduled', 'completed']);
    }

    private function firstPage(Builder $base): Builder
    {
        return (clone $base)->where('recommended_at', '>=', now('Asia/Taipei')->startOfDay()->utc())
            ->orderBy('recommended_at')->orderBy('game_type')->orderBy('game_number')->orderBy('id')->limit(10);
    }

    /** Recompute membership under the save transaction. Never trust a page number from the browser. */
    public function assertWritable(int $analyst, PpbGame $game): void
    {
        $ids = $this->firstPage($this->assignedGames($analyst))->pluck('id');
        abort_unless($game->status === 'scheduled' && $ids->contains($game->id), 422, 'LINE_SUBMISSION_CLOSED');
    }

    public function page(int $analyst, int $page): array
    {
        $base = $this->assignedGames($analyst);
        $total = (clone $base)->count();
        $pages = max(1, (int) ceil($total / 10));
        $page = min($pages, max(1, $page));

        // Keep today's nearest games first, filling any unused places from the same history slice.
        $first = $this->firstPage($base)->get();
        $games = $page === 1 ? $first : collect();
        if ($games->count() < 10) {
            $rest = $base->whereNotIn('id', $first->modelKeys())
                ->orderByDesc('recommended_at')->orderByDesc('game_type')->orderByDesc('game_number')->orderByDesc('id')
                ->offset(max(0, ($page - 1) * 10 - $first->count()))->limit(10 - $games->count())->get();
            $games = $games->concat($rest->reverse())->values();
        }
        $slots = $this->slots($games->keyBy('id'), $analyst, $page === 1 ? $first->modelKeys() : []);
        $cards = $games->map(fn ($game) => ['game' => $game, 'slots' => $slots[$game->id] ?? []]);
        $pagination = app(ThinkPageWindow::class)->build($pages, $page, $total > 0);

        return compact('cards', 'page', 'pages', 'analyst', 'total', 'pagination');
    }

    private function slots($games, int $analyst, array $editableGames): array
    {
        $writer = AssignmentEligibility::canWrite($analyst);
        if ($games->isEmpty()) {
            return [];
        }
        $ids = $games->keys()->all();
        $all = PpbAssignment::whereIn('game_id', $ids)->where('current_analyst_id', $analyst)->get();
        $assignments = $all->reject(fn ($a) => $a->kind === 'long' && !($games[$a->game_id]->has_long_article ?? true))
            ->where('status', 'active')->whereIn('kind', ['pick', 'bonus', 'long']);
        $keys = $assignments->modelKeys();
        $linked = app(AssignmentManuscripts::class)->batch($assignments);
        $rows = $linked->collapse();
        $byKind = fn ($row) => $row->game_id.':'.$row->kind;
        $legacy = DB::table('ppb_legacy_pick_contents')->whereIn('source_pick_id', $rows->pluck('legacy_source_pick_id')->filter())->get()->keyBy('source_pick_id');
        $states = DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $keys)->get()->keyBy('assignment_id');
        $busy = DB::table('ppb_game_expert_publications')->whereIn('game_id', $ids)->whereIn('status', ['processing', 'scheduled'])->pluck('game_id')->flip();
        $publishing = DB::table('ppb_expert_publications')->whereIn('assignment_id', $keys)->whereIn('status', ['processing', 'scheduled'])->pluck('assignment_id')->flip();
        $substitutions = DB::table('ppb_substitutions')->whereIn('assignment_id', $keys)->pluck('assignment_id')->flip();
        $subjects = app(EvaluationSubjects::class);
        $map = $subjects->mappings();
        $names = PpbAnalyst::whereIn('id', $assignments->pluck('original_analyst_id')->merge(array_values($map)))->pluck('name', 'id');
        $cleared = AttendanceWaivers::clearedAssignments($ids);
        $waivers = AttendanceWaivers::rows($ids);
        $clearedRows = $waivers->pluck('submission_id')->filter()->flip();
        $subject = $subjects->forNative($analyst);
        $waived = $waivers->where('subject_type', $subject['type'])->where('subject_id', $subject['id'])->pluck('game_id')->flip();
        $attendance = DB::table('ppb_evaluation_attendance')->whereIn('game_id', $ids)->where('subject_type', $subject['type'])
            ->where('subject_id', $subject['id'])->whereNull('attendance_status')->whereNotNull('waived_submission_id')->pluck('game_id')->flip();
        $absent = [];
        foreach (DB::table('ppb_schedule_events')->whereIn('game_id', $ids)->where('event', 'absence.recorded')->get() as $event) {
            $data = json_decode($event->detail_json, true);
            if (($data['analyst_id'] ?? null) === $analyst && isset($data['assignment_id'])) {
                $absent[$event->game_id][$data['assignment_id']] = true;
            }
        }

        $portal = app(AnalystPortal::class);
        $out = [];
        foreach ($assignments as $a) {
            $game = $games[$a->game_id];
            $matches = $linked[$a->id] ?? collect();
            $row = $matches->first();
            abort_if($matches->count() > 1 || ($row && ((int) $row->submitted_analyst_id !== $analyst || $byKind($row) !== $byKind($a))), 409, '稿件指派資料不一致。');
            $old = $legacy[$row?->legacy_source_pick_id] ?? null;
            if ($old && $byKind($old) !== $byKind($a)) {
                $old = null;
            }
            $imported = $row?->status === 'legacy_imported' && $old;
            $recommend = (string) ($imported ? $old->recommend_pick : $row?->recommend_pick);
            $analysis = (string) ($imported ? $old->short_analysis : $row?->analysis_text);
            $state = $states[$a->id] ?? null;
            $original = (int) $a->original_analyst_id;
            $open = $state ? (bool)$state->open_substitute : (int)$old?->legacy_is_substitute === 1;
            $source = (int)$old?->legacy_is_substitute > 1 ? (int)$old->legacy_is_substitute : (int)$open;
            $label = null;
            if (! isset($cleared[$a->id]) && ! isset($clearedRows[$row?->id])) {
                if ($original !== $analyst) {
                    $label = $names[$original] ?? null;
                } elseif ($source) {
                    $label = $names[$map[$source] ?? 0] ?? LegacyDisplayLabels::unmappedAnalyst($source);
                }
            }
            $locked = $original === $analyst && (isset($absent[$game->id][$a->id])
                || (! $source && ! isset($substitutions[$a->id]) && ($row?->status === 'draft' || (trim($recommend) === '' && trim($analysis) === ''))
                    && ! isset($waived[$game->id]) && ! isset($attendance[$game->id]) && SubmissionDeadline::batchClosed($game)));
            $editable = $writer && ! $locked && ! isset($busy[$game->id]) && ! isset($publishing[$a->id])
                && ! in_array($state?->wp_status, ['processing', 'scheduled'], true) && $row?->status !== 'scheduled'
                && $game->status === 'scheduled' && in_array($game->id, $editableGames, true);
            $key = $a->kind.':'.($a->slot_no ?: 1);
            abort_if(isset($out[$game->id][$key]), 409, '稿件指派重複。');
            $out[$game->id][$key] = compact('recommend', 'analysis', 'locked', 'editable') + [
                'assignment_id' => $a->id, 'analyst_id' => $analyst, 'substitute_label' => $label,
                'revision_token' => $portal->version($a, $row, $game, $open),
            ];
        }

        return $out;
    }
}
