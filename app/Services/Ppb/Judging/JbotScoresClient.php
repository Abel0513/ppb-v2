<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use App\Services\Ppb\JbotPlan;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** Per-command memoization plus bounded, shared historical-day cache for manual discovery. */
final class JbotScoresClient
{
    private array $days = [];

    public function lookup(array $game): array
    {
        if (($game['score_source'] ?? null) === 'manual_jbot') {
            return ['score' => $game['manual_score']];
        }
        $sport = $game['sport'];
        $start = CarbonImmutable::parse($game['start'], 'UTC')->tz('Asia/Taipei');
        $date = $start->toDateString();
        $day = $this->day($sport, $date);
        if (isset($day['error'])) {
            return $day + ['service_error' => true];
        }

        // /scores may omit both lottery_no and time. Never substitute the opaque id.
        $matches = array_filter($day['rows'], static fn ($row) => is_array($row)
            && ($row['league'] ?? null) === $game['league']
            && ($row['away'] ?? null) === $game['away']
            && ($row['home'] ?? null) === $game['home']);
        $requireNumber = count($matches) > 1 || ($game['duplicate'] ?? false);
        $matches = array_filter($matches, static function ($row) use ($game, $requireNumber) {
            if (! array_key_exists('lottery_no', $row)) {
                return ! $requireNumber;
            }

            return (is_int($row['lottery_no']) || is_string($row['lottery_no']))
                && (string) $row['lottery_no'] !== '' && (string) $row['lottery_no'] === $game['number'];
        });
        if (count($matches) !== 1) {
            return ['error' => $matches ? 'ambiguous match' : 'no exact match'];
        }
        $row = reset($matches);

        return $this->finalScore($row);
    }

    private function finalScore(array $row): array
    {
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

    public function day(string $sport, string $date, bool $cachedOnly = false, bool $shared = false): array
    {
        if (isset($this->days[$sport][$date])) {
            return $this->days[$sport][$date];
        }
        if ($cachedOnly) {
            return ['error' => 'manual scores not prefetched'];
        }

        $failure = Cache::get($this->failureKey($sport, $date));
        if (is_array($failure) && isset($failure['error'])) {
            return $this->days[$sport][$date] = $failure;
        }
        if (! $shared) {
            return $this->days[$sport][$date] = $this->rememberFailure($sport, $date, $this->fetch($sport, $date));
        }

        // Successful replies and typed failures have separate lifetimes; no credentials/body in failures.
        $key = 'ppb:auto-judge:scores:v1:'.$sport.':'.$date;
        try {
            return $this->days[$sport][$date] = Cache::lock($key.':lock', 120)->block(18, function () use ($key, $sport, $date) {
                $failure = Cache::get($this->failureKey($sport, $date));
                if (is_array($failure) && isset($failure['error'])) {
                    return $failure;
                }
                $cached = Cache::get($key);
                if (is_array($cached) && isset($cached['rows']) && is_array($cached['rows'])
                    && ($cached['rows'] !== [] || (is_int($cached['empty_retry_at'] ?? null)
                        && $cached['empty_retry_at'] > CarbonImmutable::now('UTC')->getTimestamp()))) {
                    return $cached;
                }
                $day = $this->fetch($sport, $date);
                if (isset($day['error'])) {
                    return $this->rememberFailure($sport, $date, $day);
                }
                // Empty success is not evidence of a completed day: JBOT completeness is not established.
                $closed = $day['rows'] !== [] && CarbonImmutable::parse($date, 'Asia/Taipei')->addDay()->addHours(4)->lte(CarbonImmutable::now('UTC'));
                foreach ($day['rows'] as $row) {
                    if (! is_array($row) || isset($this->finalScore($row)['error'])) {
                        $closed = false;
                        break;
                    }
                }
                $value = ['rows' => $day['rows']];
                if ($day['rows'] === []) {
                    // Also reject old 30-day empty entries without a bounded retry timestamp.
                    $value['empty_retry_at'] = CarbonImmutable::now('UTC')->addSeconds(300)->getTimestamp();
                }
                Cache::put($key, $value, $closed ? 30 * 86400 : 300);

                return $value;
            });
        } catch (LockTimeoutException) {
            return $this->days[$sport][$date] = ['error' => 'JBOT day cache busy', 'service_error' => true];
        }
    }

    private function failureKey(string $sport, string $date): string
    {
        return 'ppb:auto-judge:score-failure:v1:'.$sport.':'.$date;
    }

    private function rememberFailure(string $sport, string $date, array $day): array
    {
        // Only failures from an actual paid HTTP attempt; configuration/quota/lock/backoff do not qualify.
        if (isset($day['error']) && (isset($day['http']) || in_array($day['error'], ['JBOT timeout', 'JBOT network'], true))) {
            $failure = ['error' => $day['error'], 'service_error' => true];
            Cache::put($this->failureKey($sport, $date), $failure, CarbonImmutable::now('Asia/Taipei')->addDay()->startOfDay());

            return $failure;
        }

        return $day;
    }

    public static function historyGapReason(CarbonImmutable $recommended): ?string
    {
        // This is an admission refusal, NOT an inferred kickoff date or a partial-history uniqueness claim.
        // Older recommendations need unqueried pre-window history to prove uniqueness; do not spend quota guessing it.
        return $recommended->utc()->lt(CarbonImmutable::now('UTC')->subDays(14))
            ? 'manual history uniqueness unproven before judging window' : null;
    }

    /** Query every Taipei day after recommendation through the last eligible kickoff.
     * No per-run request cap: only fetch()'s shared paid-plan controls apply. */
    public function manual(array $identity, CarbonImmutable $recommended, ?CarbonImmutable $explicit, bool $cachedOnly = false): array
    {
        if ($reason = self::historyGapReason($recommended)) {
            return ['error' => $reason];
        }
        $now = CarbonImmutable::now('UTC');
        $latest = $now->subHours(4);
        if (($explicit && ! $explicit->utc()->betweenIncluded($now->subDays(14), $latest)) || $recommended->gte($latest)) {
            return ['error' => 'manual kickoff outside judging window'];
        }
        $expiredKey = 'ppb:auto-judge:expired:v1:'.hash('sha256', json_encode([$identity, $recommended->toIso8601String(), $explicit?->toIso8601String()]));
        if (Cache::get($expiredKey) === true) {
            return ['error' => 'manual kickoff outside judging window'];
        }
        $matches = [];
        for ($day = $recommended->tz('Asia/Taipei')->startOfDay(); $day->lte($latest->tz('Asia/Taipei')->startOfDay()); $day = $day->addDay()) {
            $data = $this->day($identity['sport'], $day->toDateString(), $cachedOnly, true);
            if (isset($data['error'])) {
                return $data + ['service_error' => true];
            }
            foreach ($data['rows'] as $row) {
                if (! is_array($row) || ($row['league'] ?? null) !== $identity['league']
                    || ($row['away'] ?? null) !== $identity['away'] || ($row['home'] ?? null) !== $identity['home']) {
                    continue;
                }
                $raw = $row['time'] ?? null;
                if (! is_string($raw) || strlen($raw) > 80 || ! preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}[T ][0-9]{2}:[0-9]{2}(?::[0-9]{2}(?:\.[0-9]{1,6})?)?(?:Z|[+-][0-9]{2}:[0-9]{2})?$/D', $raw)) {
                    return ['error' => 'manual match missing kickoff'];
                }
                $parts = date_parse($raw);
                if (! $parts['year'] || ! $parts['month'] || ! $parts['day'] || $parts['warning_count'] || $parts['error_count']) {
                    return ['error' => 'manual match invalid kickoff'];
                }
                try {
                    $start = CarbonImmutable::parse($raw, 'Asia/Taipei')->utc();
                } catch (\Throwable) {
                    return ['error' => 'manual match invalid kickoff'];
                }
                if ($start->lte($recommended) || $start->gt($latest)) {
                    continue;
                }
                // A single pre-window identity already proves there cannot be exactly one
                // in-window identity over the full range: zero valid, or at least two total.
                // This only rejects; it never turns an incomplete scan into a unique match.
                if ($start->lt($now->subDays(14))) {
                    // A verified Final identity suffices to reject even if the day's other games are live.
                    if (! $cachedOnly && ! isset($this->finalScore($row)['error'])) {
                        Cache::put($expiredKey, true, 30 * 86400);
                    }

                    return ['error' => 'manual kickoff outside judging window'];
                }
                $matches[] = ['row' => $row, 'start' => $start];
                if (count($matches) > 1) {
                    return ['error' => 'ambiguous manual score match'];
                }
            }
        }
        if (! $matches) {
            return ['error' => 'no exact manual score match'];
        }
        ['row' => $row, 'start' => $start] = $matches[0];
        if (! $start->betweenIncluded($now->subDays(14), $latest)) {
            return ['error' => 'manual kickoff outside judging window'];
        }
        if ($explicit && ! $explicit->utc()->equalTo($start)) {
            return ['error' => 'manual kickoff conflicts with explicit start'];
        }

        return $this->finalScore($row) + ['start' => $start->toDateTimeString()];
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
                $out = Cache::lock('ppb:jbot:quota-lock', 25)->block(18, function () use ($sport, $date, $token, $odds, $history) {
                    if (Cache::has('ppb:jbot:backoff')) {
                        return ['error' => 'JBOT backoff'];
                    }
                    $now = CarbonImmutable::now('Asia/Taipei');
                    $key = 'ppb:jbot:daily:'.$now->toDateString();
                    $used = (int) Cache::get($key, 0);
                    if ($used >= JbotPlan::DAILY_LIMIT) {
                        return ['error' => 'JBOT daily cap', 'used' => $used];
                    }
                    $seconds = $now->getTimestampMs() / 1000;
                    $wait = (float) Cache::get('ppb:jbot:last-call', 0) + JbotPlan::interval() - $seconds;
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
