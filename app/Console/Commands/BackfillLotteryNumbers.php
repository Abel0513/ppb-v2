<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\LocksFixtureRun;
use App\Models\PpbGame;
use App\Services\Ppb\Fixtures\ReportLotteryNumbers;
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\Schedule\UploadLotteryNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BackfillLotteryNumbers extends Command
{
    use LocksFixtureRun;

    protected $signature = 'ppb:backfill-lottery-numbers';
    protected $description = '補查排班及協會賽事的台彩編號';

    public function handle(UploadLotteryNumber $numbers): int
    {
        return $this->withFixtureLock(fn () => $this->backfill($numbers));
    }

    private function backfill(UploadLotteryNumber $numbers): int
    {
        // Older BaoTa jobs still start at :00. Give the hourly judge a head start until cron is moved.
        $invoked = now('UTC');
        if ($invoked->minute === 0) {
            \Illuminate\Support\Sleep::sleep(120 - $invoked->second);
        }
        $now = now('UTC');
        $end = $now->copy()->addHours(48);
        // Include older recommendations if the matching kickoff can still be ahead.
        $time = 'COALESCE(ppb_games.starts_at, f.starts_at, ppb_games.recommended_at)';
        $games = PpbGame::query()->select('ppb_games.*')
            ->leftJoin('ppb_sport_fixtures as f', 'f.id', '=', 'ppb_games.fixture_id')
            ->where('ppb_games.status', 'scheduled')
            ->where(fn ($q) => $q->whereNotNull('ppb_games.fixture_id')->orWhere('ppb_games.matchup_mode', 'manual'))
            ->where(function ($query) use ($time, $now, $end) {
                $query->whereRaw("$time > ? AND $time <= ?", [$now, $end])
                    ->orWhere(function ($q) use ($now, $end) {
                        $q->whereNull('ppb_games.starts_at')->whereNull('f.starts_at')
                            ->where('ppb_games.recommended_at', '<=', $now)
                            ->whereExists(function ($fixtures) use ($now, $end) {
                                $fixtures->selectRaw('1')->from('ppb_sport_fixtures as candidate')
                                    ->where('candidate.starts_at', '>', $now)->where('candidate.starts_at', '<=', $end)
                                    ->where(fn ($teams) => $teams->whereColumn('candidate.away_team', 'ppb_games.away_team')
                                        ->orWhereNull('ppb_games.away_team')->orWhereIn('ppb_games.away_team', ['', '—'])
                                        ->orWhereColumn('ppb_games.home_team', 'ppb_games.away_team'));
                            });
                    });
            })
            ->lazyById(200, 'ppb_games.id', 'id');

        $scanned = $filled = 0;
        foreach ($games as $game) {
            if (!in_array(trim((string) $game->lotteryNumber()), ['', '8888'], true)) continue;
            $reference = app(GameStartTime::class)->actual($game) ?? $game->recommended_at;
            if (!$reference || $reference->lte($now) || $reference->gt($end)) continue;
            $scanned++;
            if ($numbers->fill($game->id, scheduled: true)) {
                $filled++;
                Log::info('ppb.lottery_number_filled', ['game_id' => $game->id]);
            }
        }
        $skipped = $scanned - $filled;
        $this->info("掃描 {$scanned} 場，補號 {$filled} 場，略過／未開盤 {$skipped} 場。");
        $report = app(ReportLotteryNumbers::class)->run($now->toImmutable());
        if ($report['scanned']) {
            $this->info("協會賽事報另查 {$report['scanned']} 場，補號 {$report['filled']} 場。");
        }

        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
