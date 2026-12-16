<?php
namespace Tests\Feature;

use App\Services\Ppb\Evaluation\LegacyReader;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Analyst list: one scan of old picks / rating history must equal the per-analyst reads. */
class AnalystListReaderBatchTest extends TestCase
{
    private function reader(array $picks, array $ratings, array &$calls, bool $denyScan = false): LegacyReader
    {
        return new class($picks, $ratings, $calls, $denyScan) extends LegacyReader {
            public array $callsRef;
            public function __construct(private array $picks, private array $ratings, array &$calls, private bool $denyScan) { $this->callsRef = &$calls; }
            public function query(array $q): array
            {
                $this->callsRef[] = $q;
                $rows = $q['table'] === 'pay.pay_analyst_pick' ? $this->picks : $this->ratings;
                $scan = !array_filter($q['filters'], fn ($f) => in_array($f['column'], ['analyst_name', 'analyst_id'], true));
                if ($scan && $this->denyScan) throw new \RuntimeException('SELECT_COLUMNS_DENIED');
                foreach ($q['filters'] as $f) {
                    $rows = array_values(array_filter($rows, function ($r) use ($f) {
                        $v = $r[$f['column']]; $w = $f['value'];
                        return match ($f['op']) { '=' => (string) $v === (string) $w, '>=' => $v >= $w, '<=' => $v <= $w, '>' => $v > $w, '<' => $v < $w };
                    }));
                }
                $rows = array_slice($rows, $q['offset'], $q['limit']);
                $rows = array_map(fn ($r) => array_intersect_key($r, array_flip($q['columns'])), $rows);
                return ['rows' => $rows];
            }
        };
    }

    private function perAnalyst(LegacyReader $reader, string $method, array $ids): array
    {
        $m = new \ReflectionMethod(LegacyReader::class, $method === 'availableMonths' ? 'availableMonthsForAnalyst' : 'ratingHistoryForAnalyst');
        $out = [];
        foreach ($ids as $id) $out[$id] = $m->invoke($reader, $id);
        return $out;
    }

    public static function datasets(): array
    {
        return ['small' => [false], 'scan denied' => [true]];
    }

    #[DataProvider('datasets')]
    public function test_available_months_scan_matches_per_analyst_reads_with_fewer_reader_calls(bool $denyScan): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'Asia/Taipei'));
        $picks = []; $id = 1;
        // Analysts 2..8 with picks spread over the window, plus analyst 99 outside the list.
        foreach ([2, 3, 4, 5, 6, 7, 8, 99] as $a) {
            foreach (['2026-05-20', '2026-06-03', '2026-07-15', '2026-09-01', '2026-10-10', '2026-11-11', '2026-12-02', '2026-04-30'] as $k => $d) {
                if (($a + $k) % 3 === 0) continue;
                for ($n = 0; $n < ($a === 4 ? 9 : 2); $n++) $picks[] = ['id' => $id++, 'analyst_name' => (string) $a, 'recommended_time' => $d.' 12:00:00'];
            }
        }
        $ids = [2, 3, 4, 5, 6, 7, 8, 9];
        $calls = []; $ref = $this->reader($picks, [], $calls);
        $expected = $this->perAnalyst($ref, 'availableMonths', $ids);
        $refCalls = count($calls);

        $calls = []; $reader = $this->reader($picks, [], $calls, $denyScan);
        $actual = [];
        foreach ($ids as $id) $actual[$id] = $reader->availableMonths($id);
        self::assertSame($expected, $actual);
        self::assertNotSame([], $expected[4]);
        if ($denyScan) self::assertGreaterThanOrEqual($refCalls, count($calls));
        else self::assertLessThan($refCalls, count($calls));
    }

    #[DataProvider('datasets')]
    public function test_rating_history_scan_matches_per_analyst_reads_with_fewer_reader_calls(bool $denyScan): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'Asia/Taipei'));
        $ratings = [];
        foreach ([2, 3, 5, 7, 99] as $a) foreach (['2026-03', '2026-06', '2026-09', '2026-11', '2026-12', '2027-01'] as $m) {
            $ratings[] = ['analyst_id' => $a, 'rating_month' => $m, 'rating_level' => ($a + (int) substr($m, 5)) % 4];
        }
        $ids = [2, 3, 4, 5, 6, 7];
        $calls = []; $ref = $this->reader([], $ratings, $calls);
        $expected = $this->perAnalyst($ref, 'ratingHistory', $ids);
        $refCalls = count($calls);

        $calls = []; $reader = $this->reader([], $ratings, $calls, $denyScan);
        $actual = [];
        foreach ($ids as $id) $actual[$id] = $reader->ratingHistory($id);
        self::assertSame($expected, $actual);
        self::assertNotSame([], $expected[3]);
        self::assertSame([], $expected[4]);
        if ($denyScan) self::assertGreaterThanOrEqual($refCalls, count($calls));
        else self::assertLessThan($refCalls, count($calls));
    }

    public function test_invalid_rating_rows_still_raise_the_original_error_only_for_the_analyst_read(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'Asia/Taipei'));
        $ratings = [['analyst_id' => 2, 'rating_month' => '2026-10', 'rating_level' => 1], ['analyst_id' => 3, 'rating_month' => '2026-00', 'rating_level' => 1]];
        $calls = []; $reader = $this->reader([], $ratings, $calls);
        self::assertSame([$ratings[0]], $reader->ratingHistory(2));
        $thrown = null;
        try { $reader->ratingHistory(3); } catch (\RuntimeException $e) { $thrown = $e->getMessage(); }
        self::assertSame('RATING_HISTORY_SCOPE_INVALID', $thrown);
    }
}
