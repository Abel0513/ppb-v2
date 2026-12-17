<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

final class JbotScoresClient
{
    private const URL = 'https://api.sportsbot.tech/v2/scores';

    private array $days = [];

    private int $requests = 0;

    private int $budget = 30;

    public function setBudget(int $calls): void
    {
        $this->budget = min(300, $calls);
    }

    private string $reason = '';

    public function reason(): string
    {
        return $this->reason;
    }

    public function finalFor(string $sport, string $date, string $league, string $away, string $home, ?string $lotteryNo = null): ?array
    {
        $this->reason = 'missing identity or sport mapping';
        if (! preg_match('/^[A-Z]{2,8}$/D', $sport) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $league === '' || $away === '' || $home === '' || $away === $home) {
            return null;
        }

        $rows = $this->days[$sport][$date] ??= $this->fetch($sport, $date);
        if ($rows === []) {
            $this->reason = "no scores or unsupported sport/date ($sport $date)";

            return null;
        }
        $matches = array_filter($rows, static fn ($row) => is_array($row) && ($row['league'] ?? null) === $league
            && ($row['away'] ?? null) === $away && ($row['home'] ?? null) === $home);
        if ($lotteryNo !== null && $matches) {
            // /scores need not expose the lottery number. Do not assume an opaque id is that number.
            $matches = array_filter($matches, static fn ($row) => ! array_key_exists('lottery_no', $row)
                || ((is_int($row['lottery_no']) || is_string($row['lottery_no'])) && (string) $row['lottery_no'] === $lotteryNo));
            if (! $matches) {
                $this->reason = 'JBOT lottery_no mismatch';

                return null;
            }
        }
        if (count($matches) !== 1) {
            $this->reason = $matches ? 'ambiguous match' : 'no exact match';

            return null;
        }
        $row = reset($matches);
        if (($row['status'] ?? null) !== 'Final') {
            $this->reason = 'not Final';

            return null;
        }
        $result = [];
        foreach (['home', 'away'] as $side) {
            $score = $row['result'][$side]['score'] ?? null;
            if (! is_int($score) || $score < 0) {
                $this->reason = 'missing or invalid final score';

                return null;
            }
            $result[$side] = ['score' => $score, 'box' => $row['result'][$side]['box'] ?? null];
        }

        return ['status' => 'Final', 'result' => $result];
    }

    private function fetch(string $sport, string $date): array
    {
        $token = config('ppb_schedule.jbot_token');
        if (! is_string($token) || trim($token) === '') {
            throw new RuntimeException('JBOT_TOKEN_UNAVAILABLE');
        }
        // Isolate CLI locks and counters from the live site's cache, including DB stores.
        $driver = config('cache.stores.'.config('cache.default').'.driver');
        $cache = $driver === 'array' && app()->runningUnitTests()
            ? Cache::store()
            : Cache::build(['driver' => 'file', 'path' => storage_path('framework/jbot-dry-run')]);

        for ($attempt = 1; ; $attempt++) {
            $context = sprintf('sport=%s date=%s request=%d attempt=%d', $sport, $date, $this->requests + 1, $attempt);
            if ($this->requests >= $this->budget) {
                throw new JbotRunBudgetExceeded("JBOT_RUN_BUDGET $context max={$this->budget}");
            }
            $response = $this->request($cache, $sport, $date, $token, $context);
            if ($response->status() !== 429) {
                return $this->rows($response, $context);
            }

            $header = $response->header('Retry-After');
            $message = "JBOT_HTTP_429 $context Retry-After=".JbotDiagnostic::preview($header === '' ? '(absent)' : $header)
                .' body='.JbotDiagnostic::preview($response->body());
            if ($attempt === 3) {
                throw new RuntimeException($message);
            }
            fwrite(STDERR, $message.PHP_EOL);
        }
    }

    private function request(Repository $cache, string $sport, string $date, string $token, string $context): Response
    {
        // Recheck both the clock and the daily counter after waiting, including at Taipei midnight.
        while (true) {
            $result = $cache->lock('ppb:jbot:quota-lock', 30)->block(20, function () use ($cache, $sport, $date, $token, $context) {
                $now = now('Asia/Taipei');
                $key = 'ppb:jbot:daily:'.$now->format('Y-m-d');
                $used = (int) $cache->get($key, 0);
                $cap = min(300, (int) config('ppb_schedule.jbot_daily_call_cap', 300));
                if ($used >= $cap) {
                    throw new RuntimeException("JBOT_LOCAL_CAP $context used=$used cap=$cap sent=no Retry-After=N/A body=N/A");
                }

                $interval = max(5, (int) config('ppb_schedule.jbot_min_interval_seconds', 5));
                $earliest = max((float) $cache->get('ppb:jbot:retry-at', 0),
                    $interval + (float) $cache->get('ppb:jbot:last-call', 0));
                $time = (float) $now->format('U.u');
                if ($earliest > $time) {
                    return $earliest - $time;
                }

                if (! $cache->put($key, $used + 1, 172800) || ! $cache->put('ppb:jbot:last-call', $time, 86400)) {
                    throw new RuntimeException('JBOT_QUOTA_CACHE');
                }
                $this->requests++;
                $response = Http::withHeaders(['X-JBot-Token' => $token])->withoutRedirecting()->timeout(8)
                    ->get(self::URL, compact('sport', 'date'));
                if ($response->status() === 429) {
                    $delay = $this->retryDelay(trim($response->header('Retry-After')));
                    if (! $cache->put('ppb:jbot:retry-at', (float) now()->format('U.u') + $delay, $delay + 1)) {
                        throw new RuntimeException('JBOT_QUOTA_CACHE');
                    }
                }
                if (strlen($response->body()) <= 8000000) {
                    $reported = $response->json('user.day_used');
                    if (is_numeric($reported) && $reported > $used + 1 && ! $cache->put($key, min(300, (int) $reported), 172800)) {
                        throw new RuntimeException('JBOT_QUOTA_CACHE');
                    }
                }

                return $response;
            });
            if ($result instanceof Response) {
                return $result;
            }
            // Waiting under the 30-second lock would allow it to expire mid-retry.
            Sleep::usleep((int) ceil($result * 1000000));
        }
    }

    private function retryDelay(string $header): int
    {
        if (ctype_digit($header)) {
            return (int) $header;
        }
        $date = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $header, new \DateTimeZone('GMT'));

        return $date ? max(0, $date->getTimestamp() - now()->getTimestamp()) : 60;
    }

    private function rows(Response $response, string $context): array
    {
        if (in_array($response->status(), [204, 404, 410], true)) {
            return [];
        }
        if (strlen($response->body()) > 8000000) {
            throw new RuntimeException("JBOT_HTTP $context response exceeds 8000000 bytes");
        }
        $json = $response->json();
        if ($response->ok()) {
            foreach ([$json, $json['data'] ?? null, $json['matches'] ?? null, $json['data']['matches'] ?? null] as $rows) {
                if (is_array($rows) && array_is_list($rows)) {
                    return $rows;
                }
            }
        }
        // Only treat explicit parameter/data misses as exclusions. Never swallow auth or service errors.
        if (in_array($response->status(), [200, 400, 422], true)) {
            $message = is_array($json)
                ? implode(' ', array_filter([$json['code'] ?? null, $json['message'] ?? null, $json['error'] ?? null,
                    data_get($json, 'error.code'), data_get($json, 'error.message')], 'is_string'))
                : $response->body();
            $message = str_replace(['_', '-'], ' ', $message);
            if (preg_match('/token|credential|unauthorized|api key|quota|rate limit/i', $message)) {
                throw new RuntimeException("JBOT_API_ERROR $context status=".$response->status());
            }
            if ($response->ok() && is_array($json) && array_key_exists('data', $json) && $json['data'] === null && $message === '') {
                return [];
            }
            if (preg_match('/(?:unsupported|invalid|unknown|not supported|not found|not available).{0,32}(?:sport|league|date)|(?:sport|league|date).{0,32}(?:unsupported|invalid|unknown|not supported|not found|not available)|no (?:data|scores|games|matches|results)|查無|無資料|不支援|不支持/iu', $message)) {
                return [];
            }
        }
        throw new RuntimeException($response->ok() ? "JBOT_ENVELOPE $context" : "JBOT_HTTP $context status=".$response->status());
    }
}
