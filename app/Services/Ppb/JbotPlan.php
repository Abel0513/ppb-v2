<?php

namespace App\Services\Ppb;

final class JbotPlan
{
    public const DAILY_LIMIT = 300;

    public static function interval(): int
    {
        return max(8, min(9, (int) config('ppb_schedule.jbot_min_interval_seconds', 8)));
    }
}
