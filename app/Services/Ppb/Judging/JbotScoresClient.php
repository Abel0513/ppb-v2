<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** One instance per command. Cache failures too, but never reuse last hour's scores. */
final class JbotScoresClient
{
    private array $days = [];

    public function lookup(array $game): array
    {
        $sport = $game['sport'];
        $start = CarbonImmutable::parse($game['start'], 'UTC')->tz('Asia/Taipei');
        $date = $start->toDateString();
        $day = $this->days[$sport][$date] ??= $this->fetch($sport, $date);
        if (isset($day['error'])) {
            return $day;
        }

        // /scores may omit both lottery_no and time. Never substitute the opaque id.
        $matches = array_filter($day['rows'], static fn ($row) => is_array($row)
            && ($row['league'] ?? null) === $game['league']
            && ($row['away'] ?? null) === $game['away']
            && ($row['home'] ?? null) === $game['home']
            && (! array_key_exists('lottery_no', $row)
                || ((is_int($row['lottery_no']) || is_string($row['lottery_no']))
                    && (string) $row['lottery_no'] === $game['number'])));
        if (count($matches) !== 1) {
            return ['error' => $matches ? 'ambiguous match' : 'no exact match'];
        }
        $row = reset($matches);
        if (($row['status'] ?? null) !== 'Final') {
            return ['error' => 'not Final'];
        }
        $result = [];
        foreach (['home', 'away'] as $side) {
            $score = $row['result'][$side]['score'] ?? null;
            if (! is_int($score) || $score < 0) {
                return ['error' => 'missing or invalid final score'];
            }
            $result[$side] = ['score' => $score, 'box' => $row['result'][$side]['box'] ?? null];
        }

        return ['score' => ['status' => 'Final', 'result' => $result]];
    }

    public function fetch(string $sport, string $date, bool $odds = false): array
    {
        $token = config('ppb_schedule.jbot_token');
        if (! is_string($token) || trim($token) === '') {
            return ['error' => 'missing JBOT configuration'];
        }
        // Share the odds suggester's reservation, cooldown and reconciliation lock.
        try {
            do {
                $out = Cache::lock('ppb:jbot:quota-lock', 15)->block(10, function () use ($sport, $date, $token, $odds) {
                    if (Cache::has('ppb:jbot:backoff')) {
                        return ['error' => 'JBOT backoff'];
                    }
                    $now = CarbonImmutable::now('Asia/Taipei');
                    $key = 'ppb:jbot:daily:'.$now->toDateString();
                    $used = (int) Cache::get($key, 0);
                    if ($used >= min(300, (int) config('ppb_schedule.jbot_daily_call_cap'))) {
                        return ['error' => 'JBOT daily cap'];
                    }
                    $seconds = $now->getTimestampMs() / 1000;
                    $wait = (float) Cache::get('ppb:jbot:last-call', 0) + max(8, (int) config('ppb_schedule.jbot_min_interval_seconds')) - $seconds;
                    if ($wait > 0) {
                        return ['wait' => $wait];
                    }
                    Cache::put($key, $used + 1, 172800);
                    Cache::put('ppb:jbot:last-call', $seconds, 86400);
                    $response = Http::withHeaders(['X-JBot-Token' => $token])->withoutRedirecting()->timeout(8)
                        ->get('https://api.sportsbot.tech/v2/'.($odds ? 'odds' : 'scores'), compact('sport', 'date'));
                    if ($response->status() === 429) {
                        Cache::put('ppb:jbot:backoff', true, 300);
                    }
                    $data = $response->json();
                    $reported = $data['user']['day_used'] ?? null;
                    if (is_numeric($reported)) {
                        Cache::put($key, max($used + 1, (int) ceil((float) $reported)), 172800);
                    }
                    if (! $response->ok()) {
                        return ['error' => 'JBOT HTTP '.$response->status()];
                    }
                    foreach ([$data, $data['data'] ?? null, $data['data']['matches'] ?? null, $data['matches'] ?? null, $data['result'] ?? null] as $rows) {
                        if (is_array($rows) && array_is_list($rows) && count($rows) <= 5000) {
                            return ['rows' => $rows];
                        }
                    }

                    return ['error' => 'invalid JBOT response'];
                });
                if (isset($out['wait'])) {
                    Sleep::usleep((int) ceil($out['wait'] * 1000000));
                }
            } while (isset($out['wait']));

            return $out;
        } catch (\Throwable) {
            return ['error' => 'JBOT unavailable'];
        }
    }
}
