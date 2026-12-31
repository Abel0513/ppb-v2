<?php

declare(strict_types=1);

namespace App\Services\Ppb;

use App\Models\PpbGame;
use App\Services\Ppb\Judging\EspnNflScores;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * ADM:3614-3666 getUnsettledCount / getUnsettledList: DISTINCT gid of analyst_pick rows with is_long=0, now including submitted BONUS,
 * is_win 0 or NULL and recommended_time before today 00:00 (Asia/Taipei); the list is G/E + number, matchup and
 * "m/d H:i", ordered by recommended_time ASC.
 */
class LegacyUnsettledCount
{
    // Badge and dropdown only. Display codes can be reassigned or reused across months.
    private const HIDDEN_GAME_IDS = [713, 636, 639];
    private const CACHE_PREFIX = 'ppb:legacy-unsettled:v10:';

    public function __construct(private SchedulePickDisplay $display) {}

    private static function cacheKey(CarbonImmutable $today): string
    {
        return self::CACHE_PREFIX.$today->toDateString();
    }

    /** Last successfully computed count, rendered immediately while the badge refreshes. */
    public static function lastKnown(): ?int
    {
        try {
            $value = Cache::get(self::cacheKey(CarbonImmutable::today('Asia/Taipei')).':last');
        } catch (\Throwable) {
            return null;
        }

        return is_int($value) ? $value : null;
    }

    /** A V2 勝負 toggle must show on the next poll, like the old live query. */
    public static function forgetToday(): void
    {
        try {
            $key = self::cacheKey(CarbonImmutable::today('Asia/Taipei'));
            Cache::forget($key);
            Cache::forget($key.':last');
        } catch (\Throwable) {
            // The badge cache is advisory.
        }
    }

    public function snapshot(): array
    {
        $today = CarbonImmutable::today('Asia/Taipei');
        $key = self::cacheKey($today);
        $snapshot = Cache::remember($key, 300, fn () => $this->localSnapshot($today));
        Cache::put($key.':last', $snapshot['count'], $today->addDay());

        return $snapshot;
    }

    /** Same old rule computed from V2 data only (used when the old-site read is unavailable). */
    public function localSnapshot(?CarbonImmutable $today = null): array
    {
        $games = $this->localGames($today ?? CarbonImmutable::today('Asia/Taipei'));

        return ['count' => count($games), 'games' => $this->format($games)];
    }

    /** One row per game, including submitted BONUS and existing legacy pick history. */
    private function localGames(CarbonImmutable $today): array
    {
        $start = $today->subDays(30)->utc();
        $end = $today->utc();
        $out = [];
        PpbGame::where('recommended_at', '>=', $start->toDateTimeString())->where('recommended_at', '<', $end->toDateTimeString())
            ->where('status', '!=', 'cancelled')
            ->whereNotIn('id', self::HIDDEN_GAME_IDS)
            ->with(['assignments' => fn ($q) => $q->where('status', 'active')->whereIn('kind', ['pick', 'bonus'])
                ->whereExists(fn ($sub) => $sub->selectRaw('1')->from('ppb_submissions as s')
                    ->whereColumn('s.game_id', 'ppb_assignments.game_id')
                    ->whereColumn('s.kind', 'ppb_assignments.kind')
                    ->whereColumn('s.submitted_analyst_id', 'ppb_assignments.current_analyst_id')
                    ->whereIn('s.status', ManuscriptStatus::FORMAL)
                    ->where(fn ($status) => $status->where('s.status', '!=', 'changes_requested')->orWhereNotNull('s.submitted_at'))
                    ->where(fn ($link) => $link->whereColumn('s.assignment_id', 'ppb_assignments.id')
                        ->orWhere(fn ($legacy) => $legacy->whereNull('s.assignment_id')->where('s.status', 'legacy_imported'))))])
            ->chunkById(200, function ($batch) use (&$out) {
                if ($batch->isEmpty()) return;
                $display = $this->display->load($batch, false);
                foreach ($batch as $game) {
                    $pickPending = $bonusPending = false;
                    foreach ($game->assignments as $assignment) {
                        $state = $display['assigned'][$assignment->id]['is_win'] ?? null;
                        if (in_array((int) $state, [1, 2], true)) continue;
                        if ($assignment->kind === 'bonus') {
                            $bonusPending = true;
                        } else {
                            $pickPending = true;
                        }
                    }
                    foreach ([$display['archived'][$game->id] ?? [], $display['unlinked'][$game->id]['pick'] ?? []] as $slots) {
                        foreach ($slots as $slot) {
                            if (!in_array((int) ($slot['preview']['is_win'] ?? null), [1, 2], true)) {
                                $pickPending = true;
                            }
                        }
                    }
                    if ($pickPending || $bonusPending) {
                        $kickoff = app(GameStartTime::class)->actual($game);
                        if (! $kickoff && EspnNflScores::supports((string) $game->league)) {
                            $kickoff = EspnNflScores::knownKickoff($game);
                        }
                        $out[] = [
                            'code' => $game->display_code,
                            ...($bonusPending && !$pickPending ? ['bonus_pending' => true] : []),
                            'sort' => $game->recommended_at,
                            'at' => $kickoff?->format('m/d H:i') ?? '—',
                            'matchup' => $game->matchup_text ?: $game->away_team.' @ '.$game->home_team,
                            'url' => route('ppb.games.index', ['game_id' => $game->id], false).'#ppb-game-'.$game->id,
                        ];
                    }
                }
            });

        return $out;
    }

    private function format(array $games): array
    {
        usort($games, fn ($left, $right) => $left['sort'] <=> $right['sort']);
        foreach ($games as &$game) {
            unset($game['sort']);
        }

        return $games;
    }
}
