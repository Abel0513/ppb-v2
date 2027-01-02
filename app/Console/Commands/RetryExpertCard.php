<?php

namespace App\Console\Commands;

use App\Services\Ppb\Line\LateExpertUpdate;
use Illuminate\Console\Command;

class RetryExpertCard extends Command
{
    protected $signature = 'ppb:retry-expert-card {game} {submission} {expert} {--apply : 寫入已發布的 Expert 卡片}';
    protected $description = '預覽或補同步指定短文／BONUS 至既有合盤，不新建文章';

    public function handle(LateExpertUpdate $update): int
    {
        foreach (['game', 'submission', 'expert'] as $key) {
            if (!preg_match('/^[1-9][0-9]*$/D', $this->argument($key))) return self::INVALID;
        }
        $result = $update->run((int) $this->argument('game'), (int) $this->argument('submission'),
            (int) $this->argument('expert'), !$this->option('apply'));
        $this->line($result);
        return $result === 'unpublished' || str_starts_with($result, 'failed:') ? self::FAILURE : self::SUCCESS;
    }
}
