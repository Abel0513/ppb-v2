<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Full-match corners only. A new instance is used for each auto-judge run. */
final class EspnCornerScores
{
    private const LEAGUES = ['英格蘭超級聯賽' => 'eng.1', '英超' => 'eng.1'];

    // Chinese names from database/data/legacy-import-20261126/fixtures.json.
    private const TEAMS = [
        'eng.1' => [
            '伊普斯維奇' => ['Ipswich Town', 'Ipswich'],
            '伯恩茅斯' => ['AFC Bournemouth', 'Bournemouth'],
            '兵工廠' => ['Arsenal'],
            '切爾西' => ['Chelsea'],
            '利物浦' => ['Liverpool'],
            '富勒姆' => ['Fulham'],
            '布倫特福德' => ['Brentford'],
            '布萊頓' => ['Brighton & Hove Albion', 'Brighton and Hove Albion', 'Brighton'],
            '托特納姆熱刺' => ['Tottenham Hotspur', 'Tottenham'],
            '曼城' => ['Manchester City'],
            '曼聯' => ['Manchester United'],
            '桑德蘭' => ['Sunderland'],
            '水晶宮' => ['Crystal Palace'],
            '科芬特里城' => ['Coventry City', 'Coventry'],
            '紐卡索聯' => ['Newcastle United', 'Newcastle'],
            '艾佛頓' => ['Everton'],
            '諾丁漢森林' => ['Nottingham Forest'],
            '赫爾城' => ['Hull City', 'Hull'],
            '里茲聯' => ['Leeds United', 'Leeds'],
            '阿斯頓維拉' => ['Aston Villa'],
        ],
    ];

    private array $days = [];

    private function day(string $league, string $date): ?array
    {
        $key = $league.':'.$date;
        if (! array_key_exists($key, $this->days)) {
            $this->days[$key] = null;
            try {
                $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(10)
                    ->get("https://site.api.espn.com/apis/site/v2/sports/soccer/$league/scoreboard", ['dates' => $date]);
                $events = $response->ok() ? $response->json('events') : null;
                if (is_array($events) && array_is_list($events)) {
                    $this->days[$key] = $events;
                }
            } catch (ConnectionException) {
                return null;
            }
        }

        return $this->days[$key];
    }

    public function judge(array $game, array $pick): array
    {
        $skip = static fn (string $reason) => ['state' => null, 'reason' => $reason];
        $league = self::LEAGUES[trim($game['league'])] ?? null;
        if (! $league) {
            return $skip('ESPN 角球聯盟未對照');
        }
        if (! $game['fixture'] || ! $game['start']) {
            return $skip('ESPN 角球缺少本機賽程');
        }
        $teams = self::TEAMS[$league];
        $away = $teams[trim($game['away'])] ?? null;
        $home = $teams[trim($game['home'])] ?? null;
        if (! $away || ! $home || $away === $home) {
            return $skip('ESPN 角球隊名未對照');
        }
        $start = CarbonImmutable::parse($game['start'], 'UTC');
        $events = $this->day($league, $start->format('Ymd'));
        if ($events === null) {
            return $skip('ESPN 角球清單讀取失敗');
        }
        $kickoffs = [$start->format('Y-m-d\TH:i:s\Z')];
        if ($start->second === 0) {
            $kickoffs[] = $start->format('Y-m-d\TH:i\Z');
        }
        $matches = [];
        foreach ($events as $event) {
            $competition = $event['competitions'][0] ?? null;
            $date = $event['date'] ?? $competition['date'] ?? null;
            if (! in_array($date, $kickoffs, true) || ! in_array($competition['date'] ?? $date, $kickoffs, true)) {
                continue;
            }
            $rows = $competition['competitors'] ?? [];
            if (! is_array($rows) || count($rows) !== 2) {
                continue;
            }
            $sides = [];
            foreach ($rows as $row) {
                $side = $row['homeAway'] ?? null;
                if (in_array($side, ['home', 'away'], true)) {
                    $sides[$side] = $row;
                }
            }
            if (in_array($sides['away']['team']['displayName'] ?? null, $away, true)
                && in_array($sides['home']['team']['displayName'] ?? null, $home, true)) {
                $matches[] = [$event, $competition, $sides];
            }
        }
        if (count($matches) !== 1) {
            return $skip($matches ? 'ESPN 角球賽事比對多筆' : 'ESPN 角球無相符賽事');
        }
        [$event, $competition, $sides] = $matches[0];
        $status = $event['status']['type'] ?? $competition['status']['type'] ?? [];
        foreach ([$status, $competition['status']['type'] ?? $status] as $type) {
            if (($type['name'] ?? null) !== 'STATUS_FULL_TIME' || ($type['completed'] ?? true) !== true) {
                return $skip('ESPN 角球尚未完賽');
            }
        }
        $corners = [];
        foreach ($sides as $side => $row) {
            $stats = $row['statistics'] ?? null;
            $won = is_array($stats) ? array_values(array_filter($stats, fn ($stat) => ($stat['name'] ?? null) === 'wonCorners')) : [];
            $value = $won[0]['displayValue'] ?? $won[0]['value'] ?? null;
            if (count($won) !== 1 || (! is_int($value) && ! is_string($value)) || ! preg_match('/^\d{1,3}$/D', (string) $value)) {
                return $skip('ESPN 角球缺少或無法確認 wonCorners');
            }
            $corners[$side] = (int) $value;
        }
        $decision = (new ScoreComparison)->compare(3, $pick['choice'], $pick['line'], $corners['home'], $corners['away']);
        $decision['reason'] = 'ESPN 總角球 '.array_sum($corners).'，'.($decision['state'] === null ? '與盤口相同，留待人工判定' : $decision['reason']);

        $decision['corners'] = $corners;

        return $decision;
    }
}
