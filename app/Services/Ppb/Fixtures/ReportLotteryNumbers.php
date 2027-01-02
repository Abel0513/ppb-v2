<?php

namespace App\Services\Ppb\Fixtures;

use App\Services\Ppb\Schedule\JbotSuggester;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class ReportLotteryNumbers
{
    public function __construct(private FixtureFeed $feed, private FixtureImport $import, private JbotSuggester $odds) {}

    /** @return array{scanned:int,filled:int,ok:bool} */
    public function run(CarbonImmutable $now): array
    {
        if (! Schema::hasTable('ppb_fixture_events') || ! config('ppb_schedule.jbot_enabled')) {
            return ['scanned' => 0, 'filled' => 0, 'ok' => true];
        }

        $from = $now->tz('Asia/Taipei')->subHours(72);
        $until = $now->tz('Asia/Taipei')->addHours(48);
        $scanned = $filled = 0;
        $ok = true;
        for ($day = $from->startOfDay(); $day <= $until; $day = $day->addDay()) {
            $date = $day->toDateString();
            $groups = [];
            // Use the API's resolved links and effective number, including independent x: events.
            foreach ($this->feed->list($date, null) as $fixture) {
                if (! $fixture['event_keys'] || $fixture['lottery_no'] !== null || $fixture['status'] === 'cancelled') {
                    continue;
                }
                if (CarbonImmutable::parse($fixture['starts_at'])->betweenIncluded($from, $until)) {
                    $groups[$fixture['sport']][$fixture['fixture_id']] = true;
                }
            }

            foreach ($groups as $sport => $targets) {
                $scanned += count($targets);
                try {
                    $response = $this->odds->reportOdds($sport, $date);
                    if (! empty($response['rows'])) {
                        $this->import->batch($sport, $date, $response['rows'], odds: true, oddsTargets: $targets);
                    }
                    $reason = $response['status'] === 'data' ? 'no_unique_number' : $response['status'];
                    if ($reason === 'deferred') {
                        continue;
                    }
                    foreach ($this->feed->list(null, null, array_keys($targets)) as $fixture) {
                        if ($fixture['lottery_no'] !== null) {
                            $filled++;
                        } else {
                            Log::info('ppb.csda.lottery_missing', ['fixture_id' => $fixture['fixture_id'], 'sport' => $sport,
                                'date' => $date, 'reason' => $reason]);
                        }
                    }
                } catch (\Throwable $error) {
                    Log::error('ppb.csda.lottery_failed', ['date' => $date, 'sport' => $sport, 'error' => $error::class]);
                    $ok = false;
                }
            }
        }

        return compact('scanned', 'filled', 'ok');
    }
}
