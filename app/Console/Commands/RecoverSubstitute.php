<?php

namespace App\Console\Commands;

use App\Models\PpbGame;
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\Line\{AnalystPortal, AssignmentManuscripts, ExpertPublisher, SubmissionDeadline};
use App\Services\Ppb\Substitute\{Drafts, Form, GenerateDraft};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class RecoverSubstitute extends Command
{
    protected $signature = 'ppb:recover-substitute {game} {owner}
        {--restore= : 已核實發布的舊代稿 assignment ID，只補登不發布}
        {--replace-system-text= : 已核實為系統補文的原推薦，重寫兩欄並更新既有 Expert}
        {--retry : 僅重試既有 Expert 更新}
        {--apply= : 預覽輸出的版本，未指定只讀}';

    protected $description = '按原負責人修復單一短文代班，預設只預覽';

    public function handle(ExpertPublisher $publisher, Drafts $drafts, AnalystPortal $portal): int
    {
        $restore = $this->option('restore');
        $replace = $this->option('replace-system-text');
        $retry = $this->option('retry');
        if (!ctype_digit($this->argument('game')) || !ctype_digit($this->argument('owner'))
            || (int) ($restore !== null) + (int) ($replace !== null) + (int) $retry !== 1
            || ($restore !== null && !ctype_digit($restore))) return self::INVALID;

        $game = PpbGame::findOrFail($this->argument('game'));
        $owner = (int) $this->argument('owner');
        $matches = $game->assignments()->where('original_analyst_id', $owner)->where('kind', 'pick')
            ->where('status', 'active')->get();
        if ($matches->count() !== 1 || $game->status === 'cancelled') return $this->reject('未找到唯一有效短文席位');
        $a = $matches->first();
        $publication = DB::table('ppb_game_expert_publications')->where('game_id', $game->id)->first();
        if (!$publication?->wp_expert_id || $publication->wp_site !== 'https://csdatw.com'
            || $publication->status !== ($retry ? 'pending' : 'published')) return $this->reject('請先核對既有 Expert 狀態');
        $rows = $publisher->picks($game);
        $seat = collect($rows)->firstWhere('id', $a->id);
        if ($retry) {
            if (!isset($seat->generatedLabel)) return $this->reject('沒有已接手的代稿');
        } elseif ((int) $a->current_analyst_id !== $owner || $a->substitutions()->exists() || $portal->open($a)) {
            return $this->reject('席位已異動');
        }

        $historical = clone $game;
        $historical->status = 'scheduled'; // Only reconstruct the generation context, never change the game.
        $context = $drafts->context($historical);
        $draft = null;
        if ($restore !== null) {
            if ((int) $restore !== (int) $a->id || !app(SubmissionDeadline::class)->missing($a)
                || !DB::table('ppb_schedule_events')->where('game_id', $game->id)->where('event', 'absence.recorded')
                    ->pluck('detail_json')->contains(function ($json) use ($a, $owner) {
                        $event = json_decode($json, true);
                        return ($event['assignment_id'] ?? null) === $a->id && ($event['analyst_id'] ?? null) === $owner;
                    })) return $this->reject('原負責人、缺稿或曠職紀錄不符');
            $draft = $drafts->read($drafts->key($game, $context, $seat));
            if (!$draft) return $this->reject('找不到原代稿，不重新生成');
        }
        if ($replace !== null && (!trim($replace) || $seat->recommend_pick !== $replace || $seat->submission_status !== 'submitted')) {
            return $this->reject('原推薦或投稿狀態不符');
        }
        $row = app(AssignmentManuscripts::class)->row($a);
        $version = $portal->version($a, $row, $game);
        $token = hash('sha256', json_encode([$version, $publication, $context, $restore, $draft, $replace, $retry], JSON_THROW_ON_ERROR));
        if (!$this->option('apply')) {
            $this->line("game=$game->id assignment=$a->id owner=$owner Expert=$publication->wp_expert_id");
            $this->output->writeln(json_encode([$seat->recommend_pick, $seat->analysis_text, $draft], JSON_UNESCAPED_UNICODE),
                \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
            $this->line("--apply=$token");
            return self::SUCCESS;
        }
        if (!hash_equals($token, $this->option('apply'))) return $this->reject('版本已變動，請重新預覽');
        if (!$restore && !$publisher->enabled()) return $this->reject('Expert 未啟用');
        if ($replace !== null) {
            try { $stats = app(Form::class)->recent($context); } catch (\Throwable) { $stats = []; }
            $result = app(GenerateDraft::class)->make($context, $rows, $seat, $stats, [], []);
            $draft = $result['market'] + ['body' => $result['body']];
        }
        if (!$retry) {
            DB::transaction(function () use ($game, $a, $portal, $version, $publication, $draft) {
                $locked = app(GameStartTime::class)->lockGame($game);
                $current = DB::table('ppb_game_expert_publications')->where('game_id', $game->id)->lockForUpdate()->first();
                $assignment = $locked->assignments()->whereKey($a->id)->lockForUpdate()->firstOrFail();
                $assignment->setRelation('game', $locked);
                $row = app(AssignmentManuscripts::class)->row($assignment, true);
                abort_unless($publication == $current && hash_equals($version, $portal->version($assignment, $row, $locked)), 409);
                $portal->takeOver($assignment, $draft);
            });
            $this->info('已完成潔西代班與原負責人曠職登錄。');
        }
        if ($restore !== null) return self::SUCCESS;
        if (!$retry) app(\App\Services\Ppb\Line\LineManuscriptEffects::class)->scoreTakeover($a->id);
        $result = $publisher->updateRecovered($game, $a->id, $publication);
        $this->line("Expert $result");
        return $result === 'updated' ? self::SUCCESS : self::FAILURE;
    }

    private function reject(string $message): int
    {
        $this->error($message);
        return self::FAILURE;
    }
}
