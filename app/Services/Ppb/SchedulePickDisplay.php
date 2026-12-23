<?php

namespace App\Services\Ppb;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class SchedulePickDisplay
{
    public function load(Collection $games, bool $withNative = true): array
    {
        if ($games->isEmpty()) return [];
        $ids = $games->pluck('id');
        $archives = DB::table('ppb_legacy_pick_contents')->whereIn('game_id', $ids)->get()->groupBy('game_id');
        $submissions = DB::table('ppb_submissions')->whereIn('game_id', $ids)
            ->whereIn('status', ManuscriptStatus::FORMAL)->orderByDesc('id')->get();
        $byAssignment = $submissions->groupBy('assignment_id');
        $legacyByNative = array_flip(app(Evaluation\EvaluationSubjects::class)->mappings());
        $events = DB::table('ppb_schedule_events')->whereIn('game_id', $ids)
            ->where('event', 'legacy_archived_pick')->orderBy('id')->get();
        $assigned = $archived = $unlinked = [];
        foreach ($games as $game) {
            $picks = $archives->get($game->id, collect());
            foreach ($game->assignments->where('status', 'active') as $assignment) {
                $analyst = $assignment->current_analyst_id;
                $kind = $assignment->kind;
                $submission = $byAssignment->get($assignment->id, collect())->first(fn ($row) =>
                    $row->game_id == $game->id && $row->kind === $kind && $row->submitted_analyst_id == $analyst);
                // Always write to the slot, even when reading a pre-cutover manual decision.
                if ($kind !== 'long' && $submission && PickResults::native($submission)) {
                    $assigned[$assignment->id] = [
                        'recommend_pick' => $submission->recommend_pick ?? null,
                        'short_analysis' => $submission->analysis_text ?? null,
                        'is_win' => null,
                        '_result_key' => [PickResults::SLOT, (int) $assignment->id],
                    ];
                    continue;
                }
                $candidates = $picks->where('kind', $kind);
                $byAnalyst = $candidates->where('legacy_analyst_id', $legacyByNative[$analyst] ?? -1);
                $archive = $submission?->legacy_source_pick_id
                    ? $candidates->firstWhere('source_pick_id', $submission->legacy_source_pick_id)
                    : ($byAnalyst->count() === 1 ? $byAnalyst->first() : null);
                $legacyId = $submission?->legacy_source_pick_id ?: $archive?->source_pick_id;
                $assigned[$assignment->id] = $this->preview($submission?->content_body, $archive)
                    + ['_result_key' => $legacyId ? [PickResults::LEGACY, (int) $legacyId] : [PickResults::SLOT, (int) $assignment->id]];
            }
        }
        $this->addNative($games, $assigned, $withNative);
        foreach ($events as $event) {
            $detail = json_decode((string) $event->detail_json, true);
            $slot = (int) ($detail['slot_no'] ?? 0);
            if (!($detail['historical_only'] ?? false) || ($detail['kind'] ?? null) !== 'pick'
                || $slot < 1 || $slot > 5 || (int) ($detail['analyst_id'] ?? 0) < 1) continue;
            $archive = $archives->get($event->game_id, collect())->where('kind', 'pick')
                ->firstWhere('source_pick_id', $detail['source_pick_id'] ?? null);
            $sourceId = $archive?->source_pick_id ?? $detail['source_pick_id'] ?? null;
            $archived[$event->game_id][$slot] = $detail + [
                'preview' => $this->preview(null, $archive, $detail['source_row'] ?? [])
                    + ($sourceId ? ['_result_key' => [PickResults::LEGACY, (int) $sourceId]] : []),
            ];
        }
        foreach ($submissions->where('status', 'legacy_imported')->whereNull('assignment_id') as $submission) {
            $body = json_decode((string) $submission->content_body, true);
            $slot = $body['legacy_slot_no'] ?? null;
            $label = $body['legacy_analyst_label'] ?? null;
            if (!($body['_ppb_legacy_pick_v1'] ?? false) || !is_int($slot) || !is_string($label)) continue;
            $archive = $archives->get($submission->game_id, collect())
                ->firstWhere('source_pick_id', $submission->legacy_source_pick_id);
            if (!$archive || $archive->kind !== $submission->kind) continue;
            $unlinked[$submission->game_id][$submission->kind][$slot] = [
                'name' => $label, 'preview' => $this->preview($submission->content_body, $archive)
                    + ['_result_key' => [PickResults::LEGACY, (int) $archive->source_pick_id]],
            ];
        }
        $this->applyResults($assigned, $archived, $unlinked);
        return ['assigned' => $assigned, 'archived' => $archived, 'unlinked' => $unlinked];
    }

    /** ADM:2113-2140 results stored in V2 win over the imported / rating value (see PickResults). */
    private function applyResults(array &$assigned, array &$archived, array &$unlinked): void
    {
        $keys = [PickResults::LEGACY => [], PickResults::SLOT => []];
        $collect = function (array $pick) use (&$keys) {
            if (isset($pick['_result_key'])) $keys[$pick['_result_key'][0]][] = $pick['_result_key'][1];
        };
        foreach ($assigned as $pick) $collect($pick);
        foreach ($archived as $slots) foreach ($slots as $slot) $collect($slot['preview']);
        foreach ($unlinked as $kinds) foreach ($kinds as $slots) foreach ($slots as $slot) $collect($slot['preview']);
        $results = app(PickResults::class);
        $states = [PickResults::LEGACY => $results->states(PickResults::LEGACY, $keys[PickResults::LEGACY]),
            PickResults::SLOT => $results->states(PickResults::SLOT, $keys[PickResults::SLOT])];
        if ($states[PickResults::LEGACY] === [] && $states[PickResults::SLOT] === []) return;
        $apply = function (array &$pick) use ($states) {
            [$type, $id] = $pick['_result_key'] ?? [null, null];
            if ($type !== null && isset($states[$type][$id])) {
                $pick['is_win'] = $states[$type][$id];
                $pick['_stored_result'] = true;
            }
        };
        foreach ($assigned as &$pick) $apply($pick);
        unset($pick);
        foreach ($archived as &$slots) foreach ($slots as &$slot) $apply($slot['preview']);
        unset($slots, $slot);
        foreach ($unlinked as &$kinds) foreach ($kinds as &$slots) foreach ($slots as &$slot) $apply($slot['preview']);
        unset($kinds, $slots, $slot);
    }

    /**
     * ADM:247-327 (old shift card): every slot shows its stored recommend_pick, short_analysis and
     * is_win, plus the display-only 代班 suffix "( 代X )" (BONUS "(代X)", ADM:272-277, 301-306).
     * Imported rows already carry those values; native V2 manuscripts and their V2 result are added
     * here so an uploaded pick no longer shows "尚未推薦". Long slots keep their WP link row.
     */
    private function addNative(Collection $games, array &$assigned, bool $withText): void
    {
        $active = $games->flatMap(fn ($game) => $game->assignments->where('status', 'active')->all())->keyBy('id');
        if ($active->isEmpty()) return;
        $native = DB::table('ppb_submissions')->whereIn('assignment_id', $active->keys())
            ->where('status', '!=', 'legacy_imported')->orderBy('id')->get(['id', 'assignment_id']);
        $results = $native->isNotEmpty() && Schema::hasTable('ppb_evaluation_ratings')
            ? DB::table('ppb_evaluation_ratings')->where('source_type', 'v2')->whereIn('source_id', $native->pluck('id'))->pluck('result_state', 'source_id')
            : collect();
        foreach ($native as $row) {
            $win = $results[$row->id] ?? null;
            if (isset($assigned[$row->assignment_id]) && in_array((int) ($assigned[$row->assignment_id]['is_win'] ?? 0), [0], true) && in_array((int) $win, [1, 2], true)) {
                $assigned[$row->assignment_id]['is_win'] = (int) $win;
            }
        }
        if (!$withText) return;
        foreach ($games as $game) {
            try {
                $slots = app(Line\AssignmentManuscripts::class)->forGame((int) $game->id);
            } catch (HttpExceptionInterface) {
                continue; // Conflicting manuscript rows keep the imported-only display.
            }
            foreach ($slots as $slot) {
                $id = $slot['assignment_id'];
                $assignment = $active->get($id);
                if (!$assignment || !isset($assigned[$id]) || $assignment->kind === 'long') continue;
                $pick = $assigned[$id];
                if (trim((string) ($pick['recommend_pick'] ?? '')) === '' && trim($slot['recommend']) !== '') $pick['recommend_pick'] = $slot['recommend'];
                if (trim((string) ($pick['short_analysis'] ?? '')) === '' && trim($slot['analysis']) !== '') $pick['short_analysis'] = $slot['analysis'];
                if (!empty($slot['substitute_label'])) {
                    $pick['recommend_pick'] = (string) ($pick['recommend_pick'] ?? '')
                        .($assignment->kind === 'bonus' ? '(代'.$slot['substitute_label'].')' : '( 代'.$slot['substitute_label'].' )');
                }
                $assigned[$id] = $pick;
            }
        }
    }

    private function preview(?string $body, ?object $archive, array $fallback = []): array
    {
        $json = json_decode((string) $body, true);
        if (!($json['_ppb_legacy_pick_v1'] ?? false)) $json = [];
        $pick = [];
        foreach (['recommend_pick', 'short_analysis', 'is_win'] as $field) {
            $value = $json[$field] ?? null;
            $column = $field === 'is_win' ? 'legacy_is_win' : $field;
            $pick[$field] = (is_string($value) || is_int($value)) && trim((string) $value) !== ''
                ? $value : ($archive?->$column ?? $fallback[$field] ?? null);
        }
        return $pick;
    }
}
