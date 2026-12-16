<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Ppb\Judging\LegacyConnection;
use App\Services\Ppb\Judging\LegacyRecommendations;
use App\Services\Ppb\Judging\PredictionFile;
use App\Services\Ppb\Judging\RecommendationJudging;
use Illuminate\Console\Command;
use Throwable;

final class JbotJudgingDryRun extends Command
{
    protected $signature = 'ppb:jbot-judge {--dry-run} {--before=751} {--n=30} {--max-calls=30} {--output=}';

    protected $description = 'Blind read-only JBOT predictions. No publishing or database changes.';

    public function handle(LegacyConnection $connection, LegacyRecommendations $source, RecommendationJudging $judge, PredictionFile $file): int
    {
        $n = filter_var($this->option('n'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 300]]);
        $budget = filter_var($this->option('max-calls'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 300]]);
        $before = filter_var($this->option('before'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
        if (! $this->option('dry-run') || ! $budget || ! $n || ! $before || ! $this->option('output')) {
            $this->error('Required: --dry-run --before=751 --n=30 --output=/private/new.json');

            return self::INVALID;
        }
        $step = 'output (new .json in an absolute 0700 directory required)';
        try {
            $file->check($this->option('output'));
            $step = 'read-only legacy connection';
            $pdo = $connection->open();
            $step = 'legacy SELECT or JBOT lookup';
            $batch = $judge->run($source->games($pdo, $before), $n, $budget);
            foreach ($batch['skipped'] as $skip) {
                $this->line("gid={$skip['gid']} excluded: {$skip['reason']}");
            }
            if (! $batch['finished']) {
                $this->error('No matched Final games.');

                return self::FAILURE;
            }
            $step = 'saving predictions';
            $digest = $file->save($this->option('output'), ['before' => $before] + $batch);
            foreach ($batch['rows'] as $row) {
                $this->line(PredictionFile::describe($row));
            }
            $this->line("Final games={$batch['finished']}/$n  SHA256=$digest");

            return $batch['finished'] === $n ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            $code = preg_match('/^JBOT_(?:RUN_BUDGET|TOKEN_UNAVAILABLE|BACKOFF|LIMIT|QUOTA_CACHE|TRANSPORT|HTTP|ENVELOPE|SCORE_FORMAT)$/D', $e->getMessage()) ? $e->getMessage() : $step;
            $this->error("Dry run stopped: $code");

            return self::FAILURE;
        }
    }
}
