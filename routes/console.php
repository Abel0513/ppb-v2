<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Application scheduler registration only; no host Cron/service is installed or changed.
\Illuminate\Support\Facades\Schedule::command('ppb:line-expire-processing')->everyFiveMinutes()->withoutOverlapping()
    ->when(fn () => (bool) config('ppb_line.enabled'));

\Illuminate\Support\Facades\Schedule::command('ppb:sync-official-schedule')->everyTenMinutes()->withoutOverlapping()
    ->when(fn () => (bool) config('ppb_schedule.sync_enabled'));

// D21 / TSK:44-65,319-339; BT cron: 11:00 and 16:00 Taipei. Publisher gates are unchanged.
foreach (['11:00','16:00'] as $time) {
    \Illuminate\Support\Facades\Schedule::command('ppb:expert-window-publish')->dailyAt($time)
        ->timezone('Asia/Taipei')->withoutOverlapping();
}
// D22: ppb:record-late is deliberately NOT scheduled pending owner timezone verification.
