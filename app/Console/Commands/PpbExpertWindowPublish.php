<?php

namespace App\Console\Commands;

use App\Models\PpbGame;
use App\Services\Ppb\Line\ExpertPublisher;
use Illuminate\Console\Command;

class PpbExpertWindowPublish extends Command
{
    protected $signature = 'ppb:expert-window-publish';
    protected $description = 'Publish game Experts within the inclusive Taipei +/-90 minute window; no schedule registration';

    public function handle(ExpertPublisher $publisher): int
    {
        // Reuse every publisher gate before querying/claiming; disabled means no HTTP or publication writes.
        if (!$publisher->enabled()) {
            $this->line('Expert 發布未啟用，未執行。');
            return self::SUCCESS;
        }

        // TSK:44-65,319-339: BETWEEN now-5400 and now+5400, ordered by recommendation time.
        // V2 stores UTC; calculate the window once using Asia/Taipei then convert the bounds.
        $time = now('Asia/Taipei')->toImmutable();
        $games = PpbGame::whereBetween('recommended_at', [$time->subSeconds(5400)->utc(), $time->addSeconds(5400)->utc()])
            ->where('status', 'scheduled') // Owner-scoped V2 exception only; no other eligibility filters.
            ->orderBy('recommended_at')->orderBy('id')->cursor();
        $failed = 0;
        foreach ($games as $game) {
            try {
                // D8: the publisher claims per game and reuses an existing Expert id via PUT.
                $publisher->publish($game);
            } catch (\Throwable $error) {
                // Isolate each game, never print response bodies, credentials or exception details.
                $failed++;
                $this->warn('Expert 發布失敗：game_id='.$game->id);
            }
        }
        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
