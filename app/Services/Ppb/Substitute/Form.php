<?php

namespace App\Services\Ppb\Substitute;

use App\Services\Ppb\Judging\JbotScoresClient;
use App\Services\Ppb\Schedule\JbotTeam;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class Form
{
    private array $days = [];

    public function __construct(private JbotScoresClient $client) {}

    private function rows(string $sport, string $date, bool $odds = false): ?array
    {
        $key = 'ppb:substitute:'.($odds ? 'odds' : 'history').":$sport:$date";
        // A run can last much longer than the odds TTL. Only pin history in memory.
        if (! $odds && array_key_exists($key, $this->days)) {
            return $this->days[$key];
        }
        try {
            $rows = Cache::get($key);
            if (! is_array($rows)) {
                $rows = $this->client->fetch($sport, $date, $odds)['rows'] ?? null;
                if ($rows !== null) {
                    Cache::put($key, $rows, $odds ? 60 : ($rows ? 21600 : 300));
                }
            }

            if (! $odds) {
                $this->days[$key] = $rows;
            }

            return $rows;
        } catch (\Throwable) {
            return null;
        }
    }

    public function odds(array $g): array
    {
        if (! preg_match('/^[0-9]{1,10}$/D', $g['number']) || $g['number'] === '8888') {
            return [];
        }
        $date = $g['start']->toDateString();
        $matches = [];
        foreach ($this->rows($g['sport'], $date, true) ?? [] as $row) {
            if (! is_array($row) || (string) ($row['id'] ?? '') !== $g['number'] || ($row['league'] ?? '') !== $g['league'] ||
            ($row['away'] ?? '') !== $g['away'] || ($row['home'] ?? '') !== $g['home']) {
                continue;
            }
            $time = $row['time'] ?? null;
            if ($time) {
                if (preg_match('/^\d\d?:\d\d(:\d\d)?$/', $time)) {
                    $time = "$date $time";
                }
                if (abs($g['start']->diffInMinutes(CarbonImmutable::parse($time, 'Asia/Taipei'))) > 15) {
                    continue;
                }
            }
            $matches[] = is_array($row['odds'] ?? null) ? $row['odds'] : [];
        }

        return count($matches) === 1 && count($matches[0]) === 1 ? ($matches[0][0] ?? []) : [];
    }

    public function recent(array $g): array
    {
        $sets = ['away' => [], 'home' => []];
        $teams = ['away' => JbotTeam::key($g['away']), 'home' => JbotTeam::key($g['home'])];
        if (in_array('', $teams, true) || $teams['away'] === $teams['home']) {
            return [];
        }
        // Allow extra weeks for weekly football fixtures and international breaks.
        $window = $g['sport'] === 'FTB' ? 56 : 28;
        // Never use the target day, even in a historical dry-run.
        $today = CarbonImmutable::today('Asia/Taipei');
        $latest = $g['start']->subDay()->startOfDay()->min($today);
        $earliest = $latest->subDays($window - 1);
        for ($day = $latest; $day->gte($earliest) && min(array_map('count', $sets)) < 5; $day = $day->subDay()) {
            $rows = $this->rows($g['sport'], $day->toDateString());
            if ($rows === null) {
                break;
            }
            foreach ($sets as $side => $set) {
                if (count($set) >= 5) {
                    continue;
                }
                $matches = [];
                foreach ($rows as $r) {
                    if (! is_array($r) || ($r['status'] ?? '') !== 'Final' || ($r['league'] ?? '') !== $g['league']) {
                        continue;
                    }
                    if (! is_string($r['away'] ?? null) || ! is_string($r['home'] ?? null)) {
                        continue;
                    }
                    $a = JbotTeam::key($r['away']);
                    $h = JbotTeam::key($r['home']);
                    if (! $a || ! $h || $a === $h || ! in_array($teams[$side], [$a, $h], true)) {
                        continue;
                    }
                    $p = $r['result']['away']['score'] ?? null;
                    $q = $r['result']['home']['score'] ?? null;
                    if (! ctype_digit((string) $p) || ! ctype_digit((string) $q)) {
                        continue;
                    }
                    if ($g['sport'] !== 'FTB' && (int) $p === (int) $q) {
                        continue;
                    }
                    $matches[] = $a === $teams[$side] ? [(int) $p, (int) $q, '客'] : [(int) $q, (int) $p, '主'];
                }
                if (count($matches) > 1) {
                    // Don't silently skip a doubleheader and mislabel an older game as recent.
                    break 2;
                }
                if (count($matches) === 1) {
                    $sets[$side][] = $matches[0];
                }
            }
        }
        $stats = [];
        foreach ($sets as $side => $set) {
            if (count($set) === 5) {
                $stats[$g[$side.'Short']] = $this->stats($set);
            }
        }

        return $stats;
    }

    private function stats(array $set): array
    {
        $n = count($set);
        if ($n !== 5) {
            return [];
        }
        $w = $d = $p = $q = 0;
        $v = ['主' => [0, 0, 0], '客' => [0, 0, 0]];
        foreach ($set as [$a,$b,$s]) {
            $p += $a;
            $q += $b;
            $w += ($a > $b);
            $d += ($a === $b);
            $v[$s][$a > $b ? 0 : ($a === $b ? 1 : 2)]++;
        }
        $r = ['場次' => 5, '勝' => $w, '和' => $d, '敗' => 5 - $w - $d, '場均得' => $p / 5, '場均失' => $q / 5, '平均淨分差' => ($p - $q) / 5];
        foreach ($v as $s => [$a,$b,$c]) {
            if ($a + $b + $c) {
                $r[$s.'場子集'] = ['場次' => $a + $b + $c, '勝' => $a, '和' => $b, '敗' => $c];
            }
        }

        return $r;
    }
}
