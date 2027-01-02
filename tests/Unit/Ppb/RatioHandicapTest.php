<?php

namespace Tests\Unit\Ppb;

use App\Services\Ppb\Judging\FinalScoreJudge;
use App\Services\Ppb\Judging\RecommendationParser;
use App\Services\Ppb\Judging\ScoreComparison;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RatioHandicapTest extends TestCase
{
    public static function ownerPicks(): array
    {
        return [
            ['推 讓分1：0 拉齊歐', 1],
            ['推 讓分1：0，和局', 2],
            ['推 讓分1:0，和局1:0', 2],
            ['推 讓分1：0 國際米蘭1：0', 2],
            ['推 讓分1:0，國際米蘭1:0', 2],
        ];
    }

    #[DataProvider('ownerPicks')]
    public function test_g66_owner_verbatim_recommendations(string $text, int $expected): void
    {
        $pick = (new RecommendationParser)->parse(['play_type' => 1, 'play_value' => '1:0', 'away' => '拉齊歐', 'home' => '國際米蘭'], $text);
        self::assertArrayNotHasKey('error', $pick);
        foreach (['FTB', 'ICE'] as $sport) {
            self::assertSame($expected, (new FinalScoreJudge)->judge($pick, $sport, ['status' => 'Final', 'regulation' => ['away' => 2, 'home' => 1], 'result' => ['away' => ['score' => 2], 'home' => ['score' => 1]]])['state']);
        }
    }

    public function test_g1_explicit_ratio_on_a_total_or_numeric_handicap_market(): void
    {
        $teams = ['away' => '狼隊', 'home' => '米爾沃'];
        $score = ['status' => 'Final', 'result' => ['away' => ['score' => 0], 'home' => ['score' => 2]]];
        foreach ([[3, '2.5'], [1, '-1.5']] as [$type, $value]) {
            $game = $teams + ['play_type' => $type, 'play_value' => $value];
            foreach (['推 讓分0：1 米爾沃', '推 讓分0:1 米爾沃'] as $text) {
                $pick = (new RecommendationParser)->parse($game, $text);
                self::assertSame(['period' => '全場', 'market' => '比分格式讓分', 'line' => '0:1',
                    'side' => 'home', 'choice' => '主隊'], $pick);
                self::assertSame(['state' => 1, 'reason' => '比分格式讓分加後 0:3，主隊'],
                    (new FinalScoreJudge)->judge($pick, 'FTB', $score));
            }
        }
    }

    public function test_conflicting_game_or_repeated_ratios_are_rejected(): void
    {
        $game = ['away' => '狼隊', 'home' => '米爾沃'];
        foreach ([[1, '1：0', '推 讓分0:1 米爾沃'], [3, '2.5', '推 讓分0：1 米爾沃1:0']] as [$type, $value, $text]) {
            $pick = (new RecommendationParser)->parse($game + ['play_type' => $type, 'play_value' => $value], $text);
            self::assertSame('推薦讓分與場次盤口不一致', $pick['error']);
        }
    }

    public static function historicalScores(): array
    {
        // Owner-supplied stored outcomes; choices are home, away, draw respectively.
        return [
            'G40 Senegal@France' => ['1:0', 3, 1, [1, 2, 2]],
            'G13 Seattle@Toluca' => ['1:0', 3, 0, [1, 2, 2]],
            'G17 Spain@Croatia' => ['0:2', 1, 2, [1, 2, 2]],
            'G46 Moldova@Faroe' => ['1:0', 1, 0, [2, 2, 1]],
            'legacy 593 Arsenal@Bayern' => ['1:0', 2, 2, [2, 1, 2]],
        ];
    }

    #[DataProvider('historicalScores')]
    public function test_five_verified_old_matches_use_three_way_integer_additions(string $line, int $home, int $away, array $expected): void
    {
        foreach (['主隊', '客隊', '和局'] as $i => $choice) {
            self::assertSame($expected[$i], (new ScoreComparison)->ratio($choice, $line, $home, $away)['state']);
        }
    }

    public static function invalidPicks(): array
    {
        return [
            ['2:0', '推 讓分1：0 拉齊歐'],
            ['1:0', '推 讓分1：0 國際米蘭2：0'],
            ['1:0', '推 讓分1：0'],
            ['1:0', '推 讓分1：0 拉齊歐國際米蘭'],
            ['1:0', '推 讓分1：0，和局拉齊歐'],
            ['1:0', '推 上半場讓分1：0 拉齊歐'],
            ['1.5:0', '推 讓分1：0 拉齊歐'],
            ['1:0', '推 讓分1.5:0 拉齊歐'],
        ];
    }

    #[DataProvider('invalidPicks')]
    public function test_mismatched_or_unclear_ratio_is_not_sent_to_generic_interpretation(string $line, string $text): void
    {
        $pick = (new RecommendationParser)->parse(['play_type' => 1, 'play_value' => $line, 'away' => '拉齊歐', 'home' => '國際米蘭'], $text);
        self::assertArrayHasKey('error', $pick);
        self::assertSame('比分格式讓分', $pick['market']);
        self::assertNull((new FinalScoreJudge)->judge($pick, 'FTB', [])['state']);
    }

    public function test_fullwidth_digits_and_repeated_identical_ratios_do_not_change_the_choice(): void
    {
        $pick = (new RecommendationParser)->parse(['play_type' => 1, 'play_value' => '１：０', 'away' => '拉齊歐', 'home' => '國際米蘭'], '推 讓分１：０ 國際米蘭１：０');
        self::assertSame('1:0', $pick['line']);
        self::assertSame('home', $pick['side']);
        self::assertNull((new FinalScoreJudge)->judge($pick, 'NBA', ['status' => 'Final', 'result' => ['home' => ['score' => 1], 'away' => ['score' => 2]]])['state']);
        self::assertNull((new ScoreComparison)->compare(1,'主隊','-1',3,2)['state']); // Ordinary push policy stays unchanged.
    }
}
