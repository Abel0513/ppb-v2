<?php

namespace App\Console\Commands;

use App\Models\PpbAnalyst;
use App\Services\Ppb\Labor\LaborCardDelivery;
use Illuminate\Console\Command;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class LaborTestSend extends Command
{
    protected $signature = 'ppb:labor-test-send {analyst_id} {month} {--confirm : 確認發送一張卡片給該分析師本人}';

    protected $description = '管理員預覽或測試發送指定月份未簽的勞報單卡片';

    public function handle(LaborCardDelivery $delivery): int
    {
        $id = filter_var($this->argument('analyst_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $month = $this->argument('month');
        if (!$id || !preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $month)) {
            $this->error('請指定分析師 ID 和 YYYY-MM 月份。');
            return self::INVALID;
        }

        try {
            $analyst = PpbAnalyst::find($id);
            if (!$analyst || $id === PpbAnalyst::AUTO_WRITER_ID) {
                $this->error('找不到分析師或指定了自動上稿帳號。');
                return self::FAILURE;
            }
            $this->line("發送對象 #{$id} {$analyst->name}（本人綁定 LINE），薪資月份 {$month}");
            $this->line('測試發送：略過評級檢查');
            $confirmed = (bool) $this->option('confirm');
            $sent = $delivery->testUnsigned($id, $month, $confirmed);
            if (!$confirmed) {
                $this->info('僅預覽，未發送。確認無誤後加上 --confirm 才會發送。');
                return self::SUCCESS;
            }
            if ($sent) {
                $this->info('報酬單卡片已發送。');
                return self::SUCCESS;
            }
        } catch (HttpExceptionInterface $e) {
            $this->error($e->getMessage() ?: '單據或授權無法核對。');
            return self::FAILURE;
        } catch (\Throwable) {
            // Never include LINE identifiers, document tokens or transport errors in output.
        }

        $this->error('發送結果未確認，請先核對單據及 LINE 狀態。');
        return self::FAILURE;
    }
}
