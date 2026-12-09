<?php
namespace App\Console\Commands;

use App\Services\Ppb\Line\{LineBindings, LinePolicy};
use Illuminate\Console\Command;

class PpbLineBindTest extends Command
{
    protected $signature = 'ppb:line-bind-test {analyst : Allowlisted V2 analyst ID}';
    protected $description = 'Insert a test-realm LINE binding only; never changes production line_id';

    public function handle(LinePolicy $policy, LineBindings $bindings): int
    {
        $id = (string) $this->argument('analyst');
        if (!config('ppb_line.enabled') || !$policy->ready() || config('ppb_line.mode') !== 'test'
            || !preg_match('/^[1-9][0-9]*$/D', $id) || !$policy->allowed((int) $id) || !$this->input->isInteractive()) {
            $this->error('LINE_TEST_BINDING_DENIED');
            return self::FAILURE;
        }
        // Trusted operator must independently confirm which test LINE account belongs to this analyst.
        // No HTTP bind-by-ID endpoint, no auto-enrollment, no command-line secret argument.
        $user = $this->secret('輸入已向分析師本人確認的測試 Provider LINE userId（隱藏輸入）');
        if (!$this->confirm('僅新增此測試綁定，不修改正式綁定；確認執行？', false)) return self::FAILURE;
        try { $bindings->bindTest((int) $id, (string) $user); }
        catch (\Throwable $e) { $this->error('LINE_TEST_BINDING_DENIED'); return self::FAILURE; }
        $this->info('LINE_TEST_BINDING_CREATED');
        return self::SUCCESS;
    }
}
