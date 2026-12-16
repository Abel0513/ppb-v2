<?php

declare(strict_types=1);

namespace Tests\Unit\Ppb;

use App\Services\Ppb\Judging\AgreementReport;
use App\Services\Ppb\Judging\ScoreComparison;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScoreComparisonTest extends TestCase
{
    public static function cases(): array
    {
        return [
            [1, '主隊', '-1.5', 3, 2, 2],
            [1, '客隊', '-1.50', 3, 2, 1],
            [1, '客隊', '+1.5', 2, 3, 2],
            [1, '主隊', '+1.5', 2, 3, 1],
            [1, '主隊', '-1', 3, 2, null],
            [1, '主隊', null, 3, 2, null],
            [1, '主隊', '0.25', 3, 2, null],
            [2, '主隊', null, 2, 1, 1],
            [2, '客隊', null, 2, 1, 2],
            [2, '和局', null, 1, 1, 1],
            [2, '和局', null, 2, 1, 2],
            [2, '主隊', null, 1, 1, null],
            [2, '主不敗', null, 1, 1, null],
            [3, '大分', '2.5', 2, 1, 1],
            [3, '小分', '2.5', 2, 1, 2],
            [3, '小分', '3', 2, 1, null],
            [3, '大分', '2.5', -1, 1, null],
        ];
    }

    #[DataProvider('cases')]
    public function test_comparison($play, $choice, $line, $home, $away, $expected): void
    {
        self::assertSame($expected, (new ScoreComparison)->compare($play, $choice, $line, $home, $away)['state']);
    }

    public function test_only_comparable_picks_count_and_raw_text_never_appears(): void
    {
        $lines = (new AgreementReport(new ScoreComparison))->lines([['home' => 2, 'away' => 1, 'picks' => [
            ['play' => 2, 'choice' => '主隊', 'line' => null, 'manual' => 1],
            ['play' => 3, 'choice' => '小分', 'line' => '2.5', 'manual' => 1],
            ['play' => 3, 'choice' => 'private text', 'line' => null, 'manual' => 2],
        ]]]);
        self::assertContains('overall 1/2 50.0% skipped=1', $lines);
        self::assertContains('大小 0/1 0.0% skipped=1', $lines);
        self::assertStringContainsString('mismatch 小分 margin -0.5', $lines[2]);
        self::assertStringNotContainsString('private text', implode(' ',$lines));
    }
}
