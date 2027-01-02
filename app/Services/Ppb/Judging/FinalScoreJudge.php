<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use App\Services\Ppb\Fixtures\ScoreBreakdown;

final class FinalScoreJudge
{
    public function __construct(private readonly ScoreComparison $comparison = new ScoreComparison) {}

    public function judge(array $pick, string $sport, array $jbot): array
    {
        if (isset($pick['error'])) {
            return $this->skip($pick['error']);
        }
        if (isset($jbot['eligibility']) && $jbot['eligibility'] !== 'ready') {
            return $this->skip($jbot['eligibility']);
        }
        if (($jbot['status'] ?? null) !== 'Final') {
            return $this->skip('not final');
        }
        $period = $pick['period'];
        $quarters = in_array($sport, ['NBA', 'BSK', 'NFL'], true);
        $baseball = in_array($sport, ['MLB', 'NPB', 'KBO', 'BSE', 'CPB'], true);
        $offset = 0;
        $count = match ($period) {
            '全場' => 0,
            '上半場','下半場' => $quarters ? 2 : ($sport === 'FTB' ? 1 : null),
            default => null,
        };
        if ($period === '下半場') {
            $offset = $count;
        }
        if (preg_match('/^第([一二三四五六七八九1-9])([節局])$/uD', $period, $part)) {
            $n = (int) $part[1] ?: mb_strpos('零一二三四五六七八九', $part[1]);
            $limit = $part[2] === '局' ? ($baseball ? 9 : 0) : ($quarters ? 4 : ($sport === 'ICE' ? 3 : 0));
            if ($n <= $limit) {
                $count = 1;
                $offset = $n - 1;
            }
        }
        if ($count === null) {
            return $this->skip('unsupported period');
        }
        if ($count === 0 && (in_array($sport, ['FTB', 'ICE'], true) || ($pick['regulation_only'] ?? false))) {
            $regular = ScoreBreakdown::split($sport, $jbot)['score'];
        }
        if ($pick['market'] === '角球大小') {
            $corners = match ($period) {
                '全場' => $jbot['market_stats']['corners'] ?? null,
                '上半場' => $jbot['market_stats']['first_half_corners'] ?? null,
                '下半場' => $jbot['market_stats']['second_half_corners'] ?? null,
                default => null,
            };
            if (! $corners) {
                return $this->skip('missing period corner stats');
            }

            return $this->comparison->compare(3, $pick['choice'], $pick['line'], $corners['home'], $corners['away']);
        }
        foreach (['home', 'away'] as $side) {
            $data = $jbot['result'][$side] ?? [];
            $value = isset($regular) ? $regular[$side] : ($data['score'] ?? null);
            if (! is_int($value) || $value < 0) {
                return $this->skip('missing final score');
            }
            if ($count > 0) {
                $box = $data['box'] ?? null;
                if (! is_array($box) || ! array_is_list($box) || count($box) < $offset + $count) {
                    return $this->skip('missing box');
                }
                $parts = array_slice($box, $offset, $count);
                foreach ($parts as $part) {
                    if (! is_int($part) || $part < 0 || $part > $value) {
                        return $this->skip('invalid box');
                    }
                }
                $value = array_sum($parts);
                if ($value > $data['score']) {
                    return $this->skip('invalid box');
                }
            }
            $scores[$side] = $value;
        }

        if ($pick['market'] === '比分格式讓分') {
            if (! in_array($sport, ['FTB', 'ICE'], true) || $period !== '全場' || ! is_string($pick['line']) || ! in_array($pick['side'], ['home', 'away', null], true)
                || ($pick['side'] === 'home' ? $pick['choice'] !== '主隊' : ($pick['side'] === 'away' ? $pick['choice'] !== '客隊' : $pick['choice'] !== '和局'))) {
                return $this->skip('unsupported ratio handicap sport, period or choice');
            }

            return $this->comparison->ratio($pick['choice'], $pick['line'], $scores['home'], $scores['away']);
        }

        if ($pick['market'] === '兩隊是否都進球') {
            if ($sport !== 'FTB' || $period !== '全場' || ! in_array($pick['choice'], ['是', '否'], true)
                || $pick['side'] !== null || $pick['line'] !== null) {
                return $this->skip('unsupported both-teams-to-score pick');
            }
            $actual = $scores['away'] > 0 && $scores['home'] > 0 ? '是' : '否';

            return ['state' => $pick['choice'] === $actual ? 1 : 2, 'reason' => '全場兩隊都進球：'.$actual];
        }

        $line = $pick['line'];
        $play = match ($pick['market']) {
            '讓分' => 1,'不讓分' => 2,'大小','單隊總分' => 3,default => null,
        };
        if ($play === null) {
            return $this->skip('unsupported play');
        }
        if ($play === 1 && $pick['side'] === 'away') {
            $line = RecommendationParser::opposite($line);
        }
        if ($pick['market'] === '單隊總分') {
            return $this->comparison->compare(3, $pick['choice'], $line, $scores[$pick['side']], 0);
        }

        return $this->comparison->compare($play, $pick['choice'], $line, $scores['home'], $scores['away']);
    }

    private function skip(string $reason): array
    {
        return ['state' => null, 'reason' => $reason];
    }
}
