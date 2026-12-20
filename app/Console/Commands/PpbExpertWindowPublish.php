<?php

namespace App\Console\Commands;

use App\Models\PpbGame;
use App\Services\Ppb\Line\ExpertPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PpbExpertWindowPublish extends Command
{
    protected $signature = 'ppb:expert-window-publish {--dry-run : Preview identities without writing or calling WP/GPT}';
    protected $description = 'Publish scheduled Experts in the inclusive Taipei +/-90 minute window';

    public function handle(ExpertPublisher $publisher): int
    {
        $dry = $this->option('dry-run');
        if (!$dry && !$publisher->windowEnabled()) {
            $this->error('configuration_error: Expert 排程未啟用或正式發布設定不完整。');

            return self::FAILURE;
        }

        $time = now('Asia/Taipei')->toImmutable();
        $games = PpbGame::whereBetween('recommended_at', [$time->subMinutes(90)->utc(), $time->addMinutes(90)->utc()])
            ->where('status', 'scheduled')->orderBy('recommended_at')->orderBy('id')->cursor();
        $counts = array_fill_keys($dry ? ['create', 'update', 'skipped', 'uncertain'] : ['created', 'updated', 'skipped'], 0);
        $failed = 0;
        foreach ($games as $game) {
            try {
                if ($dry) {
                    $row = DB::table('ppb_game_expert_publications')->where('game_id', $game->id)->first();
                    $result = $publisher->windowAction($row);
                    $this->line("game_id={$game->id} code={$game->display_code} expert_id=".($row?->wp_expert_id ?? '-')." action=$result");
                } else {
                    $result = $publisher->publishWindowGame($game);
                    if (in_array($result, ['created', 'updated', 'skipped'], true)) {
                        $this->line("game_id={$game->id} result=$result");
                    } else {
                        $this->warn("game_id={$game->id} result=$result");
                        $failed++;
                    }
                }
                $counts[$result] = ($counts[$result] ?? 0) + 1;
            } catch (\Throwable) {
                $failed++;
                $this->warn("game_id={$game->id} result=error");
            }
        }
        $this->line(collect($counts)->map(fn ($n, $key) => "$key=$n")->implode(' ')." failed=$failed");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
