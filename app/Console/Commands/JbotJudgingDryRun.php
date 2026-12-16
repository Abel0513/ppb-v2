<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Ppb\Evaluation\LegacyReader;
use App\Services\Ppb\Judging\AgreementReport;
use Illuminate\Console\Command;

final class JbotJudgingDryRun extends Command
{
    protected $signature = 'ppb:jbot-judge {--fixture : Replay the owner-supplied 2026-12-17 sample offline} {--n=10 : Number of finished games requested}';

    protected $description = 'Replay JBOT scores offline or check legacy read access';

    public function handle(LegacyReader $reader, AgreementReport $report): int
    {
        $n = filter_var($this->option('n'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($n === false) {
            $this->error('Expected a positive integer for --n.');

            return self::INVALID;
        }

        if ($this->option('fixture')) {
            $path = base_path('tests/Fixtures/legacy/jbot-20261217.json');
            if (! is_readable($path)) {
                $this->error('Fixture unavailable.');

                return self::FAILURE;
            }
            $games = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if ($n > count($games)) {
                $this->error('Requested more games than available in fixture.');

                return self::INVALID;
            }
            foreach ($report->lines(array_slice($games, 0, $n)) as $line) {
                $this->line($line);
            }

            return self::SUCCESS;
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

        // The fixed reader excludes recommendation text. Only the offline fixture contains the supplied picks.
        $this->error('Blocked by reader recommendation restrictions.');
        $this->line('Compared 0 games. Agreement N/A.');

        return self::FAILURE;
    }
}
