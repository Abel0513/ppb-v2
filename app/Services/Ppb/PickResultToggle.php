<?php

declare(strict_types=1);

namespace App\Services\Ppb;

use App\Models\PpbAssignment;
use App\Models\PpbGame;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * ADM:2113-2140 toggleWin for the admin shift card (shift.tpl:894-896, 918-920, 942-944, 966-968, 990-992
 * and BONUS 1014-1016; the long row 1026-1031 has no toggle). The cycle starts from the state the card shows.
 */
final class PickResultToggle
{
    public function __construct(private PickResults $results, private SchedulePickDisplay $display) {}

    /** @return array{is_win:int, source_type:string, source_id:int} */
    public function forAssignment(int $gameId, int $assignmentId): array
    {
        return $this->run($gameId, function (PpbGame $game) use ($assignmentId) {
            $assignment = PpbAssignment::whereKey($assignmentId)->where('game_id', $game->id)->lockForUpdate()->first();
            abort_unless($assignment && $assignment->status === 'active' && in_array($assignment->kind, ['pick', 'bonus'], true), 422, '資料不存在');
            $game->setRelation('assignments', $game->assignments()->get());
            $pick = $this->display->load(collect([$game]), false)['assigned'][$assignment->id] ?? [];
            [$type, $id] = $pick['_result_key'] ?? [PickResults::SLOT, (int) $assignment->id];
            return [$type, (int) $id, $pick['is_win'] ?? 0, ['assignment_id' => (int) $assignment->id, 'kind' => $assignment->kind, 'slot_no' => (int) $assignment->slot_no]];
        });
    }

    /** Imported slots that no longer have a V2 assignment (archived / unlinked rows on the card). */
    public function forLegacyPick(int $gameId, int $sourcePickId): array
    {
        return $this->run($gameId, function (PpbGame $game) use ($sourcePickId) {
            $row = DB::table('ppb_legacy_pick_contents')->where('game_id', $game->id)->where('source_pick_id', $sourcePickId)
                ->whereIn('kind', ['pick', 'bonus'])->first();
            abort_unless($row !== null, 422, '資料不存在');
            $game->setRelation('assignments', $game->assignments()->get());
            $display = $this->display->load(collect([$game]), false);
            $current = $row->legacy_is_win;
            foreach ([...array_values($display['archived'][$game->id] ?? []), ...array_values($display['unlinked'][$game->id][$row->kind] ?? [])] as $slot) {
                if ((int) ($slot['preview']['_result_key'][1] ?? 0) === $sourcePickId) $current = $slot['preview']['is_win'] ?? $current;
            }
            return [PickResults::LEGACY, $sourcePickId, $current, ['kind' => $row->kind, 'legacy_slot' => true]];
        });
    }

    private function run(int $gameId, callable $resolve): array
    {
        abort_unless($this->results->available(), 503, '勝負切換尚未啟用，請先完成資料表遷移。');
        $result = DB::transaction(function () use ($gameId, $resolve) {
            // One game lock serialises double clicks and concurrent admins on the same card.
            $game = PpbGame::whereKey($gameId)->lockForUpdate()->first();
            abort_unless($game !== null, 404, '資料不存在');
            [$type, $id, $shown, $detail] = $resolve($game);
            $row = DB::table('ppb_pick_results')->where('source_type', $type)->where('source_id', $id)->lockForUpdate()->first();
            $before = $row ? (int) $row->result_state : $shown;
            $after = PickResults::next($before);
            $actor = Auth::guard('ppb')->id();
            if ($row) {
                $revision = (int) $row->revision + 1;
                DB::table('ppb_pick_results')->where('id', $row->id)->update(['result_state' => $after, 'revision' => $revision,
                    'game_id' => $game->id, 'actor_id' => $actor, 'updated_at' => now()]);
            } else {
                $revision = 1;
                DB::table('ppb_pick_results')->insert(['source_type' => $type, 'source_id' => $id, 'game_id' => $game->id,
                    'result_state' => $after, 'revision' => 1, 'actor_id' => $actor, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('ppb_schedule_events')->insert(['game_id' => $game->id, 'actor_id' => $actor, 'event' => 'pick.result_toggled',
                'detail_json' => json_encode($detail + ['source_type' => $type, 'source_id' => $id,
                    'before' => $before === null ? null : (int) $before, 'after' => $after, 'revision' => $revision], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now()]);
            return ['is_win' => $after, 'source_type' => $type, 'source_id' => $id];
        });
        LegacyUnsettledCount::forgetToday();
        return $result;
    }
}
