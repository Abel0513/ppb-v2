<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use App\Services\Ppb\Fixtures\FixtureIdentity;
use App\Services\Ppb\Fixtures\FixtureImport;
use App\Services\Ppb\JbotHttp;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/** Per-command memoization plus shared daily responses and verified individual Finals. */
final class JbotScoresClient
{
    private array $days = [];

    public static function sports(): array
    {
        $map = config('ppb_schedule.jbot_sport_map');

        return array_unique(array_merge(array_values($map['sports']), array_values($map['leagues'])));
    }

    public function lookup(array $game): array
    {
        if (($game['score_source'] ?? null) === 'manual_jbot') {
            return ['score' => $game['manual_score']];
        }
        $sport = $game['sport'];
        $start = CarbonImmutable::parse($game['start'], 'UTC')->tz('Asia/Taipei');
        $date = $start->toDateString();
        // Keep only a verified unique Final for this exact identity, even on a mixed live/Final day.
        $key = 'ppb:auto-judge:final:'.hash('sha256', serialize([
            $sport, $start->timestamp, $game['league'], $game['away'], $game['home'],
            $game['number'] ?? null, $game['duplicate'] ?? false,
        ]));
        if ($final = Cache::get($key)) {
            return $final;
        }
        $day = $this->day($sport, $date, shared: true);
        if (isset($day['error'])) {
            return $day + ['service_error' => true];
        }

        // /scores may omit both lottery_no and time. Never substitute the opaque id.
        $identity = app(FixtureIdentity::class);
        $matches = array_filter($day['rows'], static fn ($row) => is_array($row)
            && is_string($row['league'] ?? null) && FixtureIdentity::league($sport, $row['league']) === FixtureIdentity::league($sport, $game['league'])
            && is_string($row['away'] ?? null) && is_string($row['home'] ?? null)
            && (($row['league'] === $game['league'] && $row['away'] === $game['away'] && $row['home'] === $game['home'] && ! isset($row['time']))
                || (($time = FixtureIdentity::kickoff($row['time'] ?? null, $date))
                    && $identity->matches($game, ['start' => $time, 'sport' => $sport] + $row))));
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

        $final = $this->finalScore($row);
        if (isset($final['score'])) {
            Cache::put($key, $final, 14 * 86400);
        }

        return $final;
    }

    private function finalScore(array $row): array
    {
        if (($row['status'] ?? null) !== 'Final') {
            return ['error' => 'not Final'];
        }
        foreach (['home', 'away'] as $side) {
            $score = $row['result'][$side]['score'] ?? null;
            if (! is_int($score) || $score < 0) {
                return ['error' => 'missing or invalid final score'];
            }

        }

        return ['score' => FixtureImport::normalize($row)];
    }

    public function day(string $sport, string $date, bool $cachedOnly = false, bool $shared = true): array
    {
        if (isset($this->days[$sport][$date])) {
            return $this->days[$sport][$date];
        }
        if ($cachedOnly) {
            return ['error' => 'manual scores not prefetched'];
        }

        $failure = Cache::get($this->failureKey($sport, $date));
        if (is_array($failure) && isset($failure['error'])) {
            (new JbotHttp('ppb:auto-judge', $sport, $date))->record('cached_failure', $failure);

            return $this->days[$sport][$date] = $failure;
        }
        if (! $shared) {
            return $this->days[$sport][$date] = $this->rememberFailure($sport, $date, $this->fetch($sport, $date));
        }

        // Successful replies and typed failures have separate lifetimes; no credentials/body in failures.
        $key = 'ppb:auto-judge:scores:v1:'.$sport.':'.$date;
        try {
            return $this->days[$sport][$date] = Cache::lock($key.':lock', 180)->block(120, function () use ($key, $sport, $date) {
                $failure = Cache::get($this->failureKey($sport, $date));
                if (is_array($failure) && isset($failure['error'])) {
                    (new JbotHttp('ppb:auto-judge', $sport, $date))->record('cached_failure', $failure);

                    return $failure;
                }
                $cached = Cache::get($key);
                if (is_array($cached) && isset($cached['rows']) && is_array($cached['rows'])
                    && ($cached['rows'] !== [] || (is_int($cached['empty_retry_at'] ?? null)
                        && $cached['empty_retry_at'] > CarbonImmutable::now('UTC')->getTimestamp()))) {
                    FixtureImport::cachedFinals($sport, $date, $cached['rows']);

                    return $cached;
                }
                $day = $this->fetch($sport, $date);
                if (isset($day['error'])) {
                    return $this->rememberFailure($sport, $date, $day);
                }
                $value = $this->cacheDay($key, $date, $day);

                return $value;
            });
        } catch (LockTimeoutException) {
            return $this->days[$sport][$date] = ['error' => 'JBOT day cache busy', 'service_error' => true];
        }
    }

    /** Caller selects the eligible sport and Taipei date. Never consume quota on a cache hit. */
    public function importFinals(string $sport, string $date, bool $fetchMissing, string $source = 'ppb:csda-fixtures-backfill'): string
    {
        $key = "ppb:auto-judge:scores:v1:$sport:$date";
        $read = function () use ($key, $sport, $date) {
            $day = Cache::get($key)['rows'] ?? null;
            $history = Cache::get("ppb:substitute:history:$sport:$date");
            foreach ([$day, $history] as $rows) {
                if (is_array($rows)) {
                    FixtureImport::cachedFinals($sport, $date, $rows);
                }
            }

            return is_array($day) || is_array($history);
        };
        if ($read()) {
            return 'cached';
        }
        if (! $fetchMissing) {
            return 'absent';
        }

        return Cache::lock($key.':lock', 180)->block(120, function () use ($key, $sport, $date, $read, $source) {
            if ($read()) {
                return 'cached';
            }
            if (Cache::has($this->failureKey($sport, $date))) {
                return 'failed';
            }
            // A partial day expires after five minutes. Hourly report imports must not keep polling it.
            $today = CarbonImmutable::today('Asia/Taipei');
            $marker = $key.':csda:'.$today->toDateString();
            if (Cache::has($marker)) {
                return 'absent';
            }
            $day = (new JbotHttp($source, $sport, $date))->fetch();
            if (isset($day['http']) || in_array($day['error'] ?? null, ['JBOT timeout', 'JBOT network'], true)) {
                Cache::put($marker, true, $today->addDay());
            }
            if (isset($day['error'])) {
                $this->rememberFailure($sport, $date, $day);

                return 'failed';
            }
            $this->cacheDay($key, $date, $day);
            app(FixtureImport::class)->batch($sport, $date, $day['rows'], backfill: true);

            return 'fetched';
        });
    }

    /** Bypass the completed day cache, but share the day lock and normal quota/interval. */
    public function recheck(string $sport, string $date, CarbonImmutable $today): string
    {
        $key = "ppb:auto-judge:scores:v1:$sport:$date";

        return Cache::lock($key.':lock', 180)->block(120, function () use ($key, $sport, $date, $today) {
            $marker = $key.':reviewed:'.$today->toDateString();
            if (Cache::has($marker)) {
                return 'already checked';
            }
            $day = (new JbotHttp('ppb:jbot-recheck-finals', $sport, $date))->fetch();
            if (isset($day['http']) || isset($day['rows']) || in_array($day['error'] ?? null, ['JBOT timeout', 'JBOT network'], true)) {
                Cache::put($marker, true, $today->addDay());
            }
            if (empty($day['rows'])) {
                return 'failed';
            }
            app(FixtureImport::class)->batch($sport, $date, $day['rows']);
            $this->cacheDay($key, $date, $day);
            unset($this->days[$sport][$date]);

            return 'checked';
        });
    }

    private function cacheDay(string $key, string $date, array $day): array
    {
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

    private static function identityKey(array $identity, CarbonImmutable $recommended, ?CarbonImmutable $explicit): string
    {
        return 'ppb:auto-judge:expired:v1:'.hash('sha256', json_encode([$identity, $recommended->toIso8601String(), $explicit?->toIso8601String()]));
    }

    public static function verifiedStart(array $identity, CarbonImmutable $recommended): ?string
    {
        $key = self::identityKey($identity, $recommended, null);

        return Cache::get($key.':final')['start'] ?? null;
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
        $expiredKey = self::identityKey($identity, $recommended, $explicit);
        if (Cache::get($expiredKey) === true) {
            return ['error' => 'manual kickoff outside judging window'];
        }
        $finalKey = $expiredKey.':final';
        if ($final = Cache::get($finalKey)) {
            return CarbonImmutable::parse($final['start'], 'UTC')->betweenIncluded($now->subDays(14), $latest)
                ? $final : ['error' => 'manual kickoff outside judging window'];
        }
        $matches = [];
        for ($day = $recommended->tz('Asia/Taipei')->startOfDay(); $day->lte($latest->tz('Asia/Taipei')->startOfDay()); $day = $day->addDay()) {
            $data = $this->day($identity['sport'], $day->toDateString(), $cachedOnly, true);
            if (isset($data['error'])) {
                return $data + ['service_error' => true];
            }
            foreach ($data['rows'] as $row) {
                if (! is_array($row) || ! is_string($row['league'] ?? null)
                    || ($row['league'] !== $identity['league'] && ($identity['sport'] !== 'BSK'
                        || FixtureIdentity::league('BSK', $row['league']) !== FixtureIdentity::league('BSK', $identity['league'])))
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

        $final = $this->finalScore($row) + ['start' => $start->toDateTimeString()];
        if (! $cachedOnly && isset($final['score'])) {
            Cache::put($finalKey, $final, 14 * 86400);
        }

        return $final;
    }

    public function fetch(string $sport, string $date, bool $odds = false, bool $preview = false, bool $history = false): array
    {
        $source = $preview ? 'preview' : ($history || $odds ? 'substitute' : 'ppb:auto-judge');
        $result = (new JbotHttp($source, $sport, $date, $odds))->fetch(history: $history);
        if (! $preview && isset($result['rows'])) {
            FixtureImport::observe($sport, $date, $result['rows'], $odds);
        }

        return $result;
    }
}
