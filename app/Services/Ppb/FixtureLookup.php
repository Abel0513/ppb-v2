<?php

namespace App\Services\Ppb;

use App\Models\PpbGame;
use Illuminate\Support\Facades\DB;

/** LegacyScheduleRepair::lookup. All comparison timestamps here are UTC. */
final class FixtureLookup
{
    public static function forImport(array $index, array $game, string $recommended): ?object
    {
        $away = trim((string) ($game['away'] ?? ''));
        $home = trim((string) ($game['home'] ?? ''));
        if (in_array($away, ['', '—'], true) || in_array($home, ['', '—'], true) || $away === $home) {
            ['away' => $away, 'home' => $home] = GameMatchup::resolve(new PpbGame([
                'league' => $game['league'], 'matchup_text' => $game['matchup'],
                'away_team' => $away, 'home_team' => $home,
            ]), null);
            if ($away === '' || $home === '') return null;
        }

        return self::choose($index[$away][$home] ?? [], $recommended, $game['matchup'], true);
    }

    public static function forGame(PpbGame $game): ?object
    {
        if (!$game->recommended_at || !DB::connection()->getSchemaBuilder()->hasColumns('ppb_sport_fixtures', ['starts_at', 'away_team', 'home_team'])) return null;
        return self::lookup($game, false, false);
    }

    /** A display time may be shared by several IDs, but judging requires one identity. */
    public static function forJudging(PpbGame $game, bool $lock = false): ?object
    {
        if ($game->fixture_id !== null || $game->matchup_mode !== 'manual' || !$game->recommended_at) return null;

        return self::lookup($game, true, $lock);
    }

    /** Absence is different from choose()/league/explicit-time rejection. Judging only. */
    public static function hasJudgingCandidates(PpbGame $game, bool $lock = false): bool
    {
        ['away' => $away, 'home' => $home] = GameMatchup::resolve($game, null);
        if ($away === '' || $home === '') {
            return false;
        }

        // Include unknown/earlier times: an existing local identity must not become a remote fallback.
        return DB::table('ppb_sport_fixtures')->where('away_team', $away)->where('home_team', $home)
            ->when($lock, fn ($query) => $query->lockForUpdate())->get(['id'])->isNotEmpty();
    }

    private static function lookup(PpbGame $game, bool $judging, bool $lock): ?object
    {
        ['league' => $league, 'away' => $away, 'home' => $home] = GameMatchup::resolve($game, null);
        if ($away === '' || $home === '') return null;

        $recommended = $game->recommended_at->toImmutable()->utc()->toDateTimeString();
        $rows = DB::table('ppb_sport_fixtures')->where('away_team', $away)->where('home_team', $home)
            ->where('starts_at', '>', $recommended)
            ->when($lock, fn ($query) => $query->lockForUpdate())->get();
        $matchup = (string) $game->matchup_text;
        $nfl = $judging && self::judgingLeague($league) === 'NFL';
        $fixture = self::choose($rows, $recommended, $matchup, $judging, $nfl);
        if (!$judging) return $fixture;
        if (!$fixture || ($league !== '' && self::judgingLeague($league) !== self::judgingLeague($fixture->league))) return null;
        if ($game->starts_at && $game->starts_at->toImmutable()->utc()->toDateTimeString() !== $fixture->starts_at) return null;

        return $fixture;
    }

    private static function judgingLeague(?string $league): ?string
    {
        return match (strtoupper(trim((string) $league))) {
            'NFL', '國家美式足球聯盟' => 'NFL',
            default => $league,
        };
    }

    private static function nflMatchup(string $matchup): string
    {
        [$prefix, $teams] = array_pad(explode(' ', trim($matchup), 2), 2, '');
        return trim(self::judgingLeague($prefix).' '.$teams);
    }

    private static function choose(iterable $rows, string $recommended, string $matchup, bool $binding, bool $nfl = false): ?object
    {
        // Rank aliases equally so duplicate identities cannot win by spelling alone.
        $matchup = $nfl ? self::nflMatchup($matchup) : trim($matchup);
        $best = null;
        $bestRank = null;
        $ambiguous = false;
        foreach ($rows as $row) {
            if ($row->starts_at <= $recommended) continue;
            $full = trim(($row->league ?? '').' '.$row->away_team.'@'.$row->home_team);
            $rank = [($nfl ? self::nflMatchup($full) : $full) !== $matchup, $row->starts_at];
            if ($best === null || $rank < $bestRank) {
                $best = $row;
                $bestRank = $rank;
                $ambiguous = false;
            } elseif ($rank === $bestRank) {
                $ambiguous = true;
            }
        }

        // Tied rows agree on time but cannot establish a unique permanent ID.
        return $binding && $ambiguous ? null : $best;
    }
}
