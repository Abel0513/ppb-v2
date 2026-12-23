<?php

namespace App\Services\Ppb\Substitute;

final class Markets
{
    public function choose(array $g, array $stats, ?array $odds): array
    {
        $complete = $g['away'] !== '' && $g['home'] !== '';
        $standard = $g['type'] === 2 || (in_array($g['type'], [1, 3], true) && $g['line'] !== null);
        if (!$complete || ($odds === null && !$standard)) {
            $custom = $odds === null && in_array($g['type'], [4, 5], true) ? trim((string) $g['raw']) : '';
            $team = $g['home'] ?: $g['away'];
            $pick = $custom !== '' ? $custom : ($team ? '看好'.$team : '雙方拉鋸');
            return ['title' => '推 '.$pick, 'pick' => $pick, 'label' => '特殊玩法', 'fallback' => true];
        }

        $a = $stats[$g['awayShort']] ?? null;
        $h = $stats[$g['homeShort']] ?? null;
        // Partial samples inform prose only. Keep market selection unchanged.
        if (($a['場次'] ?? 0) !== 5 || ($h['場次'] ?? 0) !== 5) {
            $a = $h = null;
        }
        $margin = $a && $h ? ($h['平均淨分差'] - $a['平均淨分差']) / 2 : 0;
        $total = $a && $h ? ($a['場均得'] + $a['場均失'] + $h['場均得'] + $h['場均失']) / 2 : null;
        $v = $g['line'];
        if ($odds === null) {
            if ($g['type'] === 3) {
                return $this->total('全場總分', $v, $total);
            }
            $side = $margin + ($g['type'] === 1 ? $v : 0) >= 0 ? 'home' : 'away';
            if ($g['type'] === 2) {
                return $this->win($g, $side);
            }
            $line = $side === 'home' ? $v : -$v;

            return ['title' => '推 全場讓分 '.$g[$side].($line > 0 ? '+' : '').$line, 'pick' => $g[$side.'Short'].($line > 0 ? '全場受讓' : '全場讓分'), 'label' => $side === 'home' ? '主隊' : '客隊', 'line' => $line];
        }
        // Only accept active, priced choices. Prefer the shorter price.
        $options = [];
        $quarters = in_array($g['sport'], ['NBA', 'BSK'], true);
        $halves = $quarters || $g['sport'] === 'FTB';
        $periods = ['normal' => '全場'];
        if ($halves) $periods['normal_h1'] = '上半場';
        if ($quarters) $periods['normal_q1'] = '第一節';
        foreach ($periods as $k => $period) {
            if ($g['type'] === 2 && $k === 'normal') {
                continue;
            }
            $market = $odds[$k] ?? [];
            foreach (['h' => 'home', 'a' => 'away', 't' => 'draw'] as $key => $side) {
                if ((string) ($market['s'] ?? '') === '1' && is_numeric($market[$key] ?? null) && $market[$key] > 1) {
                    $options[] = [$market[$key], $this->win($g, $side, $period)];
                }
            }
        }
        foreach (['total' => '全場總分', 'total_home' => $g['homeShort'].'單隊總分', 'total_away' => $g['awayShort'].'單隊總分', 'total_h1' => '上半場總分'] as $k => $name) {
            if (($g['type'] === 3 && $k === 'total') || (!$halves && $k === 'total_h1')) {
                continue;
            }
            foreach (is_array($odds[$k] ?? null) ? $odds[$k] : [] as $line => $m) {
                if (! is_numeric($line) || $line <= 0 || (string) ($m['s'] ?? '') !== '1') {
                    continue;
                }
                foreach (['o' => '大', 'u' => '小'] as $key => $choice) {
                    if (is_numeric($m[$key] ?? null) && $m[$key] > 1) {
                        $options[] = [$m[$key], $this->total($name, (float) $line, null, $choice)];
                    }
                }
            }
        }
        usort($options, fn ($a, $b) => $a[0] <=> $b[0]);
        if ($options) {
            return $options[0][1];
        }
        // Unpriced opinion only: never manufacture an odds line.
        if ($g['type'] !== 2 || !$halves) {
            return $this->win($g, $margin >= 0 ? 'home' : 'away') + ['fallback' => true];
        }

        return $this->win($g, $margin >= 0 ? 'home' : 'away', '上半場') + ['fallback' => true];
    }

    private function win(array $g, string $side, string $period = '全場'): array
    {
        $team = $side === 'draw' ? '和局' : $g[$side.'Short'];

        return ['pick' => $period.'不讓分 '.$team, 'title' => '推 '.$period.'不讓分 '.($side === 'draw' ? '和局' : $g[$side]), 'label' => ['home' => '主隊', 'away' => '客隊', 'draw' => '和局'][$side]];
    }

    private function total(string $name, float $line, ?float $average, ?string $choice = null): array
    {
        $choice ??= $average !== null && $average > $line ? '大' : '小';

        return ['title' => "推 $name $line $choice", 'pick' => $name.$choice.'分', 'label' => $choice.'分', 'line' => $line];
    }
}
