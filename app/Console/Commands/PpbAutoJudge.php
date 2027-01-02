<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Ppb\Fixtures\ResultLedger;
use App\Services\Ppb\Fixtures\SettlementWindow;
use App\Services\Ppb\Judging\EspnCornerScores;
use App\Services\Ppb\Judging\FinalScoreJudge;
use App\Services\Ppb\Judging\GptPickInterpreter;
use App\Services\Ppb\Judging\JbotScoresClient;
use App\Services\Ppb\Judging\JudgingSlots;
use App\Services\Ppb\Judging\RecommendationParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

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
        $ledger = Schema::hasTable('ppb_fixture_results') ? app(ResultLedger::class) : null;
        $ledger?->expire();
        // Closed games have no eligible assignments, so settle() may otherwise never read their day.
        if ($ledger) {
            $today = now('Asia/Taipei')->toImmutable();
            foreach ([0, 1, 2] as $offset) {
                foreach (JbotScoresClient::sports() as $sport) {
                    try {
                        $scores->importFinals($sport, $today->subDays($offset)->toDateString(), false);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            }
        }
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
                $state = $version = null;
                $reason = $slot['reason'];
                $game = $slot['context'];
                if ($reason === null) {
                    $pick = $parser->parse($game, $slot['text']);
                    // JBOT supplies goals only. Corner totals require independent final statistics.
                    $cornerTotal = $game['sport'] === 'FTB' && ($pick['market'] ?? null) === '角球大小';
                    if ($cornerTotal && $pick['period'] !== '全場') {
                        // ESPN wonCorners is a full-game total. Only use explicit saved half stats.
                        $cornerTotal = false;
                        $key = $game['fixture'] ? 'f:'.$game['fixture'] : 'g:'.$gid;
                        $version = $ledger?->latest($key);
                        if (! $version || $version->starts_at !== $game['start'] || json_decode($version->identity_json, true) != array_intersect_key($game, array_flip(['sport', 'league', 'away', 'home']))) {
                            $reason = 'missing period corner stats';
                        } else {
                            $lookup = ['score' => json_decode($version->score_json, true, 512, JSON_THROW_ON_ERROR)];
                        }
                    } elseif ($cornerTotal) {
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
                        if (! $reason && $ledger) {
                            $key = $game['fixture'] ? 'f:'.$game['fixture'] : 'g:'.$gid;
                            $espn = $game['sport'] === 'NFL';
                            try {
                                $version = $ledger->record($key, $game, $lookup['score'], $espn ? 'espn' : 'jbot', seed: ! $espn);
                            } catch (\DomainException $e) {
                                Log::warning('ppb.auto_judge', ['gid' => $gid, 'reason' => $e->getMessage()]);

                                continue;
                            }
                            $lookup['score'] = json_decode($version->score_json, true, 512, JSON_THROW_ON_ERROR);
                            $lookup['score']['eligibility'] = SettlementWindow::state($game['sport'], $version->original_starts_at, $lookup['score']);
                        }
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
                    if ($cornerTotal && isset($decision['corners']) && $ledger) {
                        $key = 'f:'.$game['fixture'];
                        $previous = ResultLedger::latest($key);
                        $score = $previous ? json_decode($previous->score_json, true, 512, JSON_THROW_ON_ERROR) : ['status' => 'Final'];
                        if (in_array($score['status'], ['Scheduled', 'Unknown'], true)) {
                            $score['status'] = 'Final';
                        }
                        $score['market_stats']['corners'] = $decision['corners'];
                        try {
                            $version = $ledger->record($key, $game, $score, isset($score['result']) ? $previous->source : 'espn', expectedId: $previous?->id);
                        } catch (\DomainException $e) {
                            Log::warning('ppb.auto_judge', ['gid' => $gid, 'reason' => $e->getMessage()]);

                            continue;
                        }
                        $persisted = json_decode($version->score_json, true, 512, JSON_THROW_ON_ERROR);
                        if (($persisted['market_stats']['corners'] ?? null) != $decision['corners']) {
                            $decision = ['state' => null, 'reason' => 'score changed'];
                        } elseif ($persisted['eligibility'] !== 'ready') {
                            $decision = ['state' => null, 'reason' => $persisted['eligibility']];
                        }
                    }
                    $reason = $decision['reason'];
                    if ($version && ($reason === 'push settlement unverified' || ($cornerTotal && isset($decision['corners']) && $decision['state'] === null && $persisted['eligibility'] === 'ready'))) {
                        $slots->store($gid, $assignment, $slot, 0, $version, $pick);
                    }
                    if ($decision['state'] !== null) {
                        if ($slots->store($gid, $assignment, $slot, $decision['state'], $version, $pick)) {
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
