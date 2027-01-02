<?php

namespace App\Services\Ppb\Substitute;

use App\Services\Ppb\Fixtures\FixtureImport;
use App\Services\Ppb\Judging\JbotScoresClient;
use App\Services\Ppb\Schedule\JbotTeam;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class Form
{
    private array $days = [];

    public function __construct(private JbotScoresClient $client) {}

    private bool $preview = false;

    private array $events = [];

    private ?string $offline = null;

    public function preview(bool $enabled): void
    {
        $this->preview = $enabled;
    }

    public function diagnostics(): array
    {
        return $this->events;
    }

    private function rows(string $sport, string $date, bool $odds = false): ?array
    {
        $key = 'ppb:substitute:'.($odds ? 'odds' : 'history').":$sport:$date";
        $event = compact('sport', 'date') + ['endpoint' => $odds ? 'odds' : 'scores'];
        try {
            $rows = $this->days[$key] ?? Cache::get($key);
            if (is_array($rows)) {
                if (!$odds && !$this->preview && $this->offline !== 'preview' && !isset($this->days[$key])) {
                    FixtureImport::cachedFinals($sport, $date, $rows);
                    $this->days[$key] = $rows;
                }
                $this->events[] = $event + ['cache' => true, 'rows' => count($rows)];

                return $rows;
            }
            if ($this->offline !== null) {
                $this->events[] = $event + ['cache_only' => $this->offline];

                return null;
            }
            for ($attempt = 1; ; $attempt++) {
                $start = hrtime(true);
                $response = $this->client->fetch($sport, $date, $odds, $this->preview, ! $odds);
                $rows = $response['rows'] ?? null;
                unset($response['rows']);
                $this->events[] = $event + $response + ['attempt' => $attempt, 'ms' => round((hrtime(true) - $start) / 1e6), 'rows' => count($rows ?? [])];
                if ($rows !== null) {
                    if (! $odds) {
                        $this->days[$key] = $rows;
                    }
                    Cache::put($key, $rows, $odds ? 60 : ($rows ? 21600 : 300));

                    return $rows;
                }
                $transient = ($response['http'] ?? 0) >= 500 || in_array($response['error'] ?? '', ['JBOT timeout', 'JBOT network', 'invalid JBOT response', 'JBOT lock busy'], true);
                if (in_array($response['http'] ?? 0, [401, 403, 429], true) ||
                    in_array($response['error'] ?? '', ['JBOT daily cap', 'missing JBOT configuration', 'JBOT backoff'], true)) {
                    $this->offline = $response['error'];
                }
                if (! $transient || $attempt >= 2) {
                    return null;
                }
            }
        } catch (\Throwable) {
            $this->events[] = $event + ['error' => 'cache unavailable'];

            return $rows ?? null;
        }
    }

    private function canQuery(array $g): bool
    {
        return $g['start'] && $g['sport'] && $g['league'] && $g['away'] && $g['home']
            && $g['away'] !== $g['home'];
    }

    public function odds(array $g): array
    {
        $this->events = [];
        $this->offline = null;
        if (!$this->canQuery($g)) return [];
        if (! preg_match('/^[0-9]{1,10}$/D', $g['number']) || $g['number'] === '8888') {
            $this->events[] = ['odds' => 'invalid lottery number'];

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

    public function recent(array $g, bool $cacheOnly = false): array
    {
        $this->events = [];
        $this->offline = $cacheOnly ? 'preview' : null;
        if (!$this->canQuery($g)) return [];
        $gap = false;
        $previousFailure = false;
        $stop = 'window';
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
                $gap = true;
                $stop = 'history gap';
                // After consecutive failed dates, finish the window from cache.
                if ($previousFailure) {
                    $this->offline ??= 'persistent failure';
                }
                $previousFailure = true;

                continue;
            }
            $previousFailure = false;
            $finals = array_filter($rows, fn ($r) => is_array($r) && ($r['status'] ?? null) === 'Final');
            $league = array_filter($finals, fn ($r) => ($r['league'] ?? null) === $g['league']);
            $this->events[array_key_last($this->events)] += ['final' => count($finals), 'league' => count($league)];
            foreach ($sets as $side => $set) {
                if (count($set) >= 5) {
                    continue;
                }
                $matches = [];
                foreach ($league as $r) {
                    if (! is_string($r['away'] ?? null) || ! is_string($r['home'] ?? null)) {
                        continue;
                    }
                    $a = JbotTeam::key($r['away']);
                    $h = JbotTeam::key($r['home']);
                    if (! $a || ! $h || $a === $h || ! in_array($teams[$side], [$a, $h], true)) {
                        continue;
                    }
                    $this->events[array_key_last($this->events)][$side.'Matched'] = true;
                    $p = $r['result']['away']['score'] ?? null;
                    $q = $r['result']['home']['score'] ?? null;
                    if ((! is_int($p) && ! is_string($p)) || (! is_int($q) && ! is_string($q)) || ! ctype_digit((string) $p) || ! ctype_digit((string) $q)) {
                        continue;
                    }
                    if (in_array($g['sport'], ['NBA', 'BSK'], true) && (int) $p === (int) $q) {
                        continue;
                    }
                    $matches[] = $a === $teams[$side] ? [(int) $p, (int) $q, '客'] : [(int) $q, (int) $p, '主'];
                }
                $this->events[array_key_last($this->events)][$side.'Valid'] = count($matches);
                if (count($matches) > 1) {
                    // Don't silently skip a doubleheader and mislabel an older game as recent.
                    $stop = 'ambiguous';
                    break 2;
                }
                if (count($matches) === 1) {
                    $sets[$side][] = [...$matches[0], $day->toDateString(), $gap];
                }
            }
        }
        $counts = array_map('count', $sets);
        $this->events[] = ['cache_only' => $this->offline, 'stop' => min($counts) === 5 && ! $gap ? 'complete' : $stop] + $counts;
        $stats = [];
        foreach ($sets as $side => $set) {
            if ($set) {
                $stats[$g[$side.'Short']] = $this->stats($set);
            }
        }

        return $stats;
    }

    private function stats(array $set): array
    {
        $n = count($set);
        if ($n < 3 || in_array(true, array_column($set, 4), true)) {
            return ['單場紀錄' => array_map(fn ($r) => ['日期' => $r[3], '場地' => $r[2], '得' => $r[0], '失' => $r[1]], $set)];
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
        $r = ['場次' => $n, '勝' => $w, '和' => $d, '敗' => $n - $w - $d, '場均得' => round($p / $n, 1), '場均失' => round($q / $n, 1), '平均淨分差' => round(($p - $q) / $n, 1)];
        foreach ($v as $s => [$a,$b,$c]) {
            if ($a + $b + $c) {
                $r[$s.'場子集'] = ['場次' => $a + $b + $c, '勝' => $a, '和' => $b, '敗' => $c];
            }
        }

        return $r;
    }
}
