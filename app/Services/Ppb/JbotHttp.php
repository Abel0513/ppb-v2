<?php

declare(strict_types=1);

namespace App\Services\Ppb;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{Cache, Http, Log};
use Illuminate\Support\Sleep;

final class JbotHttp
{
    public function __construct(
        private string $source,
        private string $sport,
        private string $date,
        private bool $odds = false,
    ) {}

    public function record(string $origin, array $details): void
    {
        $command = $_SERVER['argv'][1] ?? '';
        $source = app()->runningInConsole() && preg_match('/^ppb:[a-z0-9-]+$/D', $command)
            ? $command : (request()->route()?->getName() ?? $this->source);
        Log::info('ppb.jbot', [
            'source' => $source, 'origin' => $origin, 'endpoint' => $this->odds ? 'odds' : 'scores',
            'sport' => $this->sport, 'date' => $this->date,
            'http' => $details['http'] ?? null, 'retry_after' => $details['retry_after'] ?? null,
            'day_used' => $details['day_used'] ?? null, 'day_limit' => $details['day_limit'] ?? null,
            'error' => $details['error'] ?? null, 'message' => $details['message'] ?? null,
        ]);
    }

    public function fetch(bool $close = false, bool $history = false): array
    {
        $token = config('ppb_schedule.jbot_token');
        if (!is_string($token) || trim($token) === '') {
            return ['error' => 'missing JBOT configuration'];
        }
        try {
            // Keep the reservation through reconciliation. A queued caller observes the previous finish time.
            return Cache::lock('ppb:jbot:quota-lock', 45)->block(120, function () use ($token, $close, $history) {
                if (Cache::has('ppb:jbot:backoff')) {
                    $this->record('backoff', ['error' => 'JBOT backoff']);
                    return ['error' => 'JBOT backoff'];
                }
                $current = (int) Cache::get('ppb:jbot:daily:'.CarbonImmutable::now('Asia/Taipei')->toDateString(), 0);
                if ($current >= JbotPlan::DAILY_LIMIT) {
                    return ['error' => 'JBOT daily cap', 'used' => $current];
                }
                $wait = (float) Cache::get('ppb:jbot:last-call', 0) + JbotPlan::interval()
                    - CarbonImmutable::now()->getTimestampMs() / 1000;
                if ($wait > 0) {
                    Sleep::usleep((int) ceil(min($wait, JbotPlan::interval()) * 1000000));
                }
                $key = 'ppb:jbot:daily:'.CarbonImmutable::now('Asia/Taipei')->toDateString();
                $used = (int) Cache::get($key, 0);
                if ($used >= JbotPlan::DAILY_LIMIT) {
                    return ['error' => 'JBOT daily cap', 'used' => $used];
                }
                Cache::put($key, ++$used, 172800);
                $query = ['sport' => $this->sport, 'date' => $this->date];
                if ($close) {
                    $query['mode'] = 'close';
                }
                try {
                    $response = Http::withHeaders(['X-JBot-Token' => $token])->withoutRedirecting()->timeout($history ? 15 : 8)
                        ->get('https://api.sportsbot.tech/v2/'.($this->odds ? 'odds' : 'scores'), $query);
                } catch (ConnectionException $e) {
                    $failure = ['error' => str_contains($e->getMessage(), 'error 28') ? 'JBOT timeout' : 'JBOT network'];
                    $this->record('http', $failure);
                    return $failure;
                } finally {
                    Cache::put('ppb:jbot:last-call', CarbonImmutable::now()->getTimestampMs() / 1000, 86400);
                }

                $header = trim((string) $response->header('Retry-After'));
                $retry = ctype_digit($header) ? (int) $header : null;
                if ($retry === null && $header !== '') {
                    $at = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $header, new \DateTimeZone('UTC'));
                    if ($at) {
                        $retry = max(0, $at->getTimestamp() - now()->timestamp);
                    }
                }
                if ($response->status() === 429) {
                    Cache::put('ppb:jbot:backoff', true, max(300, $retry));
                }
                $json = (!$close || strlen($response->body()) <= 8000000) ? json_decode($response->body()) : null;
                $reported = self::usage($json->user->day_used ?? null);
                $limit = self::usage($json->user->day_limit ?? null);
                if ($reported !== null && (!$close || $limit !== null)) {
                    $used = max($used, $reported);
                    Cache::put($key, $used, 172800);
                }
                $meta = ['http' => $response->status(), 'used' => $used, 'quota_reported' => $reported !== null];
                $log = $meta + ['retry_after' => $retry, 'day_used' => $reported, 'day_limit' => $limit];
                if ($response->ok()) {
                    foreach (['', 'data', 'data.matches', 'matches', 'result'] as $path) {
                        $rows = $path === '' ? $json : data_get($json, $path);
                        if (is_array($rows) && count($rows) <= 5000) {
                            $this->record('http', $log);
                            return $meta + ['rows' => $path === '' ? $response->json() : $response->json($path)];
                        }
                    }
                }
                $error = $response->ok() ? 'invalid JBOT response' : 'JBOT HTTP '.$response->status();
                $message = $json->error->message ?? $json->message ?? $json->error ?? null;
                if (is_string($message)) {
                    $message = str_replace([$token, rawurlencode($token)], '[redacted]', $message);
                    $message = preg_replace('/(?:bearer|token|key|secret|authorization)\b[\s":=]+[^\s,]+/i', '[redacted]', $message);
                    $log['message'] = mb_substr(preg_replace('/\s+/u', ' ', $message), 0, 180);
                }
                $this->record('http', $log + ['error' => $error]);
                return $meta + ['error' => $error];
            });
        } catch (LockTimeoutException) {
            return ['error' => 'JBOT lock busy'];
        } catch (\Throwable) {
            $this->record('exception', ['error' => 'JBOT unavailable']);
            return ['error' => 'JBOT unavailable'];
        }
    }

    private static function usage(mixed $value): ?int
    {
        return is_numeric($value) && $value >= 0 && $value < PHP_INT_MAX ? (int) ceil((float) $value) : null;
    }
}
