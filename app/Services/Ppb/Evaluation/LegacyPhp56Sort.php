<?php

declare(strict_types=1);

namespace App\Services\Ppb\Evaluation;

/** PHP-5.6.40/Zend/zend_qsort.c::zend_qsort_r, element size=1.
 * ADM:2738–2743: deliberately reproduce the old unstable usort; NOT a bug.
 * Do not stabilize equal comparisons or introduce an id tie-breaker here.
 */
final class LegacyPhp56Sort
{
    public static function usort(array $items, callable $cmp): array
    {
        $a = array_values($items);
        $n = count($a);
        if ($n < 2) return $a;
        $stack = [[0, $n - 1]];
        while ($stack) {
            [$begin, $end] = array_pop($stack);
            while ($begin < $end) {
                $offset = ($end - $begin) >> 1;
                [$a[$begin], $a[$begin + $offset]] = [$a[$begin + $offset], $a[$begin]];
                $seg1 = $begin + 1;
                $seg2 = $end;
                while (true) {
                    while ($seg1 < $seg2 && $cmp($a[$begin], $a[$seg1]) > 0) $seg1++;
                    while ($seg2 >= $seg1 && $cmp($a[$seg2], $a[$begin]) > 0) $seg2--;
                    if ($seg1 >= $seg2) break;
                    [$a[$seg1], $a[$seg2]] = [$a[$seg2], $a[$seg1]];
                    $seg1++;
                    $seg2--;
                }
                [$a[$begin], $a[$seg2]] = [$a[$seg2], $a[$begin]];
                if (($seg2 - $begin) <= ($end - $seg2)) {
                    if ($seg2 + 1 < $end) $stack[] = [$seg2 + 1, $end];
                    $end = $seg2 - 1;
                } else {
                    if ($seg2 - 1 > $begin) $stack[] = [$begin, $seg2 - 1];
                    $begin = $seg2 + 1;
                }
            }
        }
        return $a;
    }
}
