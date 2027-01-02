<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use App\Models\PpbGame;
use App\Services\Ppb\LegacyUnsettledCount;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class EspnNflScores
{
    private const TOO_EARLY = 'NFL 開賽未滿 5 小時';

    private const URL = 'https://site.api.espn.com/apis/site/v2/sports/football/nfl/scoreboard';

    private const TEAMS = [
        '亞利桑那紅雀' => 'Arizona Cardinals', '亞特蘭大獵鷹' => 'Atlanta Falcons',
        '巴爾的摩烏鴉' => 'Baltimore Ravens', '水牛城比爾' => 'Buffalo Bills',
        '卡羅萊納黑豹' => 'Carolina Panthers', '芝加哥熊' => 'Chicago Bears',
        '辛辛那提孟加拉虎' => 'Cincinnati Bengals', '克里夫蘭布朗' => 'Cleveland Browns',
        '達拉斯牛仔' => 'Dallas Cowboys', '丹佛野馬' => 'Denver Broncos',
        '底特律獅' => 'Detroit Lions', '綠灣包裝工' => 'Green Bay Packers',
        '休士頓德州人' => 'Houston Texans', '印第安納波利斯小馬' => 'Indianapolis Colts',
        '傑克森維爾美洲虎' => 'Jacksonville Jaguars', '堪薩斯酋長' => 'Kansas City Chiefs',
        '堪薩斯城酋長' => 'Kansas City Chiefs', '拉斯維加斯突襲者' => 'Las Vegas Raiders',
        '洛杉磯閃電' => 'Los Angeles Chargers', '洛杉磯公羊' => 'Los Angeles Rams',
        '邁阿密海豚' => 'Miami Dolphins', '明尼蘇達維京人' => 'Minnesota Vikings',
        '新英格蘭愛國者' => 'New England Patriots', '紐奧良聖徒' => 'New Orleans Saints',
        '紐約巨人' => 'New York Giants', '紐約噴射機' => 'New York Jets',
        '費城老鷹' => 'Philadelphia Eagles', '匹茲堡鋼人' => 'Pittsburgh Steelers',
        '舊金山四九人' => 'San Francisco 49ers', '舊金山49人' => 'San Francisco 49ers',
        '西雅圖海鷹' => 'Seattle Seahawks', '坦帕灣海盜' => 'Tampa Bay Buccaneers',
        '田納西泰坦' => 'Tennessee Titans', '華盛頓指揮官' => 'Washington Commanders',
    ];

    private array $days = [];

    public static function supports(string $league): bool
    {
        return str_contains($league, '國家美式足球聯盟') || stripos($league, 'NFL') !== false;
    }

    private function day(string $date, bool $cachedOnly): array
    {
        if (isset($this->days[$date])) {
            return $this->days[$date];
        }
        $error = ['error' => 'ESPN NFL scoreboard unavailable', 'service_error' => true];
        if ($cachedOnly) {
            return $error;
        }
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(10)
                ->get(self::URL, ['dates' => $date]);
            $events = $response->ok() ? $response->json('events') : null;
        } catch (ConnectionException) {
            return $this->days[$date] = $error;
        }

        return $this->days[$date] = is_array($events) && array_is_list($events) ? ['events' => $events] : $error;
    }

    /** A local fixture fixes the instant. Otherwise search the previous 14 days of kickoffs. */
    public function lookup(array $identity, ?CarbonImmutable $kickoff, bool $cachedOnly = false): array
    {
        $away = self::TEAMS[trim($identity['away'])] ?? null;
        $home = self::TEAMS[trim($identity['home'])] ?? null;
        if (! $away || ! $home || $away === $home) {
            return ['error' => 'ESPN NFL missing identity'];
        }
        $now = CarbonImmutable::now('UTC');
        $cutoff = $now->subHours(5);
        if ($kickoff && $kickoff->gt($cutoff)) {
            return ['error' => self::TOO_EARLY];
        }
        $matches = [];
        // NFL scoreboards are indexed by US calendar date, not the Taipei recommendation day.
        $zone = 'America/New_York';
        $last = ($kickoff ?? $now)->tz($zone)->startOfDay();
        for ($day = ($kickoff ?? $now->subDays(14))->tz($zone)->startOfDay(); $day->lte($last); $day = $day->addDay()) {
            $data = $this->day($day->format('Ymd'), $cachedOnly);
            if (isset($data['error'])) {
                return $data;
            }
            foreach ($data['events'] as $event) {
                $row = $this->candidate($event, $away, $home, $kickoff, $now);
                if ($row === null) {
                    continue;
                }
                if (isset($row['error'])) {
                    return $row;
                }
                $id = $row['event_id'];
                // Overlapping scoreboards may repeat an event. Conflicting copies cannot prove a result.
                if ($matches && ($matches[$id] ?? null) !== $row) {
                    return ['error' => 'ESPN NFL ambiguous match'];
                }
                $matches[$id] = $row;
            }
        }
        if (! $matches) {
            return ['error' => 'ESPN NFL no exact match'];
        }
        $match = reset($matches);
        // With no local kickoff, check the window only after establishing a unique event.
        if (! $kickoff && CarbonImmutable::parse($match['start'], 'UTC')->gt($cutoff)) {
            return ['error' => self::TOO_EARLY, 'start' => $match['start']];
        }
        foreach ([$match['status'], $match['competition_status']] as $status) {
            if (($status['name'] ?? null) !== 'STATUS_FINAL' || ($status['completed'] ?? true) !== true) {
                return ['error' => 'ESPN NFL not final', 'start' => $match['start']];
            }
        }
        $score = ['status' => 'Final'];
        foreach (['away', 'home'] as $side) {
            $value = $match[$side];
            if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^[0-9]{1,3}$/D', (string) $value)) {
                return ['error' => 'ESPN NFL incomplete score'];
            }
            $score['result'][$side] = ['score' => (int) $value];
            $lines = $match[$side.'_lines'];
            if (is_array($lines) && $lines && array_is_list($lines)) {
                $points = array_column($lines, 'value');
                if (count($points) === count($lines) && ! array_filter($points, fn ($n) => ! is_numeric($n) || $n < 0 || (int) $n != $n)) {
                    $score['result'][$side]['box'] = array_map('intval', $points);
                }
            }
            if ($match['period'] > 4) {
                $score['overtime'] = true;
            }
        }

        return ['start' => $match['start'], 'event_id' => $match['event_id'], 'score' => $score];
    }

    private static function kickoffKey(PpbGame $game): string
    {
        return 'ppb:nfl:kickoff:'.$game->id.':'.hash('sha256', serialize($game->only([
            'league', 'away_team', 'home_team', 'matchup_text', 'recommended_at', 'fixture_id',
        ])));
    }

    public static function rememberKickoff(PpbGame $game, string $utc): void
    {
        $key = self::kickoffKey($game);
        if (Cache::get($key) !== $utc) {
            Cache::put($key, $utc, now()->addDays(30));
            LegacyUnsettledCount::forgetToday();
        }
    }

    public static function knownKickoff(PpbGame $game): ?CarbonImmutable
    {
        $utc = Cache::get(self::kickoffKey($game));

        return $utc ? CarbonImmutable::parse($utc, 'UTC')->tz('Asia/Taipei') : null;
    }

    private function candidate(mixed $event, string $away, string $home, ?CarbonImmutable $kickoff, CarbonImmutable $now): ?array
    {
        $competition = $event['competitions'][0] ?? [];
        $teams = $competition['competitors'] ?? null;
        if (! is_array($teams) || count($teams) !== 2 || count($event['competitions']) !== 1) {
            return ['error' => 'ESPN NFL invalid competition'];
        }
        $sides = [];
        foreach ($teams as $team) {
            $side = $team['homeAway'] ?? null;
            if (! in_array($side, ['away', 'home'], true) || isset($sides[$side]) || ! is_string($team['team']['displayName'] ?? null)) {
                return ['error' => 'ESPN NFL invalid competitors'];
            }
            $sides[$side] = $team;
        }
        if ($sides['away']['team']['displayName'] !== $away || $sides['home']['team']['displayName'] !== $home) {
            return null;
        }
        $date = $event['date'] ?? $competition['date'] ?? null;
        $id = $event['id'] ?? null;
        if (! is_string($date) || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(?::\d\d)?Z$/D', $date)
            || date_parse($date)['warning_count'] || date_parse($date)['error_count']
            || (! is_string($id) && ! is_int($id)) || ! ctype_digit((string) $id)) {
            return ['error' => 'ESPN NFL invalid event identity'];
        }
        $start = CarbonImmutable::parse($date)->utc();
        if (isset($competition['date']) && $competition['date'] !== $date) {
            return ['error' => 'ESPN NFL conflicting kickoff'];
        }
        if (($kickoff && ! $kickoff->equalTo($start))
            || ! $start->betweenIncluded($now->subDays(14), $now)) {
            return null;
        }
        $status = $event['status']['type'] ?? $competition['status']['type'] ?? [];

        return ['start' => $start->toDateTimeString(), 'event_id' => (string) $id,
            'status' => $status, 'competition_status' => $competition['status']['type'] ?? $status,
            'period' => $event['status']['period'] ?? $competition['status']['period'] ?? 0,
            'away_lines' => $sides['away']['linescores'] ?? [], 'home_lines' => $sides['home']['linescores'] ?? [],
            'away' => $sides['away']['score'] ?? null, 'home' => $sides['home']['score'] ?? null];
    }
}
