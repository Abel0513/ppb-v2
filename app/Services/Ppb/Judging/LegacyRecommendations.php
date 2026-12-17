<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class LegacyRecommendations
{
    /** Keyset paging; finish each SELECT before waiting on external HTTP. */
    public function games(PDO $pdo, int $before): iterable
    {
        $games = $pdo->prepare('SELECT id, expert_id, lottery_no, fixture_snapshot, play_type, play_value
            FROM pay_schedule WHERE id < ? ORDER BY id DESC LIMIT 30');
        $picks = $pdo->prepare("SELECT id AS pick_id, is_bonus, recommend_pick, short_analysis FROM pay_analyst_pick
            WHERE gid = ? AND is_long = 0 AND recommend_pick IS NOT NULL AND TRIM(recommend_pick) <> '' ORDER BY id");
        do {
            $games->execute([$before]);
            $page = $games->fetchAll();
            foreach ($page as $row) {
                $before = (int) $row['id'];
                $picks->execute([$before]);
                $rows = $picks->fetchAll();
                if (! $rows) {
                    continue;
                }
                $expertId = filter_var($row['expert_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                yield $this->fixture($row) + [
                    'gid' => $before,
                    'expert_id' => $expertId ?: null,
                    'play_type' => (int) $row['play_type'],
                    'play_value' => $row['play_value'] === null ? null : (string) $row['play_value'],
                    'picks' => array_map(static fn ($p) => [
                        'pick_id' => (int) $p['pick_id'],
                        'kind' => (int) $p['is_bonus'] === 1 ? 'bonus' : 'short',
                        'recommend_pick' => $p['recommend_pick'],
                        'short_analysis' => $p['short_analysis'],
                    ], $rows),
                ];
            }
        } while (count($page) === 30);
    }

    /** Keep lottery numbers as strings, including leading zeros. Never borrow another schedule's fixture. */
    public function fixture(array $row): array
    {
        $number = trim((string) ($row['lottery_no'] ?? ''));
        if (! preg_match('/^[0-9]{1,10}$/D', $number) || $number === '8888') {
            return ['excluded' => 'missing or invalid lottery_no'];
        }
        $snapshot = json_decode((string) ($row['fixture_snapshot'] ?? ''), true);
        if (! is_array($snapshot) || ! $snapshot) {
            return ['excluded' => 'missing fixture_snapshot'];
        }

        // A single snapshot belongs to this pay_schedule row. For a collection,
        // require a unique explicit number or an exact number key.
        if (array_is_list($snapshot)) {
            $matches = array_filter($snapshot, static fn ($item) => is_array($item) && self::numberMatches($item, $number));
            if (count($matches) !== 1) {
                return ['excluded' => 'no unique snapshot for lottery_no'];
            }
            $snapshot = reset($matches);
        } elseif (isset($snapshot[$number]) && is_array($snapshot[$number])) {
            $snapshot = $snapshot[$number];
        }
        if (array_key_exists('lottery_no', $snapshot) && ! self::numberMatches($snapshot, $number)) {
            return ['excluded' => 'snapshot lottery_no mismatch'];
        }
        foreach (['league', 'away', 'home'] as $key) {
            if (! is_string($snapshot[$key] ?? null) || trim($snapshot[$key]) === '') {
                return ['excluded' => "missing snapshot $key"];
            }
        }
        $date = $this->taipeiDate($snapshot['game_time'] ?? $snapshot['start'] ?? null);
        if ($date === null) {
            return ['excluded' => 'missing or invalid snapshot start time'];
        }
        $league = $snapshot['league'];
        $sport = config('ppb_schedule.jbot_sport_map.leagues', [])[$league] ?? match ($league) {
            '韓國職籃' => 'BSK', '英超' => 'FTB', default => '',
        };
        if ($sport === '' && is_string($snapshot['sport'] ?? null)) {
            $sport = config('ppb_schedule.jbot_sport_map.sports', [])[$snapshot['sport']] ?? '';
        }

        return ['lottery_no' => $number, 'date' => $date, 'sport' => $sport, 'league' => $league,
            'away' => $snapshot['away'], 'home' => $snapshot['home']];
    }

    private static function numberMatches(array $fixture, string $number): bool
    {
        $value = $fixture['lottery_no'] ?? null;

        return (is_string($value) || is_int($value)) && (string) $value === $number;
    }

    private function taipeiDate(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)?$/D', $value)) {
            return null;
        }
        $zone = new DateTimeZone('Asia/Taipei');
        try {
            $start = new DateTimeImmutable($value, $zone);
        } catch (\DateMalformedStringException) {
            return null;
        }
        if (DateTimeImmutable::getLastErrors() !== false) {
            return null;
        }

        return $start->setTimezone($zone)->format('Y-m-d');
    }
}
