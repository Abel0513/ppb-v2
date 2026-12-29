<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Ppb\Judging\EspnCornerScores;
use App\Services\Ppb\Judging\FinalScoreJudge;
use App\Services\Ppb\Judging\GptPickInterpreter;
use App\Services\Ppb\Judging\JbotScoresClient;
use App\Services\Ppb\Judging\JudgingSlots;
use App\Services\Ppb\Judging\RecommendationParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class PpbAutoJudge extends Command
{
    protected $signature = 'ppb:auto-judge';

    protected $description = 'Settle unjudged V2 recommendations from final JBOT and ESPN scores';

    public function handle(JudgingSlots $slots, JbotScoresClient $scores, RecommendationParser $parser, FinalScoreJudge $judge): int
    {
        $lock = Cache::lock('ppb:auto-judge:running', 7200);
        if (! $lock->get()) {
            $this->info('自動判勝仍在執行，略過本次排程。');

            return self::SUCCESS;
        }
        try {
            return $this->settle($slots, $scores, $parser, $judge);
        } finally {
            $lock->release();
        }
    }

    private function settle(JudgingSlots $slots, JbotScoresClient $scores, RecommendationParser $parser, FinalScoreJudge $judge): int
    {
        $corners = new EspnCornerScores;
        $gpt = new GptPickInterpreter(max(0, min(300, (int) config('ppb_schedule.auto_judge_max_gpt_calls'))));
        $cornerLookups = $lookups = $errors = $settled = $total = 0;
        foreach ($slots->eligible($scores) as $gid) {
            $snapshot = $slots->snapshot($gid, nflReason: $nflReason);
            if (! $snapshot && $nflReason === null) {
                Log::info('ppb.auto_judge', ['gid' => $gid, 'reason' => '賽事已異動或無可判席位，略過']);
            }
            foreach ($snapshot as $assignment => $slot) {
                $total++;
                $state = null;
                $reason = $slot['reason'];
                $game = $slot['context'];
                if ($reason === null) {
                    $pick = $parser->parse($game, $slot['text']);
                    // JBOT supplies goals only. Corner totals require independent final statistics.
                    $cornerTotal = $game['sport'] === 'FTB' && ($pick['market'] ?? null) === '角球大小';
                    if ($cornerTotal) {
                        $cornerLookups++;
                    } else {
                        $lookup = ($game['score_source'] ?? null) === 'espn_nfl'
                            ? ['score' => $game['espn_score']]
                            : $scores->lookup($game);
                        $lookups++;
                        if ($lookup['service_error'] ?? false) {
                            $errors++;
                        }
                        $reason = $lookup['error'] ?? null;
                    }
                }
                if ($reason === null) {
                    if (isset($pick['error']) && ! isset($pick['market'])) {
                        $interpretation = $gpt->interpret($slot['text'], $game['league'], $game['away'], $game['home'], $game['play_type'], $game['play_value']);
                        $pick = $interpretation['pick'] ?? ['error' => 'GPT '.$interpretation['status']];
                    }
                    $decision = $cornerTotal
                        ? $corners->judge($game, $pick)
                        : $judge->judge($pick, $game['sport'], $lookup['score']);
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
        if ($cornerLookups > 0) {
            $this->info("ESPN 角球大小席位=$cornerLookups");
        }
        if ($slots->discoveryErrors() > 0) {
            $this->warn('手動比對服務異常='.$slots->discoveryErrors());
        }
        if (($errors > 0 && $errors === $lookups) || ($lookups === 0 && $slots->discoveryErrors() > 0)) {
            $this->error('本批比分查詢全部失敗，請檢查比分來源、JBOT 額度及服務狀態。');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
