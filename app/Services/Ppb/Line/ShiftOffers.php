<?php

namespace App\Services\Ppb\Line;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema};

final class ShiftOffers
{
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
