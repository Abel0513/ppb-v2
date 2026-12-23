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
        ['away' => $away, 'home' => $home] = GameMatchup::resolve($game, null);
        if ($away === '' || $home === '') return null;
        $recommended = $game->recommended_at->toImmutable()->utc()->toDateTimeString();
        $rows = DB::table('ppb_sport_fixtures')->where('away_team', $away)->where('home_team', $home)
            ->where('starts_at', '>', $recommended)->get();

        return self::choose($rows, $recommended, (string) $game->matchup_text, false);
    }

    private static function choose(iterable $rows, string $recommended, string $matchup, bool $binding): ?object
    {
        $best = null;
        $bestRank = null;
        $ambiguous = false;
        foreach ($rows as $row) {
            if ($row->starts_at <= $recommended) continue;
            $full = trim(($row->league ?? '').' '.$row->away_team.'@'.$row->home_team);
            $rank = [$full !== trim($matchup), $row->starts_at];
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
