<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\LocksFixtureRun;
use App\Services\Ppb\Fixtures\FixtureFeed;
use App\Services\Ppb\Judging\JbotScoresClient;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CsdaFixturesBackfill extends Command
{
    use LocksFixtureRun;

    protected $signature = 'ppb:csda-fixtures-backfill {--days=3} {--cache-only : 不發出 JBOT 請求}';

    protected $description = '補存最近 N 個台北日期的已完賽比分（含今天）';

    public function handle(FixtureFeed $feed, JbotScoresClient $client): int
    {
        return $this->withFixtureLock(fn () => $this->runImport($feed, $client));
    }

    private function runImport(FixtureFeed $feed, JbotScoresClient $client): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $days) {
            $this->error('--days 必須為正整數');

            return self::INVALID;
        }
        $now = CarbonImmutable::now('Asia/Taipei');
        $failed = false;
        for ($offset = 0; $offset < $days; $offset++) {
            $date = $now->subDays($offset)->toDateString();
            $targets = [];
            if (! $this->option('cache-only')) {
                foreach ($feed->day($date, recoverManual: true) as $fixture) {
                    if ($fixture['cancelled'] || $fixture['start'] > $now->utc()->subHours(4)->toDateTimeString()) {
                        continue;
                    }
                    $score = json_decode($fixture['result']?->score_json ?? '{}', true);
                    if (isset($score['result']) || in_array($score['status'] ?? null, ['Postponed', 'Suspended', 'Cancelled'], true)) {
                        continue;
                    }
                    $targets[$fixture['sport']] = true;
                }
            }
            $before = DB::table('ppb_fixture_results')->count();
            $counts = ['cached' => 0, 'fetched' => 0, 'failed' => 0, 'absent' => 0];
            foreach (JbotScoresClient::sports() as $sport) {
                try {
                    $counts[$client->importFinals($sport, $date, isset($targets[$sport]))]++;
                } catch (\Throwable $e) {
                    report($e);
                    $counts['failed']++;
                }
            }
            $failed = $failed || $counts['failed'] > 0;
            $added = DB::table('ppb_fixture_results')->count() - $before;
            $this->line("$date 快取 {$counts['cached']}，查詢 {$counts['fetched']}，失敗 {$counts['failed']}，新增賽果版本 $added");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
