<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\LocksFixtureRun;
use App\Services\Ppb\Fixtures\FixtureFeed;
use App\Services\Ppb\Judging\JbotScoresClient;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class JbotRecheckFinals extends Command
{
    use LocksFixtureRun;

    protected $signature = 'ppb:jbot-recheck-finals';

    protected $description = '複查最近已完賽的 JBOT 日比分並套用官方更正';

    public function handle(FixtureFeed $feed, JbotScoresClient $client): int
    {
        return $this->withFixtureLock(fn () => $this->runImport($feed, $client));
    }

    private function runImport(FixtureFeed $feed, JbotScoresClient $client): int
    {
        $today = CarbonImmutable::today('Asia/Taipei');
        $days = (int) config('ppb_csda.recheck_days');
        $sports = JbotScoresClient::sports();
        $failed = false;
        for ($offset = 1; $offset <= $days; $offset++) {
            $date = $today->subDays($offset)->toDateString();
            $fixtures = $feed->day($date, recoverManual: true);
            $ids = collect($fixtures)->pluck('game_ids')->flatten()->all();
            $judged = DB::table('ppb_pick_results')->whereIntegerInRaw('game_id', $ids)
                ->whereIn('result_state', [1, 2])->pluck('game_id')->flip();
            $targets = [];
            foreach ($fixtures as $fixture) {
                $sport = $fixture['sport'];
                if ($fixture['cancelled'] || ! in_array($sport, $sports, true)) {
                    continue;
                }
                $result = $fixture['result'];
                if (($result && json_decode($result->score_json, true)['status'] === 'Final' && $result->source === 'jbot')
                    || array_intersect_key($judged->all(), array_flip($fixture['game_ids']))) {
                    $targets[$sport] = true;
                }
            }
            foreach ($sports as $sport) {
                try {
                    $client->importFinals($sport, $date, false);
                    if (! isset($targets[$sport])) {
                        // First deployment can have a closed day in cache, before any ledger was written.
                        $cached = Cache::get("ppb:auto-judge:scores:v1:$sport:$date");
                        if (! collect($cached['rows'] ?? [])->contains(fn ($row) => ($row['status'] ?? null) === 'Final')) {
                            continue;
                        }
                    }
                    $outcome = $client->recheck($sport, $date, $today);
                    $this->line("$date $sport ".$outcome);
                    if ($outcome === 'failed') {
                        $failed = true;
                    }
                } catch (\Throwable $e) {
                    report($e);
                    $this->error("$date $sport 複查失敗");
                    $failed = true;
                }
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
