<?php

namespace App\Console\Commands;

use App\Models\{PpbAnalyst, PpbAssignment};
use App\Services\Ppb\Line\{LineManuscriptEffects, PendingLong};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PublishPendingLong extends Command
{
    protected $signature = 'ppb:publish-pending-long {--assignment= : 指定單一長文席位} {--dry-run} {--apply}';

    protected $description = '預覽待發布長文，只有 --apply 才執行正常官網發布';

    public function handle(LineManuscriptEffects $effects): int
    {
        $id = $this->option('assignment');
        if (($this->option('apply') && $this->option('dry-run')) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)) {
            $this->error('請指定單一 --assignment，--dry-run 與 --apply 不可並用。');
            return self::INVALID;
        }
        $a = PpbAssignment::find($id);
        $rows = DB::table('ppb_submissions')->where('assignment_id', $id)->get();
        if (!$a || $rows->count() !== 1) {
            $this->error('查無席位或無法確認唯一投稿。');
            return self::FAILURE;
        }
        $states = DB::table('ppb_line_manuscript_states')->where('assignment_id', $id);
        $snapshot = PendingLong::inspect($a, $a->game, $rows->first(), $states->first(), PpbAnalyst::find($a->current_analyst_id));
        if (isset($snapshot['error'])) {
            $this->error("assignment=$id ".$snapshot['error']);
            return self::FAILURE;
        }
        $this->line("assignment=$id game={$snapshot['game']} submission={$snapshot['submission']} analyst={$snapshot['analyst']} WP author={$snapshot['author']} sha256={$snapshot['hash']}");
        if (!$this->option('apply')) {
            $this->info('預覽通過，尚未發布。');
            return self::SUCCESS;
        }

        $effects->publishPending($a, $snapshot);
        $state = $states->first();
        if ($state?->wp_status === 'published' && $state->wp_post_id && $state->content_sha256 === $snapshot['hash']) {
            $this->info('已核實官網文章 WP #'.$state->wp_post_id);
            return self::SUCCESS;
        }
        $this->error('未確認發布成功，請核對稿件與發布事件，勿直接重送。');
        return self::FAILURE;
    }
}
