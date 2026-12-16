<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Ppb\Evaluation\LegacyReader;
use Illuminate\Console\Command;

final class JbotJudgingDryRun extends Command
{
    protected $signature = 'ppb:jbot-judge {--n=10 : Number of finished games requested}';

    protected $description = 'Check read-only prerequisites for a JBOT judging dry run';

    public function handle(LegacyReader $reader): int
    {
        $n = filter_var($this->option('n'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($n === false) {
            $this->error('Expected a positive integer for --n.');

            return self::INVALID;
        }

        $this->line("Requested $n finished games");
        try {
            $reply = $reader->query(['operation' => 'select', 'table' => 'pay.pay_analyst_pick',
                'columns' => ['id', 'is_win'], 'filters' => [['column' => 'id', 'op' => '>', 'value' => 0]],
                'limit' => 1, 'offset' => 0]);
            if (! is_array($reply['rows'] ?? null)) {
                throw new \RuntimeException;
            }
            $this->line('Read-only result access verified.');
        } catch (\Throwable) {
            $this->error('Legacy read-only result access unavailable or unverified.');
        }
        if (blank(config('ppb_schedule.jbot_token'))) {
            $this->error('JBOT credential unavailable.');
        }

        // The fixed reader excludes recommendation text. Closing odds do not prove finality.
        $this->error('Blocked by reader recommendation restrictions and unverified JBOT results contract.');
        $this->line('Compared 0 games. Agreement N/A.');

        return self::FAILURE;
    }
}
