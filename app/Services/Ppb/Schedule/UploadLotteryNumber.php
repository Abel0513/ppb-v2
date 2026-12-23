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
    public function fill(int $gameId, bool $scheduled = false): bool
    {
        try {
            if(!config('ppb_schedule.jbot_enabled')||DB::transactionLevel()!==0)return false;
            $game=PpbGame::findOrFail($gameId);
            if(!in_array(trim((string)$game->lotteryNumber()),['','8888'],true))return false;
            $start=app(GameStartTime::class)->actual($game);
            $manual = !$game->fixture_id && $game->matchup_mode === 'manual';
            if (!$manual && !$game->fixture_id) return $this->skip($gameId, 'NO_FIXTURE');
            $reference = $start ?? ($manual ? $game->recommended_at : null);
            if (!$reference) return $this->skip($gameId, 'MISSING_TIME');
            if ($scheduled && ($game->status !== 'scheduled' || $reference->lte(now()) || $reference->gt(now()->addHours(48)))) return false;
            $version = ScheduleVersion::game($game);
            $jbot = app(JbotSuggester::class);
            $result = $manual
                ? $jbot->suggestManual($game, $start, $scheduled)
                : $jbot->suggest((int)$game->fixture_id, '', true, $start, $scheduled);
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
            ScheduleVersion::assert($version,ScheduleVersion::game($game));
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

    private function skip(int $gameId, string $reason): bool
    {
        try {
            LineAudit::event($gameId, 'line.jbot_fill_skipped', ['code' => 'JBOT_FILL_'.$reason]);
        } catch (\Throwable $ignored) {
            // An audit failure must not undo a successful upload.
        }
        return false;
    }
}
