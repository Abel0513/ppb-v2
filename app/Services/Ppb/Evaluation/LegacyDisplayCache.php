<?php
declare(strict_types=1);
namespace App\Services\Ppb\Evaluation;

use Illuminate\Support\Facades\Cache;

/** Only complete legacy inputs for these read-only views. Never cache V2 decisions or write inputs. */
final class LegacyDisplayCache
{
    public static function read(string $key, callable $load, int $seconds = 1800): array
    {
        if (!app()->bound('request') || !request()->isMethod('GET') || !request()->routeIs(
            'ppb.analyst-list.page', 'ppb.public.ranking', 'ppb.public.ranking.*',
            'ppb.performance.page', 'ppb.performance.rows', 'ppb.performance.summary',
            'ppb.evaluations.show', 'ppb.evaluations.months', 'ppb.evaluations.rating'
        )) {
            return $load();
        }

        $key = 'ppb:reader:display:v1:'.$key;
        $hit = Cache::get($key);
        if (is_array($hit)) return $hit;

        // Recheck after acquiring the lock. A failed reader must never publish partial pages.
        return Cache::lock($key.':lock', 120)->block(25, function () use ($key, $load, $seconds) {
            $hit = Cache::get($key);
            if (is_array($hit)) return $hit;
            $value = $load();
            // An oversized scan returns only [false, []], a hint to use complete
            // per-analyst reads. This avoids repeating 101 pages of discarded work.
            Cache::put($key, $value, $seconds);
            return $value;
        });
    }
}
