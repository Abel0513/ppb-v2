<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

/**
 * Arithmetic for normalized picks with the applicable scores only. No free-text inference.
 * A null state is an abstention, never an instruction to clear a result.
 */
final class ScoreComparison
{
    /** @return array{state:?int,reason:string} */
    public function compare(int $play, string $choice, ?string $line, int $home, int $away): array
    {
        if ($home < 0 || $away < 0 || max($home, $away) > intdiv(PHP_INT_MAX, 8)) {
            return $this->unknown('invalid score');
        }

        if ($play === 2 && in_array($choice, ['主隊', '客隊', '和局'], true)) {
            $winner = match ($home <=> $away) {
                1 => '主隊', -1 => '客隊', 0 => '和局',
            };
            if ($winner === '和局' && $choice !== '和局') {
                return $this->unknown('team pick on draw requires market rules');
            }

            return ['state' => $choice === $winner ? 1 : 2, 'reason' => "score $home-$away selects $winner"];
        }

        $spread = $play === 1 && in_array($choice, ['主隊', '客隊'], true);
        $total = $play === 3 && in_array($choice, ['大分', '小分'], true);
        if (! $spread && ! $total) {
            return $this->unknown('unsupported market or choice');
        }
        if (! preg_match('/^([+-]?)([0-9]{1,6})(?:\.([05])0*)?$/D', $line ?? '', $parts)
            || ($total && $parts[1] === '-')) {
            return $this->unknown('missing or unsupported line');
        }

        // Twice the line keeps half points exact. The stored handicap is home-relative.
        $points = (2 * (int) $parts[2] + (int) (($parts[3] ?? '') === '5')) * ($parts[1] === '-' ? -1 : 1);
        $margin = $spread ? 2 * ($home - $away) + $points : 2 * ($home + $away) - $points;
        if ($margin === 0) {
            return $this->unknown('push settlement unverified');
        }
        if (in_array($choice, ['客隊', '小分'], true)) {
            $margin = -$margin;
        }

        return ['state' => $margin > 0 ? 1 : 2, 'reason' => "$choice margin ".($margin / 2)];
    }

    /** Verified three-way integer handicap: additions are away:home; ties are a draw, not a push. */
    public function ratio(string $choice, string $line, int $home, int $away): array
    {
        $add = RecommendationParser::ratio($line);
        if (! $add || ! in_array($choice, ['主隊', '客隊', '和局'], true) || min($home, $away) < 0 || max($home, $away) > intdiv(PHP_INT_MAX, 8)) {
            return $this->unknown('invalid ratio handicap');
        }
        $home += $add['home'];
        $away += $add['away'];
        $winner = match ($home <=> $away) {
            1 => '主隊', -1 => '客隊', 0 => '和局'
        };

        return ['state' => $choice === $winner ? 1 : 2, 'reason' => "比分格式讓分加後 {$away}:{$home}，{$winner}"];
    }

    private function unknown(string $reason): array
    {
        return ['state' => null, 'reason' => $reason];
    }
}
