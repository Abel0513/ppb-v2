<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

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

    public function finalFor(string $sport, string $date, string $league, string $away, string $home): ?array
    {
        $this->reason = 'missing identity or sport mapping';
        if (! preg_match('/^[A-Z]{2,8}$/D', $sport) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $league === '' || $away === '' || $home === '' || $away === $home) {
            return null;
        }

        $rows = $this->days[$sport][$date] ??= $this->fetch($sport, $date);
        $matches = array_filter($rows, static fn ($row) => is_array($row) && ($row['league'] ?? null) === $league
            && ($row['away'] ?? null) === $away && ($row['home'] ?? null) === $home);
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
                throw new RuntimeException('JBOT_SCORE_FORMAT');
            }
            $result[$side] = ['score' => $score, 'box' => $row['result'][$side]['box'] ?? null];
        }

        return ['status' => 'Final', 'result' => $result];
    }

    private function fetch(string $sport, string $date): array
    {
        if (++$this->requests > $this->budget) {
            throw new RuntimeException('JBOT_RUN_BUDGET');
        }
        $token = config('ppb_schedule.jbot_token');
        if (! is_string($token) || trim($token) === '') {
            throw new RuntimeException('JBOT_TOKEN_UNAVAILABLE');
        }
        // Isolate CLI locks and counters from the live site's cache, including DB stores.
        $driver = config('cache.stores.'.config('cache.default').'.driver');
        $cache = $driver === 'array' && app()->runningUnitTests()
            ? Cache::store()
            : Cache::build(['driver' => 'file', 'path' => storage_path('framework/jbot-dry-run')]);

        return $cache->lock('ppb:jbot:quota-lock', 30)->block(20, function () use ($cache, $sport, $date, $token) {
            if ($cache->has('ppb:jbot:backoff')) {
                throw new RuntimeException('JBOT_BACKOFF');
            }
            $interval = max(5, (int) config('ppb_schedule.jbot_min_interval_seconds', 5));
            $wait = $interval + (float) $cache->get('ppb:jbot:last-call', 0) - microtime(true);
            if ($wait > 10) {
                throw new RuntimeException('JBOT_BACKOFF');
            }
            if ($wait > 0) {
                usleep((int) ceil($wait * 1000000));
            }
            $key = 'ppb:jbot:daily:'.now('Asia/Taipei')->format('Y-m-d');
            $used = (int) $cache->get($key, 0);
            $cap = min(300, (int) config('ppb_schedule.jbot_daily_call_cap', 300));
            if ($used >= $cap) {
                throw new RuntimeException('JBOT_LIMIT');
            }
            if (! $cache->put($key, $used + 1, 172800) || ! $cache->put('ppb:jbot:last-call', microtime(true), 86400)) {
                throw new RuntimeException('JBOT_QUOTA_CACHE');
            }
            try {
                $response = Http::withHeaders(['X-JBot-Token' => $token])->withoutRedirecting()->timeout(8)
                    ->get(self::URL, compact('sport', 'date'));
            } catch (Throwable) {
                throw new RuntimeException('JBOT_TRANSPORT');
            }
            if ($response->status() === 429) {
                $cache->put('ppb:jbot:backoff', true, 300);
                throw new RuntimeException('JBOT_LIMIT');
            }
            if (! $response->ok() || strlen($response->body()) > 8000000) {
                throw new RuntimeException('JBOT_HTTP');
            }
            $json = $response->json();
            $reported = data_get($json, 'user.day_used');
            if (is_numeric($reported) && $reported > $used + 1 && ! $cache->put($key, min(300, (int) $reported), 172800)) {
                throw new RuntimeException('JBOT_QUOTA_CACHE');
            }
            foreach ([$json, $json['data'] ?? null, $json['matches'] ?? null, $json['data']['matches'] ?? null] as $rows) {
                if (is_array($rows) && array_is_list($rows)) {
                    return $rows;
                }
            }
            throw new RuntimeException('JBOT_ENVELOPE');
        });
    }
}
