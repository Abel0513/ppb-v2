<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\LocksFixtureRun;
use App\Services\Ppb\Fixtures\CsdaReportClient;
use App\Services\Ppb\Fixtures\FixtureFeed;
use App\Services\Ppb\Fixtures\FixtureImport;
use App\Services\Ppb\Judging\JbotScoresClient;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class CsdaFixturesSync extends Command
{
    use LocksFixtureRun;

    protected $signature = 'ppb:csda-fixtures {--date=} {--updated-since=}';

    protected $description = '匯入協會每日賽程，優先使用日快取補齊完賽比分';

    public function handle(FixtureImport $import, JbotScoresClient $client, FixtureFeed $feed): int
    {
        return $this->withFixtureLock(fn () => $this->runImport($import, $client, $feed));
    }

    private function runImport(FixtureImport $import, JbotScoresClient $client, FixtureFeed $feed): int
    {
        $url = config('ppb_csda.report_url');
        $token = config('ppb_csda.report_token');
        if (! filled($url) || ! filled($token)) {
            return self::SUCCESS;
        }
        try {
            $report = new CsdaReportClient($url, $token, config('ppb_csda.report_resolve'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }
        $today = CarbonImmutable::today('Asia/Taipei');
        $dates = $this->option('date') ? [$this->option('date')] : array_map(fn ($n) => $today->addDays($n)->toDateString(), [-2, -1, 0, 1]);
        $failed = false;
        foreach ($dates as $date) {
            if (! preg_match('/^\d{4}-\d\d-\d\d$/D', $date) || date_parse($date)['warning_count'] || date_parse($date)['error_count']) {
                return self::INVALID;
            }
            try {
                $rows = $report->day($date, $this->option('updated-since'));
                $import->batch(null, $date, $rows);
                $targets = $feed->missingScoreSports($date, CarbonImmutable::now('Asia/Taipei'), reportOnly: true);
                foreach (JbotScoresClient::sports() as $code) {
                    FixtureImport::observe($code, $date, Cache::get("ppb:jbot:v1:$code:$date")['rows'] ?? Cache::get("ppb:jbot:v1:$code:$date:stale")['rows'] ?? Cache::get("ppb:substitute:odds:$code:$date") ?? [], true, true);
                    if ($client->importFinals($code, $date, isset($targets[$code]), $this->getName()) === 'failed') {
                        $this->error("$date $code JBOT 比分查詢失敗");
                        $failed = true;
                    }
                }
                $this->info($date.' 協會來源 '.count($rows).' 筆');
            } catch (\Throwable) {
                $failed = true;
                $this->error($date.' 匯入失敗，請檢查來源、格式與儲存狀態');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
