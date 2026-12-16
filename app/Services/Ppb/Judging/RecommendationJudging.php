<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

final class RecommendationJudging
{
    public function __construct(
        private readonly JbotScoresClient $client,
        private readonly RecommendationParser $parser,
        private readonly FinalScoreJudge $judge,
    ) {}

    public function run(iterable $games, int $limit, int $budget): array
    {
        $rows = [];
        $this->client->setBudget($budget);
        $skipped = [];
        $finished = 0;
        foreach ($games as $game) {
            $score = $this->client->finalFor($game['sport'], $game['date'], $game['league'], $game['away'], $game['home']);
            if ($score === null) {
                $skipped[] = ['gid' => $game['gid'], 'reason' => $this->client->reason()];

                continue;
            }
            array_push($rows, ...$this->predictions($game, $score));
            if (++$finished === $limit) {
                break;
            }
        }

        return ['requested' => $limit, 'finished' => $finished, 'skipped' => $skipped, 'rows' => $rows];
    }

    public function predictions(array $game, array $score): array
    {
        $rows = [];
        $context = array_intersect_key($game, array_flip(['home', 'away', 'play_type', 'play_value']));
        foreach ($game['picks'] as $row) {
            $pick = $this->parser->parse($context, $row['recommend_pick']);
            $result = $this->judge->judge($pick, $game['sport'], $score);
            $rows[] = [
                'gid' => $game['gid'], 'pick_id' => $row['pick_id'], 'kind' => $row['kind'],
                'market' => $pick['market'] ?? '其他', 'period' => $pick['period'] ?? '—',
                'side' => $pick['side'] ?? '—', 'choice' => $pick['choice'] ?? '—', 'line' => $pick['line'] ?? '—',
                'score' => $score['result']['away']['score'].'-'.$score['result']['home']['score'],
                'auto' => $result['state'], 'reason' => $result['reason'],
            ];
        }

        return $rows;
    }
}
