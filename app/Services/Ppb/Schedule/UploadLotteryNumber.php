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
            if(!in_array(trim((string)$game->lotteryNumber()),['','8888'],true)||!$game->fixture_id)return false;
            $start=app(GameStartTime::class)->actual($game);
            if (!$start || ($scheduled && ($game->status !== 'scheduled' || $start->lte(now()) || $start->gt(now()->addHours(48))))) return false;
            $version=ScheduleVersion::game($game);
            $result=app(JbotSuggester::class)->suggest((int)$game->fixture_id,'',true,$start,$scheduled);
            if(($result['status']??null)!=='ok')return false;
            $suggestion=$result['suggestion'];
            // Automatic application requires a real timestamp, not the manual suggester's optional time.
            if(!is_string($suggestion['time']??null)||trim($suggestion['time'])==='')return false;
            $time=CarbonImmutable::parse($suggestion['time'],'Asia/Taipei');
            if(abs($start->timestamp-$time->timestamp)>900)return false;
            $number=$suggestion['id'];
            if(!is_string($number)||!preg_match('/^[0-9]{1,10}$/D',$number)||in_array($number,['0','8888'],true))return false;
            // Re-read after HTTP. The manager/swap checks this original version under its existing locks.
            $game=PpbGame::findOrFail($gameId);
            if(!in_array(trim((string)$game->lotteryNumber()),['','8888'],true))return false;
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
            try{LineAudit::event($gameId,'line.jbot_fill_skipped',['code'=>'JBOT_FILL_UNAVAILABLE']);}catch(\Throwable $ignored){}
            return false;
        }
    }
}
