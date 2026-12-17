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

    public function run(iterable $games, int $limit, int $budget, callable $onSkip): array
    {
        $rows = [];
        $this->client->setBudget($budget);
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
            array_push($rows, ...$this->predictions($game, $score));
            if (++$finished === $limit) {
                break;
            }
        }

        return ['requested' => $limit, 'finished' => $finished, 'stopped' => $stopped, 'skipped' => $skipped, 'rows' => $rows];
    }

    public function predictions(array $game, array $score): array
    {
        $rows = [];
        $published = $this->expert->forGame($game);
        $context = array_intersect_key($game, array_flip(['home', 'away', 'play_type', 'play_value']));
        foreach ($game['picks'] as $row) {
            $wp = $published[$row['pick_id']] ?? null;
            $pick = $this->parser->parse($context, $wp ?? $row['recommend_pick']);
            $result = $this->judge->judge($pick, $game['sport'], $score);
            $rows[] = [
                'gid' => $game['gid'], 'lottery_no' => $game['lottery_no'] ?? null, 'pick_id' => $row['pick_id'], 'kind' => $row['kind'],
                'source' => $wp === null ? 'raw' : 'wp',
                'market' => $pick['market'] ?? '其他', 'period' => $pick['period'] ?? '—',
                'side' => $pick['side'] ?? '—', 'choice' => $pick['choice'] ?? '—', 'line' => $pick['line'] ?? '—',
                'score' => $score['result']['away']['score'].'-'.$score['result']['home']['score'],
                'auto' => $result['state'], 'reason' => $result['reason'],
            ];
        }

        return $rows;
    }
}
