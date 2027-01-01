<?php
namespace App\Services\Ppb\Schedule;

use App\Models\PpbGame;
use App\Services\Ppb\{GameStartTime,ScheduleManager,ScheduleVersion};
use App\Services\Ppb\Line\{LineAudit,LineOperations,LongNumberSwap};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** D2: best-effort, after the manuscript commit; never overwrite a manually filled number. */
class UploadLotteryNumber
{
    public function fillAfterResponse(int $gameId): void
    {
        // Laravel sends the HTTP response before terminating middleware runs.
        defer(fn () => $this->fill($gameId), always: true);
    }

    public function fill(int $gameId, bool $scheduled = false): bool
    {
        if (DB::transactionLevel() !== 0) return false;
        if ($this->fillFromJbot($gameId, $scheduled)) return true;
        return $this->fillFromBackup($gameId, $scheduled);
    }

    /** Backup lookup: only when the number is still missing and the recommendation-time window is open. */
    private function fillFromBackup(int $gameId, bool $scheduled): bool
    {
        try {
            $backup = app(LotteryBackupLookup::class);
            if (!$backup->configured()) return false;
            $game = PpbGame::find($gameId);
            if (!$game || !in_array(trim((string) $game->lotteryNumber()), ['', '8888'], true)) return false;
            if ($game->status !== 'scheduled' || !$backup->windowOpen($game)) return false;
            if ($scheduled && app(GameStartTime::class)->hasStarted($game)) return false;
            $version = ScheduleVersion::number($game);
            $number = $backup->lookup($game);
            if ($number === null) return $this->skip($gameId, 'BACKUP_NO_MATCH', 'line.lottery_backup_skipped', 'LOTTERY_BACKUP_');
            $game = PpbGame::findOrFail($gameId);
            if (!in_array(trim((string) $game->lotteryNumber()), ['', '8888'], true)) return false;
            if ($scheduled && app(GameStartTime::class)->hasStarted($game)) return false;
            ScheduleVersion::assert($version, ScheduleVersion::number($game));
            if ($game->hasVerifiedWp()) {
                if (!app(LineOperations::class)->canFillLotteryNumber($game)) return false;
                if (config('ppb_line.long_number_swap_enabled')) {
                    app(LongNumberSwap::class)->change($game, $number, [], ['short' => [], 'bonus' => 0, 'long' => 0], $version);
                } else {
                    app(ScheduleManager::class)->update($game, ['lottery_no' => $number], ['short' => [], 'bonus' => 0, 'long' => 0], $version, wpMetadataOnly: true);
                    app(LineOperations::class)->republishAfterNumberChange($game->fresh());
                }
            } else {
                app(ScheduleManager::class)->fillUnpublishedLotteryNumber($game, $number, $version);
            }
            return true;
        } catch (\Throwable $e) {
            return $this->skip($gameId, 'BACKUP_UNAVAILABLE', 'line.lottery_backup_skipped', 'LOTTERY_BACKUP_');
        }
    }

    private function fillFromJbot(int $gameId, bool $scheduled = false): bool
    {
        try {
            if(!config('ppb_schedule.jbot_enabled'))return false;
            $game=PpbGame::findOrFail($gameId);
            if(!in_array(trim((string)$game->lotteryNumber()),['','8888'],true))return false;
            $start=app(GameStartTime::class)->actual($game);
            $manual = !$game->fixture_id && $game->matchup_mode === 'manual';
            if (!$manual && !$game->fixture_id) return $this->skip($gameId, 'NO_FIXTURE');
            $reference = $start ?? ($manual ? $game->recommended_at : null);
            if (!$reference) return $this->skip($gameId, 'MISSING_TIME');
            if ($scheduled && ($game->status !== 'scheduled' || $reference->lte(now()) || $reference->gt(now()->addHours(48)))) return false;
            $version = ScheduleVersion::number($game);
            $jbot = app(JbotSuggester::class);
            if ($scheduled) {
                $jbot->forBackfill($reference->toImmutable(), $game->recommended_at?->toImmutable());
            }
            $result = $manual
                ? $jbot->suggestManual($game, $start)
                : $jbot->suggest((int)$game->fixture_id, '', true, $start);
            if ($result['status'] !== 'ok') return $this->skip($gameId, strtoupper($result['status']));
            $suggestion = $result['suggestion'];
            if (!is_string($suggestion['time'] ?? null) || trim($suggestion['time']) === '') return $this->skip($gameId, 'MISSING_TIME');
            $time = CarbonImmutable::parse($suggestion['time'], 'Asia/Taipei');
            if ($start && abs($start->timestamp - $time->timestamp) > 900) return $this->skip($gameId, 'OUTSIDE_WINDOW');
            if (!$start && $scheduled && $time->gt(now()->addHours(48))) return $this->skip($gameId, 'OUTSIDE_WINDOW');
            if (!$start && $scheduled && $time->lte(now())) return $this->skip($gameId, 'ALREADY_STARTED');
            $number=$suggestion['id'];
            if(!is_string($number)||!preg_match('/^[0-9]{1,10}$/D',$number)||in_array($number,['0','8888'],true))return $this->skip($gameId, 'INVALID_NUMBER');
            // Re-read after HTTP. The manager/swap checks this original version under its existing locks.
            $game=PpbGame::findOrFail($gameId);
            if(!in_array(trim((string)$game->lotteryNumber()),['','8888'],true))return false;
            if ($manual && app(GameStartTime::class)->actual($game)?->timestamp !== $start?->timestamp) return $this->skip($gameId, 'TIME_CHANGED');
            if ($scheduled && app(GameStartTime::class)->hasStarted($game)) return false;
            ScheduleVersion::assert($version,ScheduleVersion::number($game));
            if($game->hasVerifiedWp()){
                if(!app(LineOperations::class)->canFillLotteryNumber($game))return false;
                if(config('ppb_line.long_number_swap_enabled')){
                    app(LongNumberSwap::class)->change($game,$number,[],['short'=>[],'bonus'=>0,'long'=>0],$version);
                }else{
                    app(ScheduleManager::class)->update($game,['lottery_no'=>$number],['short'=>[],'bonus'=>0,'long'=>0],$version,wpMetadataOnly:true);
                    app(LineOperations::class)->republishAfterNumberChange($game->fresh());
                }
            }else{
                app(ScheduleManager::class)->fillUnpublishedLotteryNumber($game,$number,$version);
            }
            return true;
        }catch(\Throwable $e){
            // No exception text, response, token, or team names in audit/logs; upload remains successful.
            return $this->skip($gameId, 'UNAVAILABLE');
        }
    }

    private function skip(int $gameId, string $reason, string $event = 'line.jbot_fill_skipped', string $prefix = 'JBOT_FILL_'): bool
    {
        try {
            LineAudit::event($gameId, $event, ['code' => $prefix.$reason]);
        } catch (\Throwable $ignored) {
            // An audit failure must not undo a successful upload.
        }
        return false;
    }
}
