<?php

declare(strict_types=1);

namespace App\Services\Ppb;

use App\Models\PpbGame;
use App\Services\Ppb\Evaluation\LegacyPickRows;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * ADM:3614-3666 getUnsettledCount / getUnsettledList: DISTINCT gid of analyst_pick rows with is_long=0, is_bonus=0,
 * is_win 0 or NULL and recommended_time before today 00:00 (Asia/Taipei); the list is G/E + number, matchup and
 * "m/d H:i", ordered by recommended_time ASC.
 */
class LegacyUnsettledCount
{
    // The badge uses the legacy migration boundary as its lower time limit.
    private const WINDOW_START = '2026-10-15 00:00:00';
    private const CACHE_PREFIX = 'ppb:legacy-unsettled:v4:';
    private const LAST_KEY = 'ppb:legacy-unsettled:last:v2';
    private const PREVIOUS_LAST_KEY = 'ppb:legacy-unsettled:last:v1';

    public function __construct(private LegacyPickRows $picks, private PickResults $results, private SchedulePickDisplay $display) {}

    /** Last successfully computed count, rendered immediately while the badge refreshes. */
    public static function lastKnown(): ?int
    {
        try {
            $value = Cache::get(self::LAST_KEY)['count'] ?? Cache::get(self::PREVIOUS_LAST_KEY);
        } catch (\Throwable) {
            return null;
        }

        return is_int($value) ? $value : null;
    }

    /** A V2 勝負 toggle must show on the next poll, like the old live query. */
    public static function forgetToday(): void
    {
        try {
            Cache::forget(self::CACHE_PREFIX.CarbonImmutable::today('Asia/Taipei')->toDateTimeString());
        } catch (\Throwable) {
            // The badge cache is advisory.
        }
    }

    /** Old site rows (live read) plus V2-native games; V2 toggles on imported rows are applied. */
    public function snapshot(): array
    {
        $today = CarbonImmutable::today('Asia/Taipei')->toDateTimeString();

        $snapshot = Cache::remember(self::CACHE_PREFIX.$today, 300, function () use ($today) {
            $rows = [];
            foreach ($this->picks->select(['gid', 'is_win', 'recommended_time'], [
                ['column' => 'recommended_time', 'op' => '>=', 'value' => self::WINDOW_START],
                ['column' => 'recommended_time', 'op' => '<', 'value' => $today],
                ['column' => 'is_long', 'op' => '=', 'value' => 0],
                ['column' => 'is_bonus', 'op' => '=', 'value' => 0],
            ]) as $row) {
                if ($row['gid'] !== null) $rows[] = $row;
            }
            $overrides = $this->results->states(PickResults::LEGACY, array_column($rows, 'id'));
            $times = [];
            foreach ($rows as $row) {
                $state = $overrides[(int) $row['id']] ?? $row['is_win'];
                if (in_array($state, [null, 0, '0'], true)) {
                    $gid = (int) $row['gid'];
                    $time = $row['recommended_time'];
                    $times[$gid] = min($times[$gid] ?? $time, $time);
                }
            }

            $games = [...$this->gameList($times), ...$this->localGames(true)];

            return ['count' => count($games), 'games' => $this->format($games)];
        });
        Cache::put(self::LAST_KEY, $snapshot, now()->addDay());

        return $snapshot;
    }

    /** Same old rule computed from V2 data only (used when the old-site read is unavailable). */
    public function localSnapshot(): array
    {
        $games = $this->localGames(false);

        return ['count' => count($games), 'games' => $this->format($games)];
    }

    /**
     * Games whose pick slots (1-5; BONUS and long excluded) are not all 勝/敗. A slot is an active pick
     * assignment or an imported pick row still shown on the card (archived / unlinked), like analyst_pick rows.
     */
    private function localGames(bool $nativeOnly): array
    {
        $start = CarbonImmutable::parse(self::WINDOW_START, 'Asia/Taipei')->utc();
        $end = CarbonImmutable::today('Asia/Taipei')->utc();
        $out = [];
        PpbGame::where('recommended_at', '>=', $start->toDateTimeString())->where('recommended_at', '<', $end->toDateTimeString())
            ->where('status', '!=', 'cancelled')
            ->with(['assignments' => fn ($q) => $q->where('status', 'active')])
            ->chunkById(200, function ($batch) use (&$out, $nativeOnly) {
                if ($nativeOnly) {
                    $batch = $batch->reject(fn ($game) => (bool) (json_decode((string) $game->notes, true)['_ppb_legacy_game_v1'] ?? false))->values();
                }
                if ($batch->isEmpty()) return;
                $display = $this->display->load($batch, false);
                foreach ($batch as $game) {
                    $states = [];
                    foreach ($game->assignments->where('kind', 'pick') as $assignment) {
                        $states[] = $display['assigned'][$assignment->id]['is_win'] ?? null;
                    }
                    foreach ($display['archived'][$game->id] ?? [] as $slot) $states[] = $slot['preview']['is_win'] ?? null;
                    foreach ($display['unlinked'][$game->id]['pick'] ?? [] as $slot) $states[] = $slot['preview']['is_win'] ?? null;
                    if ($states !== [] && collect($states)->contains(fn ($state) => !in_array((int) $state, [1, 2], true))) {
                        $out[] = [
                            'code' => $game->display_code,
                            'at' => $game->recommended_at->toImmutable()->timezone('Asia/Taipei'),
                            'matchup' => $game->matchup_text ?: $game->away_team.' @ '.$game->home_team,
                            'url' => route('ppb.games.show', ['game' => $game], false),
                        ];
                    }
                }
            });

        return $out;
    }

    private function format(array $games): array
    {
        usort($games, fn ($left, $right) => $left['at'] <=> $right['at']);
        foreach ($games as &$game) {
            $game['at'] = $game['at']->format('m/d H:i');
        }

        return $games;
    }

    private function gameList(array $times): array
    {
        if ($times === []) {
            return [];
        }

        $imported = PpbGame::where(fn ($query) => $query->whereIntegerInRaw('id', array_keys($times))
            ->orWhere('notes', 'like', '%"legacy_source_schedule_id"%'))
            ->get(['id', 'notes', 'game_type', 'game_number', 'recommended_at', 'matchup_text', 'away_team', 'home_team']);

        $linked = $byId = [];
        foreach ($imported as $game) {
            $notes = json_decode((string) $game->notes, true);
            if (!($notes['_ppb_legacy_game_v1'] ?? false)) {
                continue;
            }

            $sourceId = $notes['legacy_source_schedule_id'] ?? null;
            if ($sourceId === null) {
                // The earlier import reused the legacy ID when available. Corroborate it with the time.
                $at = $game->recommended_at?->timezone('Asia/Taipei')->toDateTimeString();
                if ($at !== null && $at === ($times[$game->id] ?? null)) {
                    $byId[$game->id] = $game;
                }
            } elseif (is_int($sourceId) || (is_string($sourceId) && ctype_digit($sourceId))) {
                $linked[(int) $sourceId][] = $game;
            }
        }

        $games = [];
        foreach ($times as $gid => $time) {
            $matches = $linked[$gid] ?? [];
            $game = match (count($matches)) {
                0 => $byId[$gid] ?? null,
                1 => $matches[0],
                default => null,
            };
            $games[] = [
                'code' => $game?->display_code ?? '#'.$gid,
                'at' => $game?->recommended_at?->timezone('Asia/Taipei') ?? CarbonImmutable::parse($time, 'Asia/Taipei'),
                'matchup' => $game ? ($game->matchup_text ?: $game->away_team.' @ '.$game->home_team) : null,
                'url' => $game ? route('ppb.games.show', ['game' => $game], false) : null,
            ];
        }

        return $games;
    }
}
