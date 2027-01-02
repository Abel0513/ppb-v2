<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

class BtCronTest extends TestCase
{
    public function test_bt_commands_are_available_but_never_scheduled_by_laravel(): void
    {
        $commands = Artisan::all();
        foreach (['line-expire-processing', 'sync-official-schedule', 'expert-window-publish', 'record-late', 'auto-judge', 'create-monthly-evaluations', 'sync-analyst-ranking', 'csda-fixtures', 'jbot-recheck-finals', 'csda-fixtures-backfill'] as $name) {
            $command = 'ppb:'.$name;
            self::assertArrayHasKey($command, $commands);
            foreach (Schedule::events() as $event) {
                self::assertStringNotContainsString($command, (string) $event->command);
            }
        }
    }
}
