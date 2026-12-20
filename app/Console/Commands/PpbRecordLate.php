<?php

namespace App\Console\Commands;

use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\Line\DeadlineReminders;
use App\Services\Ppb\Line\ExpertPublisher;
use App\Services\Ppb\Line\SubmissionDeadline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PpbRecordLate extends Command
{
    protected $signature = 'ppb:record-late';

    protected $description = 'Run the current Taipei reminder, late or absence stage';

    public function handle(SubmissionDeadline $deadline, ExpertPublisher $publisher, DeadlineReminders $reminders): int
    {
        $now = now('Asia/Taipei')->toImmutable();
        $batch = SubmissionDeadline::batch($now);
        $stage = match ($now->format('H:i')) {
            '10:30', '15:30' => 0,
            '11:15', '16:15' => 1,
            '11:30', '16:30' => 2,
            default => null,
        };
        if ($stage === null) {
            return self::SUCCESS;
        }

        $window = [$batch->subMinutes(90)->utc(), $batch->addMinutes(90)->utc()];
        $games = PpbGame::where('status', 'scheduled')->whereBetween('recommended_at', $window)->orderBy('id');
        $targets = $jobs = [];
        $failed = false;
        foreach ($games->pluck('id') as $gameId) {
            try {
                [$heading, $missing] = DB::transaction(function () use ($gameId, $window, $stage, $deadline) {
                    $game = PpbGame::whereKey($gameId)->where('status', 'scheduled')->whereBetween('recommended_at', $window)->lockForUpdate()->first();
                    if (! $game || app(GameStartTime::class)->hasStarted($game, true)) {
                        return [null, []];
                    }
                    $missing = [];
                    $assignments = PpbAssignment::where('game_id', $gameId)->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
                    foreach ($assignments as $a) {
                        if (! $deadline->missing($a)) {
                            continue;
                        }
                        $id = (int) $a->current_analyst_id;
                        if (! $deadline->record($a, $stage)) {
                            continue;
                        }
                        $missing[$a->id] = [$id, $a->kind];
                    }

                    $matchup = trim((string) $game->matchup_text) ?: '未知賽事';

                    return [$game->display_code.' '.$matchup, $missing];
                });
                foreach ($missing as $assignment => [$id, $kind]) {
                    $targets[$gameId]['heading'] = $heading;
                    $targets[$gameId]['analysts'][$id] = true;
                    if ($stage === 2 && in_array($kind, ['pick', 'bonus'], true)) {
                        $jobs[$gameId][] = (string) $assignment;
                    }
                }
            } catch (\Throwable) {
                $failed = true;
                $this->error("Attendance failed game=$gameId");
            }
        }

        // Do not hold game locks during LINE, model or WordPress requests.
        $message = match ($stage) {
            0 => "🆘請於時限前{$batch->hour}點前 盡速上傳!",
            1 => '🆘已遲到，請盡快上稿，逾期未上稿將記曠職並安排代班人員上稿。',
            2 => '🆘已曠職，已安排代班人員上稿。',
        };
        $key = 'ppb:deadline:'.$batch->format('YmdH').":$stage:";
        if ($targets && config('ppb_line.mode') === 'production') {
            try {
                foreach ($reminders->deliver($targets, $key, $message) as $failure) {
                    $this->error("LINE reminder failed: $failure");
                    $failed = true;
                }
            } catch (\Throwable) {
                $this->error('LINE reminder preparation failed');
                $failed = true;
            }
        }

        foreach ($jobs as $gameId => $slots) {
            $claim = $key.'substitute:'.$gameId;
            if (! Cache::add($claim, true, 3600)) {
                continue;
            }
            try {
                if ($this->call('ppb:substitute', ['--game' => (string) $gameId, '--only' => $slots]) !== self::SUCCESS) {
                    Cache::forget($claim);
                    $failed = true;

                    continue;
                }
                $game = PpbGame::findOrFail($gameId);
                if ($game->status === 'scheduled' && ! app(GameStartTime::class)->hasStarted($game)) {
                    $publisher->publish($game);
                }
            } catch (\Throwable) {
                $failed = true;
                $this->error("Substitution failed game=$gameId");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
