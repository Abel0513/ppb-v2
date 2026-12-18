<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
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

    public function fetch(string $sport, string $date, bool $odds = false, bool $preview = false, bool $history = false): array
    {
        $token = config('ppb_schedule.jbot_token');
        if (! is_string($token) || trim($token) === '') {
            return ['error' => 'missing JBOT configuration'];
        }
        // Share the odds suggester's reservation, cooldown and reconciliation lock.
        try {
            do {
                $out = Cache::lock('ppb:jbot:quota-lock', 25)->block(18, function () use ($sport, $date, $token, $odds, $preview, $history) {
                    if (Cache::has('ppb:jbot:backoff')) {
                        return ['error' => 'JBOT backoff'];
                    }
                    $now = CarbonImmutable::now('Asia/Taipei');
                    $key = 'ppb:jbot:daily:'.$now->toDateString();
                    $used = (int) Cache::get($key, 0);
                    $limit = min(300, (int) config('ppb_schedule.jbot_daily_call_cap'), (int) Cache::get($key.':limit', 300));
                    if ($preview && $used >= $limit - 50) {
                        return ['error' => 'JBOT preview reserve', 'used' => $used];
                    }
                    if ($used >= $limit) {
                        return ['error' => 'JBOT daily cap', 'used' => $used];
                    }
                    $seconds = $now->getTimestampMs() / 1000;
                    $wait = (float) Cache::get('ppb:jbot:last-call', 0) + max(8, (int) config('ppb_schedule.jbot_min_interval_seconds')) - $seconds;
                    if ($wait > 0) {
                        return ['wait' => $wait];
                    }
                    Cache::put($key, $used + 1, 172800);
                    Cache::put('ppb:jbot:last-call', $seconds, 86400);
                    $response = Http::withHeaders(['X-JBot-Token' => $token])->withoutRedirecting()->timeout($history ? 15 : 8)
                        ->get('https://api.sportsbot.tech/v2/'.($odds ? 'odds' : 'scores'), compact('sport', 'date'));
                    if ($response->status() === 429) {
                        Cache::put('ppb:jbot:backoff', true, max(300, (int) $response->header('Retry-After')));
                    }
                    $data = $response->json();
                    $reported = $data['user']['day_used'] ?? null;
                    if (is_numeric($reported)) {
                        Cache::put($key, max($used + 1, (int) ceil((float) $reported)), 172800);
                    }
                    $remoteLimit = $data['user']['day_limit'] ?? null;
                    if (is_numeric($remoteLimit) && $remoteLimit > 0) {
                        Cache::put($key.':limit', min(300, (int) $remoteLimit), 172800);
                    }
                    $meta = ['http' => $response->status(), 'used' => Cache::get($key), 'quota_reported' => is_numeric($reported)];
                    if (! $response->ok()) {
                        return $meta + ['error' => 'JBOT HTTP '.$response->status()];
                    }
                    foreach ([$data, $data['data'] ?? null, $data['data']['matches'] ?? null, $data['matches'] ?? null, $data['result'] ?? null] as $rows) {
                        if (is_array($rows) && array_is_list($rows) && count($rows) <= 5000) {
                            return $meta + ['rows' => $rows];
                        }
                    }

                    return $meta + ['error' => 'invalid JBOT response'];
                });
                if (isset($out['wait'])) {
                    Sleep::usleep((int) ceil($out['wait'] * 1000000));
                }
            } while (isset($out['wait']));

            return $out;
        } catch (ConnectionException $e) {
            return ['error' => str_contains($e->getMessage(), 'error 28') ? 'JBOT timeout' : 'JBOT network'];
        } catch (LockTimeoutException) {
            return ['error' => 'JBOT lock busy'];
        } catch (\Throwable) {
            return ['error' => 'JBOT unavailable'];
        }
    }
}
