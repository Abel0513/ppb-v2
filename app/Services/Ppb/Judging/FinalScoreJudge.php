<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

final class FinalScoreJudge
{
    public function __construct(private readonly ScoreComparison $comparison = new ScoreComparison) {}

    public function judge(array $pick, string $sport, array $jbot): array
    {
        if (isset($pick['error'])) {
            return $this->skip($pick['error']);
        }
        if (($jbot['status'] ?? null) !== 'Final') {
            return $this->skip('not final');
        }
        $period = $pick['period'];
        $basketball = in_array($sport, ['NBA', 'BSK'], true);
        $count = match ($period) {
            '全場' => 0,
            '第一節' => $basketball ? 1 : null,
            '上半場' => $basketball ? 2 : ($sport === 'FTB' ? 1 : null),
            default => null,
        };
        if ($count === null) {
            return $this->skip('unsupported period');
        }
        foreach (['home', 'away'] as $side) {
            $data = $jbot['result'][$side] ?? [];
            $value = $data['score'] ?? null;
            if (! is_int($value) || $value < 0) {
                return $this->skip('missing final score');
            }
            if ($count > 0) {
                $box = $data['box'] ?? null;
                if (! is_array($box) || ! array_is_list($box) || count($box) < $count) {
                    return $this->skip('missing box');
                }
                $parts = array_slice($box, 0, $count);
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
