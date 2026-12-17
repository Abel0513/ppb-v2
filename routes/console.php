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
// D22 verified BT cron id=7/id=11; TSK:117-133. Same opt-in gate as line-expire-processing.
foreach (['11:15','16:15'] as $time) {
    \Illuminate\Support\Facades\Schedule::command('ppb:record-late')->dailyAt($time)
        ->timezone('Asia/Taipei')->withoutOverlapping()->when(fn () => (bool) config('ppb_line.enabled'));
}

\Illuminate\Support\Facades\Schedule::command('ppb:auto-judge')->hourly()
    ->when(fn () => config('ppb_schedule.auto_judge_enabled') === true)
    ->withoutOverlapping()->runInBackground();
