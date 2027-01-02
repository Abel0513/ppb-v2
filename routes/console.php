<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (filled(config('ppb_csda.report_url')) && filled(config('ppb_csda.report_token'))) {
    Illuminate\Support\Facades\Schedule::command('ppb:csda-fixtures')->hourlyAt(17)->withoutOverlapping();
}

if (config('ppb_csda.recheck_days') > 0) {
    Illuminate\Support\Facades\Schedule::command('ppb:jbot-recheck-finals')
        ->timezone('Asia/Taipei')->dailyAt('06:37')->withoutOverlapping();
}
