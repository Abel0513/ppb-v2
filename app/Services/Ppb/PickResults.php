<?php

declare(strict_types=1);

namespace App\Services\Ppb;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The single 勝負 source for schedule slots (old analyst_pick.is_win, ADM:2113-2140).
 *
 * Precedence, used by every reader:
 *  - imported slot (old pick id S): ppb_pick_results[legacy:S] ?? imported is_win (content JSON / legacy_is_win)
 *  - native slot (assignment A, submission X): ppb_pick_results[assignment:A] ?? manual legacy override on rewritten imports ?? ppb_evaluation_ratings[v2:X].result_state ?? 0
 * Values: 0 未結算, 1 勝, 2 敗.
 */
final class PickResults
{
    public const LEGACY = 'legacy';
    public const SLOT = 'assignment';

    public static function native(object $row): bool
    {
        return in_array($row->status, ManuscriptStatus::NATIVE, true);
    }

    /** Imported picks keep all legacy results. Rewrites keep only manual decisions, including zero. */
    public static function joinOverrides(Builder $query, string $alias = 's'): Builder
    {
        return $query->leftJoin('ppb_pick_results as pra', fn ($join) => $join
            ->on('pra.source_id', '=', "$alias.assignment_id")->where('pra.source_type', self::SLOT))
            ->leftJoin('ppb_pick_results as prl', fn ($join) => $join
                ->on('prl.source_id', '=', "$alias.legacy_source_pick_id")->on('prl.game_id', '=', "$alias.game_id")
                ->where('prl.source_type', self::LEGACY)
                ->where(fn ($q) => $q->where("$alias.status", 'legacy_imported')
                    ->orWhereNotNull('prl.actor_id')->orWhere('prl.result_state', 0)));
    }

    /** Under the game lock, carry an explicit manual decision (including reset) across takeover. */
    public function inheritManual(int $game, int $seat, int $source): void
    {
        if (!$this->available()) return;
        $results = DB::table('ppb_pick_results');
        $old = (clone $results)->where('game_id', $game)->where('source_type', self::LEGACY)
            ->where('source_id', $source)
            ->where(fn ($q) => $q->whereNotNull('actor_id')->orWhere('result_state', 0))
            ->lockForUpdate()->first();
        if (!$old) return;
        $key = ['source_type' => self::SLOT, 'source_id' => $seat];
        if (!(clone $results)->where($key)->lockForUpdate()->exists()) {
            $results->insert($key + ['game_id' => $game, 'result_state' => $old->result_state,
                'actor_id' => $old->actor_id, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function available(): bool
    {
        // Asked several times per analyst row while rendering list pages; the answer does not
        // change within one request, so it is remembered on the current request only.
        return \App\Support\Ppb\RequestMemo::hasTable('ppb_pick_results');
    }

    /** @return array<int,int> source_id => result_state */
    public function states(string $type, iterable $ids): array
    {
        $list = [];
        foreach ($ids as $id) {
            if ($id !== null && (int) $id > 0) $list[(int) $id] = true;
        }
        if ($list === [] || !$this->available()) return [];
        $out = [];
        foreach (array_chunk(array_keys($list), 500) as $chunk) {
            foreach (DB::table('ppb_pick_results')->where('source_type', $type)->whereIntegerInRaw('source_id', $chunk)
                ->get(['source_id', 'result_state']) as $row) {
                $out[(int) $row->source_id] = (int) $row->result_state;
            }
            // Pre-#275 edits were toggled under the legacy key after takeover.
            // Keep the slot as the write key and never materialize results during a read.
            if ($type !== self::SLOT) continue;
            $missing = array_filter($chunk, fn ($id) => !isset($out[$id]));
            if (!$missing) continue;
            $rewrites = self::joinOverrides(DB::table('ppb_submissions as s'))
                ->whereIntegerInRaw('s.assignment_id', $missing)->whereIn('s.status', ManuscriptStatus::NATIVE)
                ->whereIn('s.kind', ['pick', 'bonus'])->whereNotNull('prl.source_id')
                ->get(['s.assignment_id', DB::raw('COALESCE(pra.result_state, prl.result_state) as effective_state')]);
            foreach ($rewrites as $row) {
                $out[(int) $row->assignment_id] = (int) $row->effective_state;
            }
        }
        return $out;
    }

    /**
     * M3: sorted [type, id, revision] of stored results behind evaluation records. Empty when none are stored,
     * so hashes of data without V2 toggles keep their previous value.
     */
    public function revisionFingerprint(iterable $records): array
    {
        if (!$this->available()) return [];
        $legacy = $slots = [];
        foreach ($records as $row) {
            if (($row['_source_type'] ?? null) === 'legacy') $legacy[] = $row['_source_id'] ?? null;
            elseif (($row['_source_type'] ?? null) === 'v2') $slots[] = $row['_assignment_id'] ?? null;
        }
        $out = [];
        foreach ([self::LEGACY => $legacy, self::SLOT => $slots] as $type => $ids) {
            $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($ids, fn ($id) => $id !== null)), fn ($id) => $id > 0)));
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach (DB::table('ppb_pick_results')->where('source_type', $type)->whereIntegerInRaw('source_id', $chunk)->get(['source_id', 'revision']) as $row) {
                    $out[] = [$type, (int) $row->source_id, (int) $row->revision];
                }
            }
        }
        sort($out);
        return $out;
    }

    public function state(string $type, ?int $id): ?int
    {
        return $id === null ? null : ($this->states($type, [$id])[$id] ?? null);
    }

    /**
     * Applies stored results to evaluation records (_source_type legacy => old pick id,
     * v2 => its _assignment_id slot). Records without a stored result are unchanged.
     */
    public function applyToRecords(iterable $records): array|Collection
    {
        $isCollection = $records instanceof Collection;
        $rows = $isCollection ? $records->all() : (array) $records;
        $legacy = $slots = [];
        foreach ($rows as $row) {
            if (($row['_source_type'] ?? null) === 'legacy') $legacy[] = $row['_source_id'] ?? null;
            elseif (($row['_source_type'] ?? null) === 'v2') $slots[] = $row['_assignment_id'] ?? null;
        }
        $legacy = $this->states(self::LEGACY, $legacy);
        $slots = $this->states(self::SLOT, $slots);
        if ($legacy !== [] || $slots !== []) {
            foreach ($rows as $index => $row) {
                $type = $row['_source_type'] ?? null;
                $state = $type === 'legacy' ? ($legacy[(int) ($row['_source_id'] ?? 0)] ?? null)
                    : ($type === 'v2' ? ($slots[(int) ($row['_assignment_id'] ?? 0)] ?? null) : null);
                if ($state !== null) {
                    $row['is_win'] = $state;
                    $rows[$index] = $row;
                }
            }
        }
        return $isCollection ? new Collection($rows) : $rows;
    }

    /** Old toggleWin cycle 0 -> 1 -> 2 -> 0 (ADM:2129-2131); same intval arithmetic as the old code. */
    public static function next(mixed $current): int
    {
        return ((int) $current + 1) % 3;
    }
}
