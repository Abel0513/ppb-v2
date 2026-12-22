<?php

namespace App\Services\Ppb\Line;

use App\Models\PpbSubmission;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema};

final class ShiftOffers
{
    /** Return seat IDs blocked by a submission, including imports not yet bound to a seat. */
    public static function blockedBySubmissions(Collection $games): array
    {
        $sources = $games->flatMap(fn ($game) => $game->submissions
            ->where('status', 'legacy_imported')->whereIn('kind', ['pick', 'bonus'])
            ->pluck('legacy_source_pick_id')->all())->filter()->unique();
        $archives = $sources->isEmpty() ? collect() : DB::table('ppb_legacy_pick_contents')
            ->whereIn('source_pick_id', $sources)->get()->keyBy('source_pick_id');

        $blocked = [];
        foreach ($games as $game) {
            foreach ($game->submissions as $row) {
                if (self::emptyImport($row, $archives->get($row->legacy_source_pick_id))) continue;
                if ($row->assignment_id !== null) {
                    $blocked[$row->assignment_id] = true;
                } elseif ($row->status === 'legacy_imported' && in_array($row->kind, ['pick', 'bonus'], true)) {
                    foreach ($game->assignments as $seat) {
                        if ($seat->kind === $row->kind && $seat->current_analyst_id == $row->submitted_analyst_id) {
                            $blocked[$seat->id] = true;
                        }
                    }
                }
            }
        }
        return $blocked;
    }

    private static function emptyImport(PpbSubmission $row, ?object $archive): bool
    {
        if ($row->status !== 'legacy_imported' || !in_array($row->kind, ['pick', 'bonus'], true)) return false;
        // SnapshotImporter stores the actual text in the archive. Older previews may also embed it in JSON.
        if ($row->legacy_source_pick_id !== null && (!$archive || $archive->game_id != $row->game_id
            || $archive->kind !== $row->kind || $archive->legacy_is_substitute > 1)) return false;
        $body = json_decode((string) $row->content_body, true);
        if (filled($row->content_body) && empty($body['_ppb_legacy_pick_v1'])) return false;

        return blank($row->analysis_text) && blank($row->recommend_pick)
            && blank($archive?->short_analysis) && blank($archive?->recommend_pick)
            && blank($body['short_analysis'] ?? null) && blank($body['recommend_pick'] ?? null);
    }

    /** Batch the state and history for both the shift cards and the edit dialog. */
    public function load(Collection $assignments): array
    {
        $seats = $assignments->where('status', 'active')->whereIn('kind', ['pick', 'bonus']);
        if ($seats->isEmpty()) return [];
        $ids = $seats->pluck('id');
        $states = Schema::hasTable('ppb_line_manuscript_states')
            ? DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $ids)->get()->keyBy('assignment_id')
            : null;
        $taken = Schema::hasTable('ppb_substitutions')
            ? DB::table('ppb_substitutions')->whereIn('assignment_id', $ids)->pluck('assignment_id')->flip()
            : collect();

        $offers = [];
        foreach ($seats as $seat) {
            $state = $states[$seat->id] ?? null;
            $open = (bool) ($state->open_substitute ?? false);
            $completed = $taken->has($seat->id) || (int) $seat->original_analyst_id !== (int) $seat->current_analyst_id;
            $offers[$seat->id] = [
                'open' => $open,
                'locked' => $open || $completed,
                'revision' => $states !== null && !$completed && config('ppb_line.enabled')
                    && (!$state || ($state->wp_status === 'pending' && $state->content_sha256 === null))
                    ? LineOperations::versionWithState($seat, $state) : null,
            ];
        }
        return $offers;
    }

    public function lockedSlots(Collection $assignments): array
    {
        $offers = $this->load($assignments);
        $locked = [];
        foreach ($assignments as $seat) {
            if ($offers[$seat->id]['locked'] ?? false) {
                $locked[$seat->kind === 'bonus' ? 'bonus' : $seat->slot_no] = $seat->current_analyst_id;
            }
        }
        return $locked;
    }
}
