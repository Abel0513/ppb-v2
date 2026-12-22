<?php

namespace App\Console\Commands;

use App\Models\PpbGame;
use App\Services\Ppb\Schedule\UploadLotteryNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BackfillLotteryNumbers extends Command
{
    protected $signature = 'ppb:backfill-lottery-numbers';
    protected $description = '補查未來 48 小時的台彩賽事編號';

    public function handle(UploadLotteryNumber $numbers): int
    {
        $now = now('UTC');
        // Match GameStartTime::actual. A recommendation alone can select a candidate,
        // but fill() still requires a verified start before applying a suggestion.
        $time = 'COALESCE(ppb_games.starts_at, f.starts_at, ppb_games.recommended_at)';
        $games = PpbGame::query()->select('ppb_games.*')
            ->leftJoin('ppb_sport_fixtures as f', 'f.id', '=', 'ppb_games.fixture_id')
            ->where('ppb_games.status', 'scheduled')->whereNotNull('ppb_games.fixture_id')
            ->whereRaw("$time > ? AND $time <= ?", [$now, $now->copy()->addHours(48)])
            ->lazyById(200, 'ppb_games.id', 'id');

        $scanned = $filled = 0;
        foreach ($games as $game) {
            if (!in_array(trim((string) $game->lotteryNumber()), ['', '8888'], true)) continue;
            $scanned++;
            if ($numbers->fill($game->id, scheduled: true)) {
                $filled++;
                Log::info('ppb.lottery_number_filled', ['game_id' => $game->id]);
            }
        }
        $skipped = $scanned - $filled;
        $this->info("掃描 {$scanned} 場，補號 {$filled} 場，略過／未開盤 {$skipped} 場。");
        return self::SUCCESS;
    }
}
