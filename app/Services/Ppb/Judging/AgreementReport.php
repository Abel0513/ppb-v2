<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

final class AgreementReport
{
    public function __construct(private readonly ScoreComparison $judge) {}

    /**
     * Only normalized picks and confirmed final scores belong here.
     *
     * @param  iterable<array{home:int,away:int,picks:list<array{play:int,choice:string,line:?string,manual:?int}>}>  $games
     * @return list<string>
     */
    public function lines(iterable $games): array
    {
        $lines = [];
        $counts = [];
        $number = 0;
        $labels = [1 => '勝', 2 => '敗'];
        foreach ($games as $game) {
            $lines[] = sprintf('Game %d (%d-%d)', ++$number, $game['home'], $game['away']);
            foreach ($game['picks'] as $i => $pick) {
                $play = [1 => '讓分', 2 => '不讓分', 3 => '大小'][$pick['play']] ?? '其他';
                $result = $this->judge->compare($pick['play'], $pick['choice'], $pick['line'], $game['home'], $game['away']);
                $auto = $labels[$result['state']] ?? null;
                $manual = $labels[$pick['manual']] ?? null;
                $valid = $auto !== null && $manual !== null;
                $match = $valid && $auto === $manual;
                $reason = $manual === null ? 'manual result unavailable' : $result['reason'];
                $lines[] = sprintf('#%d %s auto=%s manual=%s %s %s', $i + 1, $play, $auto ?? '?', $manual ?? '?',
                    ! $valid ? 'skip' : ($match ? 'match' : 'mismatch'), $reason);
                foreach ([$play, 'overall'] as $key) {
                    $counts[$key] ??= [0, 0, 0];
                    $counts[$key][0] += (int) $match;
                    $counts[$key][1] += (int) $valid;
                    $counts[$key][2] += (int) ! $valid;
                }
            }
        }
        foreach ($counts as $key => [$hits, $total, $skips]) {
            $rate = $total ? sprintf('%.1f%%', 100 * $hits / $total) : 'N/A';
            $lines[] = "$key $hits/$total $rate skipped=$skips";
        }

        return $lines;
    }
}
