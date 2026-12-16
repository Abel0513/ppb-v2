<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use PDO;

final class LegacyRecommendations
{
    /** Keyset paging; finish each SELECT before waiting on external HTTP. */
    public function games(PDO $pdo, int $before): iterable
    {
        $games = $pdo->prepare('SELECT id, recommended_time, matchup, fixture_snapshot, play_type, play_value
            FROM pay_schedule WHERE id < ? AND recommended_time <= ? ORDER BY id DESC LIMIT 30');
        $picks = $pdo->prepare("SELECT id AS pick_id, is_bonus, recommend_pick FROM pay_analyst_pick
            WHERE gid = ? AND is_long = 0 AND recommend_pick IS NOT NULL AND TRIM(recommend_pick) <> '' ORDER BY id");
        $cutoff = now('Asia/Taipei')->toDateTimeString();
        do {
            $games->execute([$before, $cutoff]);
            $page = $games->fetchAll();
            foreach ($page as $row) {
                $before = (int) $row['id'];
                $picks->execute([$before]);
                $rows = $picks->fetchAll();
                if (! $rows) {
                    continue;
                }
                $teams = $this->teams($row);
                $sport = config('ppb_schedule.jbot_sport_map.leagues', [])[$teams['league']] ?? match ($teams['league']) {
                    '韓國職籃' => 'BSK','英超' => 'FTB',default => '',
                };
                yield $teams + [
                    'gid' => $before, 'date' => substr($row['recommended_time'], 0, 10), 'sport' => $sport,
                    'play_type' => (int) $row['play_type'], 'play_value' => $row['play_value'] === null ? null : (string) $row['play_value'],
                    'picks' => array_map(static fn ($p) => ['pick_id' => (int) $p['pick_id'], 'kind' => (int) $p['is_bonus'] === 1 ? 'bonus' : 'short',
                        'recommend_pick' => $p['recommend_pick']], $rows),
                ];
            }
        } while (count($page) === 30);
    }

    private function teams(array $row): array
    {
        $fixture = json_decode((string) $row['fixture_snapshot'], true);
        $empty = ['league' => '', 'away' => '', 'home' => ''];
        if (is_array($fixture) && ! array_diff_key($empty, $fixture)) {
            $teams = array_intersect_key($fixture, $empty);

            return count(array_filter($teams, 'is_string')) === 3 ? $teams : $empty;
        }
        if (! preg_match('/^(\S+)\s+([^\s@]+)\s*@\s*([^@]+)$/uD', trim($row['matchup'] ?? ''), $m)) {
            return $empty;
        }

        return ['league' => $m[1], 'away' => $m[2], 'home' => $m[3]];
    }
}
