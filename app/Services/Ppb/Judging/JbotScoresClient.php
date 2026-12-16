<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Optional live transport. Offline replay never resolves this client. */
final class JbotScoresClient
{
    private const URL = 'https://api.sportsbot.tech/v2/scores';

    private array $days = [];

    public function finalFor(string $sport, string $date, string $league, string $away, string $home): ?array
    {
        if (! preg_match('/^[A-Z]{2,8}$/D', $sport) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $league === '' || $away === '' || $home === '' || $away === $home) {
            return null;
        }
        $rows = $this->days[$sport][$date] ?? $this->fetch($sport, $date);
        if ($rows === []) {
            return null;
        }
        $this->days[$sport][$date] = $rows;
        $matches = array_filter($rows, static fn ($row) => is_array($row) && ($row['league'] ?? null) === $league
            && ($row['away'] ?? null) === $away && ($row['home'] ?? null) === $home);
        if (count($matches) !== 1) {
            return null;
        }
        $row = reset($matches);
        if (($row['status'] ?? null) !== 'Final' || ! is_array($row['result'] ?? null)) {
            return null;
        }

        return ['status' => 'Final', 'result' => $row['result']];
    }

    private function fetch(string $sport, string $date): array
    {
        // Never reserve quota using a DB-backed store. Share the odds client's counters.
        $store = config('cache.default');
        $driver = config("cache.stores.$store.driver");
        $token = config('ppb_schedule.jbot_token');
        if (! is_string($token) || trim($token) === '' || ($driver !== 'file' && ! ($driver === 'array' && app()->runningUnitTests()))) {
            return [];
        }
        try {
            return Cache::lock('ppb:jbot:quota-lock', 15)->get(function () use ($sport, $date, $token) {
                $key = 'ppb:jbot:daily:'.now('Asia/Taipei')->format('Y-m-d');
                $used = (int) Cache::get($key, 0);
                $cap = min(300, (int) config('ppb_schedule.jbot_daily_call_cap', 300));
                $now = microtime(true);
                if (Cache::has('ppb:jbot:backoff') || $used >= $cap ||
                    $now - (float) Cache::get('ppb:jbot:last-call', 0) < max(5, (int) config('ppb_schedule.jbot_min_interval_seconds'))) {
                    return [];
                }
                if (! Cache::put($key, $used + 1, 172800) || ! Cache::put('ppb:jbot:last-call', $now, 86400)) {
                    return [];
                }
                $response = Http::withHeaders(['X-JBot-Token' => $token])->withoutRedirecting()->timeout(8)
                    ->get(self::URL, compact('sport', 'date'));
                if (! $response->ok() || strlen($response->body()) > 8000000) {
                    return [];
                }
                $json = $response->json();
                $reported = data_get($json, 'user.day_used');
                if (is_numeric($reported) && $reported > $used + 1) {
                    Cache::put($key, min(300, (int) $reported), 172800);
                }
                foreach ([$json, $json['data'] ?? null, $json['matches'] ?? null, $json['data']['matches'] ?? null] as $rows) {
                    if (is_array($rows) && array_is_list($rows)) {
                        return $rows;
                    }
                }

                return [];
            }) ?: [];
        } catch (\Throwable) {
            // Never propagate request details or provider bodies.
            return [];
        }
    }
}
