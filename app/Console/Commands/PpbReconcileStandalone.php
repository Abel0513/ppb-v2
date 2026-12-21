<?php

namespace App\Console\Commands;

use App\Services\Ppb\Line\StandalonePosts;
use Illuminate\Console\Command;

class PpbReconcileStandalone extends Command
{
    protected $signature = 'ppb:reconcile-standalone {id : 獨立長文的本地編號}';
    protected $description = '唯讀查詢官網，核對並認領待確認的獨立長文';

    public function handle(StandalonePosts $posts): int
    {
        $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$id || !$posts->reconcile($id)) {
            $this->error('無法確認獨立長文，請核對本地編號、發布設定及官網內容。未重新發文。');
            return self::FAILURE;
        }
        $this->info('獨立長文對帳成功，已確認發布。');
        return self::SUCCESS;
    }
}
