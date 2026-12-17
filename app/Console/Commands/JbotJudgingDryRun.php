<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Ppb\Judging\JbotDiagnostic;
use App\Services\Ppb\Judging\LegacyConnection;
use App\Services\Ppb\Judging\LegacyRecommendations;
use App\Services\Ppb\Judging\PredictionFile;
use App\Services\Ppb\Judging\RecommendationJudging;
use Illuminate\Console\Command;
use Throwable;

final class JbotJudgingDryRun extends Command
{
    protected $signature = 'ppb:jbot-judge {--dry-run} {--before=751} {--n=30} {--max-calls=30} {--max-gpt-calls=20 : GPT interpretation attempts per batch, 0 disables} {--output=} {--allow-legacy-admin-readonly : Permit the legacy MySQL root account only after session read-only verification}';

    protected $description = 'Blind read-only JBOT predictions. No publishing or database changes.';

    public function handle(LegacyConnection $connection, LegacyRecommendations $source, RecommendationJudging $judge, PredictionFile $file): int
    {
        $n = filter_var($this->option('n'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 300]]);
        $budget = filter_var($this->option('max-calls'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 300]]);
        $maxGptCalls = filter_var($this->option('max-gpt-calls'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 300]]);
        if ($maxGptCalls === false) {
            $this->error('--max-gpt-calls must be an integer from 0 to 300.');

            return self::INVALID;
        }
        $before = filter_var($this->option('before'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
        if (! $this->option('dry-run') || ! $budget || ! $n || ! $before || ! $this->option('output')) {
            $this->error('Required: --dry-run --before=751 --n=30 --output=/private/new.json');

            return self::INVALID;
        }
        $step = 'output (new .json in an absolute 0700 directory required)';
        try {
            $file->check($this->option('output'));
            $step = 'read-only legacy connection';
            $pdo = $connection->open($this);
            $step = 'legacy SELECT or JBOT lookup';
            $batch = $judge->run($source->games($pdo, $before), $n, $budget, static function (array $skip): void {
                fwrite(STDERR, "gid={$skip['gid']} excluded: {$skip['reason']}".PHP_EOL);
            }, $maxGptCalls);
            if ($batch['stopped'] !== null) {
                fwrite(STDERR, $batch['stopped'].PHP_EOL);
            } elseif (! $batch['finished']) {
                $this->error('No matched Final games.');

                return self::FAILURE;
            }
            $step = 'saving predictions';
            $digest = $file->save($this->option('output'), ['before' => $before] + $batch);
            foreach ($batch['rows'] as $row) {
                $this->line(PredictionFile::describe($row));
            }
            $this->line("GPT calls={$batch['gpt_calls']}/$maxGptCalls");
            $this->line('Skipped gids: '.(implode(',', array_column($batch['skipped'], 'gid')) ?: 'none'));
            $this->line("Final games={$batch['finished']}/$n  SHA256=$digest");

            return $batch['stopped'] === null && $batch['finished'] === $n ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            JbotDiagnostic::write($step, $e);

            return self::FAILURE;
        }
    }
}
