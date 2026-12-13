<?php
namespace App\Console\Commands;

use App\Services\Ppb\Line\{LineBindings, LinePolicy, LineWebhook};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Schema};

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
        try { DB::transaction(function()use($bindings,$policy,$id,$user){
            $bindings->bindTest((int)$id,(string)$user);
            // R2: actor 0 means trusted CLI; absent 000030 retains the pre-migration command behavior.
            if(Schema::hasTable('ppb_line_binding_history')){
                DB::table('ppb_line_binding_history')->insert(['analyst_id'=>(int)$id,'actor_id'=>0,'action'=>'cli_bind','mode'=>'test',
                    'realm_hash'=>app(LineWebhook::class)->realm(),'old_user_hash'=>null,'new_user_hash'=>$policy->userHash((string)$user),'created_at'=>now()]);
                DB::table('ppb_auth_audits')->insert(['account_id'=>null,'event'=>'line-admin:cli_bind#'.(int)$id,'ip'=>null,'user_agent'=>null,'created_at'=>now()]);
            }
        },3); }
        catch (\Throwable $e) { $this->error('LINE_TEST_BINDING_DENIED'); return self::FAILURE; }
        $this->info('LINE_TEST_BINDING_CREATED');
        return self::SUCCESS;
    }
}
