<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\LocksFixtureRun;
use App\Services\Ppb\Fixtures\FixtureImport;
use App\Services\Ppb\Judging\JbotScoresClient;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class CsdaFixturesSync extends Command
{
    use LocksFixtureRun;

    protected $signature = 'ppb:csda-fixtures {--date=} {--updated-since=}';

    protected $description = 'Import CSDA events and reuse local JBOT caches without polling JBOT';

    public function handle(FixtureImport $import, JbotScoresClient $client): int
    {
        return $this->withFixtureLock(fn () => $this->runImport($import, $client));
    }

    private function runImport(FixtureImport $import, JbotScoresClient $client): int
    {
        $url = config('ppb_csda.report_url');
        $token = config('ppb_csda.report_token');
        if (! filled($url) || ! filled($token)) {
            return self::SUCCESS;
        }
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! (str_starts_with($url, 'https://')
            || (str_starts_with($url, 'http://') && in_array(parse_url($url, PHP_URL_HOST), ['127.0.0.1', '[::1]', 'localhost'], true)))) {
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
                $res = Http::withToken($token)->acceptJson()->withoutRedirecting()->timeout(12)->get($url, array_filter([
                    'date' => $date, 'updated_since' => $this->option('updated-since')]));
                $rows = $res->json('fixtures') ?? $res->json('data') ?? $res->json();
                if (! $res->ok() || ! is_array($rows) || ! array_is_list($rows)) {
                    throw new \RuntimeException;
                }
                $import->batch(null, $date, $rows);
                foreach (JbotScoresClient::sports() as $code) {
                    FixtureImport::observe($code, $date, Cache::get("ppb:jbot:v1:$code:$date")['rows'] ?? Cache::get("ppb:jbot:v1:$code:$date:stale")['rows'] ?? Cache::get("ppb:substitute:odds:$code:$date") ?? [], true, true);
                    $client->importFinals($code, $date, false);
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
