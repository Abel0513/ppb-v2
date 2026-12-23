<?php

namespace App\Console\Commands;

use App\Models\PpbGame;
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\Line\{AnalystPortal, AssignmentManuscripts, ExpertPublisher, SubmissionDeadline};
use App\Services\Ppb\Substitute\{Drafts, Form, GenerateDraft};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

final class RecoverSubstitute extends Command
{
    protected $signature = 'ppb:recover-substitute {game} {owner}
        {--restore= : 已核實發布的舊代稿 assignment ID，只補登不發布}
        {--replace-system-text= : 已核實為系統補文的原推薦，重寫兩欄並更新既有 Expert}
        {--retry : 僅重試既有 Expert 更新}
        {--apply= : 預覽輸出的版本，未指定時僅產生預覽}';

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
        $source = hash('sha256', json_encode([$version, $publication, $context, $rows, $restore, $draft, $replace, $retry], JSON_THROW_ON_ERROR));
        $token = $this->option('apply');
        if ($token === null) {
            if ($replace !== null) {
                try { $stats = app(Form::class)->recent($context); } catch (\Throwable) { $stats = []; }
                $result = app(GenerateDraft::class)->make($context, $rows, $seat, $stats, [], []);
                $draft = $result['market'] + ['body' => $result['body']];
            }
            $plan = $restore === null ? $publisher->recoveryPlan($game, $rows, $a->id, $draft) : null;
            $preview = compact('source', 'draft', 'plan');
            $token = hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR));
            if (!Cache::put('ppb:recovery:'.$token, $preview, now()->addMinutes(30))) {
                return $this->reject('無法保存預覽');
            }
            $this->line("game=$game->id assignment=$a->id owner=$owner Expert=$publication->wp_expert_id");
            $this->showValues('目前稿件', ['推薦' => $seat->recommend_pick, '短文' => $seat->analysis_text]);
            if ($draft) $this->showValues('將寫入的稿件', ['新推薦' => $draft['title'], '新短文' => $draft['body']]);
            if ($plan) {
                $this->showValues('將覆寫的 WordPress 欄位（保留原標題）', $plan['payload']['post']);
                $this->showValues('將覆寫的整場 ACF 欄位（含其他席位）', $plan['payload']['fields']);
            } else {
                $this->info('只補登，不更新官網。');
            }
            $this->line('預覽有效 30 分鐘');
            $this->line("--apply=$token");
            return self::SUCCESS;
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) return self::INVALID;
        $preview = Cache::get('ppb:recovery:'.$token);
        if (!$preview || $preview['source'] !== $source
            || !hash_equals($token, hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR)))) {
            return $this->reject('預覽已過期或版本已變動，請重新預覽');
        }
        ['draft' => $draft, 'plan' => $plan] = $preview;
        if ($plan && !$publisher->enabled()) return $this->reject('Expert 未啟用');
        if (!$retry) {
            $saved = DB::transaction(function () use ($game, $a, $portal, $version, $publication, $draft, $publisher, $rows, $plan) {
                $locked = app(GameStartTime::class)->lockGame($game);
                $current = DB::table('ppb_game_expert_publications')->where('game_id', $game->id)->lockForUpdate()->first();
                $assignment = $locked->assignments()->whereKey($a->id)->lockForUpdate()->firstOrFail();
                $assignment->setRelation('game', $locked);
                $row = app(AssignmentManuscripts::class)->row($assignment, true);
                if ($publication != $current || $rows != $publisher->picks($locked)
                    || !hash_equals($version, $portal->version($assignment, $row, $locked))) return false;
                $portal->takeOver($assignment, $draft);
                // Rebuild locally using the preview classification. Any drift rolls back the takeover.
                abort_if($plan && !$publisher->matchesPlan($locked, $publisher->picks($locked), $plan), 409, '官網欄位已變動，請重新預覽');
                return true;
            });
            if (!$saved) return $this->reject('席位已變動，請重新預覽');
            $this->info('已完成潔西代班與原負責人曠職登錄。');
        }
        if ($restore !== null) return self::SUCCESS;
        if (!$retry) app(\App\Services\Ppb\Line\LineManuscriptEffects::class)->scoreTakeover($a->id);
        $result = $publisher->updateRecovered($game, $a->id, $publication, $plan);
        $this->line("Expert $result");
        return $result === 'updated' ? self::SUCCESS : self::FAILURE;
    }

    private function showValues(string $heading, array $values): void
    {
        $this->info($heading);
        foreach ($values as $key => $value) {
            $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $this->output->writeln("$key = $json", OutputInterface::OUTPUT_RAW);
        }
    }

    private function reject(string $message): int
    {
        $this->error($message);
        return self::FAILURE;
    }
}
