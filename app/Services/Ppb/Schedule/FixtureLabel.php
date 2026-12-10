<?php

namespace App\Services\Ppb\Schedule;

use Carbon\CarbonImmutable;

final class FixtureLabel
{
    public static function format(object $fixture): string
    {
        $time = $fixture->starts_at ? CarbonImmutable::parse($fixture->starts_at, 'UTC')->tz('Asia/Taipei')->format('m/d H:i') : '時間未定';

        return $time.'｜'.$fixture->league.' '.$fixture->away_team.'@'.$fixture->home_team;
    }
}
