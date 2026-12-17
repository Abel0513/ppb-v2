<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use PDO;

/** Second process only. No parser, network call, or score computation. */
final class AgreementReport
{
    public function answers(PDO $pdo, array $rows): array
    {
        $answers = [];
        $query = $pdo->prepare('SELECT id, is_win FROM pay_analyst_pick WHERE gid = ? AND is_long = 0');
        foreach (array_unique(array_column($rows, 'gid')) as $gid) {
            $query->execute([$gid]);
            foreach ($query as $pick) {
                $answers[(int) $gid][(int) $pick['id']] = (int) $pick['is_win'];
            }
        }

        return $answers;
    }

    public function lines(array $rows, array $answers): array
    {
        $counts = [];
        $incomplete = [];
        $details = [];
        $mismatches = 0;
        foreach ($rows as $row) {
            $source = $row['source'] ?? 'raw';
            $textSource = $row['text_source'] ?? $source;
            $gptAttempt = ! in_array($row['gpt_status'] ?? 'not_needed', ['not_needed', 'disabled', 'cap', 'no_key'], true);
            $manual = $answers[$row['gid']][$row['pick_id']] ?? null;
            $judged = in_array($manual, [1, 2], true);
            $auto = $row['auto'];
            $valid = $judged && in_array($auto, [1, 2], true);
            $match = $valid && $auto === $manual;
            if (! $judged) {
                $incomplete[$row['gid']] = true;
            }
            if (! $match) {
                $status = $valid ? 'MISMATCH' : ($judged ? 'ABSTAIN' : 'UNJUDGED');
                $mismatches += (int) $valid;
                $details[] = $status.' '.PredictionFile::describe($row).' manual='.($judged ? $manual : '—');
            }
            $groups = ['overall', 'market '.$row['market'], $row['kind'], 'source '.$source];
            if ($gptAttempt) {
                $groups[] = 'GPT attempts';
            }
            foreach ($groups as $key) {
                $counts[$key] ??= [0, 0, 0, 0, 0];
                $counts[$key][0] += (int) $match;
                $counts[$key][1] += (int) $valid;
                $counts[$key][2] += (int) ($judged && ! $valid);
                $counts[$key][3] += (int) ! $judged;
                $counts[$key][4] += (int) ($textSource === 'wp');
            }
        }
        $counts['source gpt'] ??= [0, 0, 0, 0, 0];
        $counts['GPT attempts'] ??= [0, 0, 0, 0, 0];
        $summary = ['group | matched/comparable | agreement | abstained | unjudged/missing | text source (wp/raw)'];
        foreach ($counts as $key => [$hits,$total,$skips,$missing,$wp]) {
            $rate = $total ? sprintf('%.2f%%', 100 * $hits / $total) : 'N/A';
            $raw = $total + $skips + $missing - $wp;
            $summary[] = "$key | $hits/$total | $rate | $skips | $missing | $wp/$raw";
        }
        $games = count(array_unique(array_column($rows, 'gid')));
        $summary[] = 'Fully manually judged games='.($games - count($incomplete))."/$games; mismatches=$mismatches";

        return [...$summary, ...$details];
    }
}
