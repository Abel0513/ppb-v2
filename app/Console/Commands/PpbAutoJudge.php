<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Ppb\Judging\FinalScoreJudge;
use App\Services\Ppb\Judging\GptPickInterpreter;
use App\Services\Ppb\Judging\JbotScoresClient;
use App\Services\Ppb\Judging\JudgingSlots;
use App\Services\Ppb\Judging\RecommendationParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class PpbAutoJudge extends Command
{
    protected $signature = 'ppb:auto-judge';

    protected $description = 'Settle unjudged V2 recommendations from final JBOT scores';

    public function handle(JudgingSlots $slots, JbotScoresClient $scores, RecommendationParser $parser, FinalScoreJudge $judge): int
    {
        $gpt = new GptPickInterpreter(max(0, min(300, (int) config('ppb_schedule.auto_judge_max_gpt_calls'))));
        $lookups = $errors = $settled = $total = 0;
        foreach ($slots->eligible() as $gid) {
            foreach ($slots->snapshot($gid) as $assignment => $slot) {
                $total++;
                $state = null;
                $reason = $slot['reason'];
                $game = $slot['context'];
                if ($reason === null) {
                    $lookup = $scores->lookup($game);
                    $lookups++;
                    if ($lookup['service_error'] ?? false) $errors++;
                    $reason = $lookup['error'] ?? null;
                }
                if ($reason === null) {
                    $pick = $parser->parse($game, $slot['text']);
                    if (isset($pick['error']) && ! isset($pick['market'])) {
                        $interpretation = $gpt->interpret($slot['text'], $game['league'], $game['away'], $game['home'], $game['play_type'], $game['play_value']);
                        $pick = $interpretation['pick'] ?? ['error' => 'GPT '.$interpretation['status']];
                    }
                    $decision = $judge->judge($pick, $game['sport'], $lookup['score']);
                    $reason = $decision['reason'];
                    if ($decision['state'] !== null) {
                        if ($slots->store($gid, $assignment, $slot, $decision['state'])) {
                            $settled++;
                            $state = $decision['state'];
                        } else {
                            $reason = 'changed or expired before write';
                        }
                    }
                }
                Log::info('ppb.auto_judge', ['gid' => $gid, 'pick_id' => $slot['key']['source_id'], 'source_type' => $slot['key']['source_type'], 'result' => $state, 'reason' => $reason]);
            }
        }

        // Counts refer to recommendations. Several can share one JBOT response.
        $skipped = $total - $settled - $errors;
        $this->info("待判=$total 已判=$settled 略過=$skipped 需查比分=$lookups JBOT異常=$errors");
        if ($errors > 0 && $errors === $lookups) {
            $this->error('本批比分查詢全部失敗，請檢查 JBOT 設定、額度及服務狀態。');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
