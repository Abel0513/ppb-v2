<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

final class AgreementReport
{
    public function __construct(
        private readonly RecommendationParser $parser = new RecommendationParser,
        private readonly FinalScoreJudge $judge = new FinalScoreJudge,
    ) {}

    /** Input games are ordered newest first. Manual labels never enter the parser or judge. */
    public function lines(iterable $games): array
    {
        $lines = ['| gid | pick_id | kind | parsed pick | auto | manual | match |', '|---:|---:|---|---|---|---|---|'];
        $counts = [];
        $labels = [1 => '勝', 2 => '敗'];
        foreach ($games as $game) {
            $context = array_intersect_key($game, array_flip(['home', 'away', 'play_type', 'play_value']));
            foreach ($game['picks'] as $row) {
                $pick = $this->parser->parse($context, $row['recommend_pick'] ?? '');
                $result = $this->judge->judge($pick, $game['sport'], $game['jbot']);
                $manual = $labels[$row['is_win'] ?? null] ?? null;
                $auto = $labels[$result['state']] ?? null;
                $valid = $auto !== null && $manual !== null;
                $match = $valid && $auto === $manual;
                $market = $pick['market'] ?? 'unsupported';
                $kind = match ($row['kind']) {
                    'short' => 'short','bonus' => 'bonus',default => 'other'
                };
                $parsed = $pick['description'] ?? $pick['error'] ?? trim(implode(' ', [
                    $pick['period'], $market, $game[$pick['side']] ?? '',
                    in_array($pick['choice'], ['主隊', '客隊'], true) ? '' : $pick['choice'], $pick['line'],
                ]));
                $status = $valid ? ($match ? '✓' : '✗ '.$result['reason']) : ($auto === null ? 'abstain · '.$result['reason'] : 'unjudged');
                $lines[] = sprintf('| %d | %d | %s | %s | %s | %s | %s |', $game['gid'], $row['pick_id'], $kind, $parsed, $auto ?? '—', $manual ?? '—', $status);
                foreach (['overall', $market, $kind, 'play_type '.$game['play_type']] as $key) {
                    $counts[$key] ??= [0, 0, 0];
                    $counts[$key][0] += (int) $match;
                    $counts[$key][1] += (int) $valid;
                    $counts[$key][2] += (int) ! $valid;
                }
            }
        }
        $summary = ['| group | matches / comparable | agreement | excluded |', '|---|---:|---:|---:|'];
        foreach ($counts as $key => [$hits,$total,$skips]) {
            $rate = $total ? sprintf('%.1f%%', 100 * $hits / $total) : 'N/A';
            $summary[] = "| $key | $hits / $total | $rate | $skips |";
        }

        return [...$summary, '', ...$lines];
    }
}
