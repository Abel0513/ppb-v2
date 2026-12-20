<?php

namespace App\Console\Commands;

use App\Services\Ppb\Line\LineManuscriptEffects;
use Illuminate\Console\Command;

final class PpbRetryManuscriptScore extends Command
{
    protected $signature = 'ppb:retry-manuscript-score {assignment : 指派編號}';

    protected $description = '補評未評分或上次使用預設分數的短文與 BONUS';

    public function handle(LineManuscriptEffects $effects): int
    {
        $id = filter_var($this->argument('assignment'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $id || ! $effects->retryScore($id)) {
            $this->error('未完成補評，請確認指派編號、稿件狀態、評分設定及評分紀錄。');

            return self::FAILURE;
        }
        $this->info('已完成 AI 補評。');

        return self::SUCCESS;
    }
}
