<?php

namespace App\Console\Commands;

use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\Line\DeadlineReminders;
use App\Services\Ppb\Line\AnalystPortal;
use App\Services\Ppb\Substitute\Drafts;
use App\Services\Ppb\Line\ExpertPublisher;
use App\Services\Ppb\Line\SubmissionDeadline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PpbRecordLate extends Command
{
    protected $signature = 'ppb:record-late {--stage= : 補跑當前批次的 0 提醒、1 遲到、2 曠職}';

    protected $description = 'Run the current Taipei reminder, late or absence stage';

    public function handle(SubmissionDeadline $deadline, ExpertPublisher $publisher, DeadlineReminders $reminders): int
    {
        $now = now('Asia/Taipei')->toImmutable();
        $batch = SubmissionDeadline::batch($now);
        $manual = $this->option('stage');
        if ($manual !== null && ! in_array($manual, ['0', '1', '2'], true)) {
            $this->error('請指定階段 0、1 或 2。');

            return self::INVALID;
        }
        $stage = null;
        foreach ([-30, 15, 30] as $index => $minutes) {
            $start = $batch->addMinutes($minutes);
            if ($manual !== null ? (int) $manual === $index : $now->betweenIncluded($start, $start->addMinutes(10)->subMicrosecond())) {
                if ($now->lt($start)) {
                    $this->error('尚未到達此階段，不能提前補跑。');

                    return self::INVALID;
                }
                $stage = $index;
                break;
            }
        }
        if ($stage === null) {
            return self::SUCCESS;
        }

        $key = 'ppb:deadline:'.$batch->format('YmdH').":$stage:";
        $lock = Cache::lock($key.'batch', 1800);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            return $this->runStage($batch, $stage, $key, $deadline, $publisher, $reminders);
        } finally {
            $lock->release();
        }
    }

    private function runStage($batch, int $stage, string $key, SubmissionDeadline $deadline, ExpertPublisher $publisher, DeadlineReminders $reminders): int
    {
        $window = [$batch->subMinutes(90)->utc(), $batch->addMinutes(90)->utc()];
        $games = PpbGame::where('status', 'scheduled')->whereBetween('recommended_at', $window)->orderBy('id');
        $targets = $jobs = $pending = [];
        $failed = false;
        foreach ($games->get() as $hint) {
            $gameId = $hint->id;
            if (Cache::has($key.'done:'.$gameId)) {
                continue;
            }
            try {
                [$heading, $missing] = DB::transaction(function () use ($hint, $gameId, $window, $stage, $deadline, $batch) {
                    $clock = app(GameStartTime::class);
                    $game = $clock->lockGame($hint);
                    if ($game->status !== 'scheduled' || !$game->recommended_at?->betweenIncluded(...$window) || $clock->hasStarted($game)) {
                        return [null, []];
                    }
                    $missing = [];
                    $assignments = PpbAssignment::where('game_id', $gameId)->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
                    // A failed WP request or group push must retry against the saved submission.
                    $submitted = $stage === 2 ? DB::table('ppb_substitutions')
                        ->whereIn('assignment_id', $assignments->pluck('id'))->where('reason', AnalystPortal::AUTO_REASON)
                        ->where('changed_at', '>=', $batch->utc())->pluck('from_analyst_id', 'assignment_id') : [];
                    foreach ($assignments as $a) {
                        if (isset($submitted[$a->id]) && (int) $a->current_analyst_id === 18) {
                            $missing[$a->id] = [(int) $submitted[$a->id], $a->kind, true];
                            continue;
                        }
                        $a->setRelation('game', $game);
                        if (! $deadline->missing($a)) {
                            continue;
                        }
                        $id = (int) $a->current_analyst_id;
                        if (! $deadline->record($a, $stage)) {
                            continue;
                        }
                        $missing[$a->id] = [$id, $a->kind, false];
                    }

                    $matchup = trim((string) $game->matchup_text) ?: '未知賽事';

                    return [$game->display_code.' '.$matchup, $missing];
                }, 3);
                foreach ($missing as $assignment => [$id, $kind, $saved]) {
                    $targets[$gameId]['heading'] = $heading;
                    $targets[$gameId]['analysts'][$id] = true;
                    if ($stage === 2 && in_array($kind, ['pick', 'bonus'], true)) {
                        $jobs[$gameId][] = (string) $assignment;
                        if (!$saved) $pending[$gameId][(string) $assignment] = $id;
                    }
                }
            } catch (\Throwable) {
                $failed = true;
                Log::error('考勤寫入失敗', compact('gameId', 'stage'));
                $this->error("賽事 $gameId 考勤寫入失敗。");
            }
        }

        // No external calls under database locks. A failed game can retry independently.
        foreach ($jobs as $gameId => $slots) {
            $claim = $key.'substitute:'.$gameId;
            $published = $key.'expert:'.$gameId;
            if (Cache::get($published) === $slots) {
                continue;
            }
            $lock = Cache::lock($claim.':lock', 1800);
            if (! $lock->get()) {
                unset($targets[$gameId]);
                $failed = true;

                continue;
            }
            try {
                $game = PpbGame::findOrFail($gameId);
                if ($owners = $pending[$gameId] ?? []) {
                    $required = array_map('strval', array_keys($owners));
                    if ($this->call('ppb:substitute', ['--game' => (string) $gameId, '--only' => $required]) !== self::SUCCESS
                        || !Cache::put($claim, $required, 86400)) {
                        throw new \RuntimeException('代稿準備失敗');
                    }
                    DB::transaction(function () use ($game, $publisher, $deadline, $owners) {
                        $clock = app(GameStartTime::class);
                        $locked = $clock->lockGame($game);
                        if ($locked->status !== 'scheduled' || $clock->hasStarted($locked)) throw new \RuntimeException();
                        $seats = $locked->assignments()->whereIn('id', array_keys($owners))->orderBy('id')
                            ->lockForUpdate()->get()->keyBy('id');
                        $rows = collect($publisher->picks($locked))->keyBy('id');
                        $drafts = app(Drafts::class);
                        $context = $drafts->context($locked);
                        foreach ($owners as $id => $owner) {
                            $a = $seats->get($id);
                            if (!$a || (int) $a->current_analyst_id !== $owner || !$deadline->missing($a)) {
                                throw new \RuntimeException('席位已變動');
                            }
                            $a->setRelation('game', $locked);
                            $draft = $drafts->read($drafts->key($locked, $context, $rows->get($id)));
                            if (!$draft) throw new \RuntimeException('代稿已失效');
                            app(AnalystPortal::class)->takeOver($a, $draft);
                        }
                    }, 3);
                    foreach (array_keys($owners) as $id) {
                        app(\App\Services\Ppb\Line\LineManuscriptEffects::class)->scoreTakeover($id);
                    }
                }
                $game = PpbGame::findOrFail($gameId);
                if ($game->status !== 'scheduled' || app(GameStartTime::class)->hasStarted($game)) {
                    unset($targets[$gameId]);

                    continue;
                }
                $result = $publisher->publish($game, $slots);
                if (! in_array($result, ['created', 'updated'], true)) {
                    unset($targets[$gameId]);
                    $failed = true;
                    $reason = match ($result) {
                        'uncertain' => '遠端結果不明，請先對帳，勿重複建文',
                        'drafts_missing' => '代班草稿失效，請重新補跑',
                        'pending' => '更新失敗，可補跑重試',
                        'configuration_error' => '請檢查發布開關與設定',
                        default => '尚未確認發布成功，請稍後核對',
                    };
                    Log::warning('代稿官網發布未完成', compact('gameId', 'result'));
                    $this->error("賽事 $gameId Expert 發布未完成（{$result}）：{$reason}。");

                    continue;
                }
                if (! Cache::put($published, $slots, 86400)) {
                    throw new \RuntimeException('發布紀錄寫入失敗');
                }
            } catch (\Throwable $e) {
                unset($targets[$gameId]);
                $failed = true;
                Log::error('代班處理失敗，略過該場通知', ['game_id' => $gameId, 'error' => $e::class]);
                $this->error("賽事 $gameId 代班處理失敗，請確認後補跑。");
            } finally {
                $lock->release();
            }
        }

        $message = match ($stage) {
            0 => "🆘請於時限前{$batch->hour}點前 盡速上傳!",
            1 => '🆘已遲到，請盡快上稿，逾期未上稿將記曠職並安排代班人員上稿。',
            2 => '🆘已記曠職，請聯繫排班人員確認後續安排。',
        };
        if ($targets && config('ppb_line.mode') === 'production') {
            try {
                $failures = $reminders->deliver($targets, $key, $message);
                foreach ($failures as $failure) {
                    Log::warning('群組提醒失敗', compact('stage', 'failure'));
                    $this->error("群組提醒失敗：$failure");
                }
                if ($failures) {
                    return self::FAILURE;
                }
            } catch (\Throwable $e) {
                Log::error('群組提醒準備失敗', ['stage' => $stage, 'error' => $e::class]);
                $this->error('群組提醒準備失敗。');

                return self::FAILURE;
            }
        }
        foreach (array_keys($targets) as $gameId) {
            if (! Cache::put($key.'done:'.$gameId, true, 86400)) {
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
