<?php

namespace App\Services\Ppb;

use App\Models\PpbGame;

/** Shared identity for drafting and Expert fields. Never infer a fixture by name. */
final class GameMatchup
{
    private static function value(?string $text): string
    {
        $text = trim((string) $text);

        return $text === '—' ? '' : $text;
    }

    public static function resolve(PpbGame $game, ?object $fixture): array
    {
        $league = self::value($fixture?->league ?? null) ?: self::value($game->league);
        $text = trim((string) $game->matchup_text);
        foreach ([$game->league, $league] as $prefix) {
            if ($prefix && str_starts_with($text, $prefix.' ')) {
                $text = trim(substr($text, strlen($prefix)));
                break;
            }
        }
        $parts = explode('@', str_replace('＠', '@', $text));
        [$left, $right] = count($parts) === 2 ? array_map(self::value(...), $parts) : ['', ''];
        $away = self::value($fixture?->away_team ?? null);
        $home = self::value($fixture?->home_team ?? null);
        if ($away === $home) {
            $away = $home = '';
        }
        $away = $away ?: self::value($game->away_team) ?: $left;
        $home = $home ?: self::value($game->home_team) ?: $right;
        if ($away === $home) {
            [$away, $home] = $left !== $right ? [$left, $right] : ['', ''];
        }

        return compact('league', 'away', 'home');
    }
}
