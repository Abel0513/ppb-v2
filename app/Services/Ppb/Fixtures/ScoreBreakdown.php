<?php

namespace App\Services\Ppb\Fixtures;

final class ScoreBreakdown
{
    public static function split(string $sport, array $score): array
    {
        $empty = ['away' => null, 'home' => null];
        if ($score['status'] !== 'Final' || ! isset($score['result']['away']['score'],$score['result']['home']['score'])) {
            return ['score' => $empty];
        }
        $regular = match ($sport) {
            'NBA', 'BSK', 'NFL' => 4,
            'FTB' => 2,
            'ICE' => 3,
            'MLB','BSE','CPB','NPB','KBO' => 9,
            default => null,
        };
        $periods = [];
        $final = [];
        foreach (['away', 'home'] as $side) {
            $team = $score['result'][$side] ?? [];
            $final[$side] = $team['score'] ?? null;
            $box = $team['box'] ?? [];
            if (! is_array($box) || ! array_is_list($box) || array_filter($box, fn ($v) => ! is_int($v) || $v < 0)) {
                $box = [];
            }
            $boxes[$side] = $box;
        }
        $count = count($boxes['away']);
        if ($count && $count === count($boxes['home'])) {
            foreach ($boxes['away'] as $i => $away) {
                $periods[] = ['away' => $away, 'home' => $boxes['home'][$i]];
            }
        }
        $result = ['final_score' => $final];
        if ($periods) {
            $result['periods'] = $periods;
        }
        $extra = $regular && max($count, count($boxes['home'])) > $regular;
        if (isset($score['regulation'])) {
            $normal = $score['regulation'];
            if (is_int($normal['away'] ?? null) && is_int($normal['home'] ?? null)
                && min($normal['home'], $normal['away']) >= 0 && $normal['home'] <= $final['home'] && $normal['away'] <= $final['away']) {
                return ['score' => $normal, 'overtime' => ['away' => $final['away'] - $normal['away'], 'home' => $final['home'] - $normal['home']]] + $result;
            }

            return ['score' => $empty] + $result;
        }
        // A raw hockey final may include a shootout. Require period evidence or explicit regulation.
        if ($sport === 'ICE' && count($periods) < 3) {
            return ['score' => $empty] + $result;
        }
        if ($regular && count($periods) === $regular && (array_sum($boxes['away']) !== $final['away'] || array_sum($boxes['home']) !== $final['home'])) {
            if (! empty($score['overtime']) && array_sum($boxes['away']) <= $final['away'] && array_sum($boxes['home']) <= $final['home']) {
                return ['score' => ['away' => array_sum($boxes['away']), 'home' => array_sum($boxes['home'])]] + $result;
            }

            return ['score' => $empty] + $result;
        }
        if (! $extra && empty($score['overtime'])) {
            return ['score' => $final] + $result;
        }
        if (! $extra || ! $periods) {
            return ['score' => $empty] + $result;
        }
        foreach ($final as $side => $total) {
            if (array_sum($boxes[$side]) !== $total) {
                return ['score' => $empty] + $result;
            }
            $normal[$side] = array_sum(array_slice($boxes[$side], 0, $regular));
            $ot[$side] = $total - $normal[$side];
        }

        return ['score' => $normal, 'overtime' => $ot] + $result;
    }
}
