<?php

namespace App\Services\Ppb\Fixtures;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Internal eligibility, never an assertion of an official lottery settlement. */
final class SettlementWindow
{
    public static function state(string $sport, string $original, array $score): string
    {
        if ($score['status'] === 'Cancelled' || ($score['reason'] ?? null) === '未成立') {
            return 'void';
        }
        if (! empty($score['unverified_resume']) || ($score['reason'] ?? null) === '提前結束') {
            return 'pending';
        }
        $interrupted = in_array($score['status'], ['Suspended', 'Postponed'], true);
        $resume = $score['resumed_at'] ?? null;
        if (! $interrupted && ! $resume) {
            return $score['status'] === 'Final' ? 'ready' : 'pending';
        }
        $start = CarbonImmutable::parse($original, 'UTC');
        $baseball = in_array($sport, ['MLB', 'NPB', 'CPB', 'KBO', 'BSE'], true);
        if ($baseball || $sport === 'NFL') {
            $zone = $score['venue_timezone'] ?? null;
            if (! in_array($zone, timezone_identifiers_list(), true)) {
                return 'pending';
            }
            $local = $start->tz($zone);
            $until = $baseball ? $local->endOfDay() : $local->endOfWeek(CarbonInterface::SUNDAY);
        } else {
            $until = $start->addHours(48);
        }
        $reference = $resume ? CarbonImmutable::parse($resume, 'UTC') : CarbonImmutable::now('UTC');
        if ($reference->gt($until)) {
            return 'void';
        }

        return $score['status'] === 'Final' && $resume ? 'ready' : 'pending';
    }
}
