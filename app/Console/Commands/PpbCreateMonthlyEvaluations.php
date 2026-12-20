<?php

namespace App\Console\Commands;

use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\Evaluation\EvaluationWriter;
use Illuminate\Console\Command;

final class PpbCreateMonthlyEvaluations extends Command
{
    protected $signature = 'ppb:create-monthly-evaluations {--month= : YYYY-MM, defaults to the current Taipei month}';

    protected $description = 'Create missing monthly evaluations without changing existing scores';

    public function handle(EvaluationSubjects $subjects, EvaluationWriter $writer): int
    {
        $month = $this->option('month') ?? now('Asia/Taipei')->format('Y-m');
        if (! preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $month)) {
            $this->error('Invalid --month. Expected YYYY-MM.');

            return self::INVALID;
        }

        $counts = $writer->createMonthly($subjects->all(), $month);
        $this->info("month=$month created={$counts['created']} skipped={$counts['skipped']}");

        return self::SUCCESS;
    }
}
