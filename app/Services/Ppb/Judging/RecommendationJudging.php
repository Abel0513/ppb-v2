<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

final class RecommendationJudging
{
    public function __construct(
        private readonly JbotScoresClient $client,
        private readonly RecommendationParser $parser,
        private readonly FinalScoreJudge $judge,
        private readonly ExpertRecommendations $expert = new ExpertRecommendations,
    ) {}

    public function run(iterable $games, int $limit, int $budget, callable $onSkip, int $maxGptCalls = 20): array
    {
        $rows = [];
        $this->client->setBudget($budget);
        $gpt = new GptPickInterpreter($maxGptCalls);
        $skipped = [];
        $finished = 0;
        $stopped = null;
        foreach ($games as $game) {
            try {
                $score = isset($game['excluded']) ? null : $this->client->finalFor(
                    $game['sport'], $game['date'], $game['league'], $game['away'], $game['home'], $game['lottery_no']
                );
            } catch (JbotRunBudgetExceeded $e) {
                $stopped = $e->getMessage().' gid='.$game['gid'];
                break;
            }
            if ($score === null) {
                $skip = ['gid' => $game['gid'], 'reason' => $game['excluded'] ?? $this->client->reason()];
                $skipped[] = $skip;
                $onSkip($skip);

                continue;
            }
            array_push($rows, ...$this->predictions($game, $score, $gpt));
            if (++$finished === $limit) {
                break;
            }
        }

        return ['gpt_calls' => $gpt->calls(), 'requested' => $limit, 'finished' => $finished, 'stopped' => $stopped, 'skipped' => $skipped, 'rows' => $rows];
    }

    public function predictions(array $game, array $score, ?GptPickInterpreter $gpt = null): array
    {
        $rows = [];
        $published = $this->expert->forGame($game);
        $context = array_intersect_key($game, array_flip(['home', 'away', 'play_type', 'play_value']));
        foreach ($game['picks'] as $row) {
            $wp = $published[$row['pick_id']] ?? null;
            $text = $wp ?? $row['recommend_pick'];
            $origin = $wp === null ? 'raw' : 'wp';
            $pick = $this->parser->parse($context, $text);
            $status = 'not_needed';
            if (isset($pick['error']) && ! isset($pick['market']) && $gpt !== null) {
                $interpretation = $gpt->interpret($text, $game['league'], $game['away'], $game['home'], $game['play_type'], $game['play_value']);
                $status = $interpretation['status'];
                $pick = $interpretation['pick'] ?? $pick;
            }
            $result = $this->judge->judge($pick, $game['sport'], $score);
            $rows[] = [
                'gid' => $game['gid'], 'lottery_no' => $game['lottery_no'] ?? null, 'pick_id' => $row['pick_id'], 'kind' => $row['kind'],
                'source' => $status === 'interpreted' ? 'gpt' : $origin, 'text_source' => $origin, 'gpt_status' => $status,
                'market' => $pick['market'] ?? '其他', 'period' => $pick['period'] ?? '—',
                'side' => $pick['side'] ?? '—', 'choice' => $pick['choice'] ?? '—', 'line' => $pick['line'] ?? '—',
                'score' => $score['result']['away']['score'].'-'.$score['result']['home']['score'],
                'auto' => $result['state'], 'reason' => $result['reason'],
            ];
        }

        return $rows;
    }
}
