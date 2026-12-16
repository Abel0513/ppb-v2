<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Ppb\Judging\AgreementReport;
use App\Services\Ppb\Judging\LegacyConnection;
use App\Services\Ppb\Judging\PredictionFile;
use Illuminate\Console\Command;
use Throwable;

final class JbotJudgingReport extends Command
{
    protected $signature = 'ppb:jbot-report {--input=} {--sha256=}';

    protected $description = 'Compare the completed prediction batch to manual legacy results';

    public function handle(PredictionFile $file, LegacyConnection $connection, AgreementReport $report): int
    {
        $step = 'prediction file or SHA256';
        try {
            $batch = $file->load((string) $this->option('input'), (string) $this->option('sha256'));
            $step = 'read-only legacy comparison';
            $answers = $report->answers($connection->open(), $batch['rows']);
            $this->line("Final games={$batch['finished']}/{$batch['requested']} SHA256=".$this->option('sha256'));
            foreach ($report->lines($batch['rows'], $answers) as $line) {
                $this->line($line);
            }

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error("Comparison failed: $step");

            return self::FAILURE;
        }
    }
}
