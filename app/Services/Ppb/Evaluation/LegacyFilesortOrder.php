<?php

declare(strict_types=1);

namespace App\Services\Ppb\Evaluation;

/** MySQL 5.7.44 sql/filesort.cc rowid mode: key=(recommended_time, 4-byte LE ref).
 * Owner amendment 2: the current wide legacy InnoDB table uses this mode.
 * This is SQL input ordering, NOT the final PHP 5.6 unstable usort.
 */
final class LegacyFilesortOrder
{
    public static function sort(array $items): array
    {
        $rows = array_values($items);
        usort($rows, fn ($a, $b) => $a['recommended_time'] <=> $b['recommended_time']);
        $start = 0;
        while ($start < count($rows)) {
            $end = $start + 1;
            while ($end < count($rows) && $rows[$end]['recommended_time'] === $rows[$start]['recommended_time']) $end++;
            // No invented legacy/native precedence: preserve their existing slots
            // within a timestamp, sorting each source only by its proven own key.
            foreach ([true, false] as $legacy) {
                $positions = $group = [];
                for ($i = $start; $i < $end; $i++) {
                    if (($rows[$i]['_source_type'] === 'legacy') === $legacy) {
                        $positions[] = $i;
                        $group[] = $rows[$i];
                    }
                }
                usort($group, static function ($a, $b) use ($legacy): int {
                    if (!$legacy) return (int) $a['_source_id'] <=> (int) $b['_source_id'];
                    foreach ([$a, $b] as $row) {
                        if ($row['_source_id'] < 1 || $row['_source_id'] > 0xffffffff) {
                            throw new \RuntimeException('LEGACY_FILESORT_ID_OUT_OF_RANGE');
                        }
                    }
                    // strcmp is byte comparison, including NUL bytes; not numeric-string comparison.
                    return strcmp(pack('V', (int) $a['_source_id']), pack('V', (int) $b['_source_id']));
                });
                foreach ($positions as $i => $position) $rows[$position] = $group[$i];
            }
            $start = $end;
        }
        return $rows;
    }
}
