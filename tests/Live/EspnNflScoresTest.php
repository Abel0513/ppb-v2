<?php

namespace Tests\Live;

use App\Services\Ppb\Judging\EspnNflScores;
use App\Services\Ppb\Judging\FinalScoreJudge;
use App\Services\Ppb\Judging\RecommendationParser;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Read-only. Expected scores are assertions only. No HTTP fakes, database or credentials. */
final class EspnNflScoresTest extends TestCase
{
    public static function games(): array
    {
        return [
            'G71' => ['2026-12-25T01:15Z', '休士頓德州人', '費城老鷹', 17, 13],
            'G74' => ['2026-12-26T01:15Z', '洛杉磯公羊', '西雅圖海鷹', 13, 20],
            'G80' => ['2026-12-27T21:25Z', '舊金山四九人', '堪薩斯酋長', 9, 20],
        ];
    }

    #[DataProvider('games')]
    public function test_real_scoreboard(string $kickoff, string $away, string $home, int $awayScore, int $homeScore): void
    {
        if (getenv('PPB_RUN_LIVE_ESPN') !== '1') {
            self::markTestSkipped('Opt in with PPB_RUN_LIVE_ESPN=1');
        }
        $this->travelTo(CarbonImmutable::parse('2026-12-28 20:00', 'Asia/Taipei'));
        $game = compact('away', 'home') + ['play_type' => 2, 'play_value' => null];
        $event = (new EspnNflScores)->lookup($game, CarbonImmutable::parse($kickoff));
        self::assertArrayNotHasKey('error', $event, $event['error'] ?? '');
        self::assertSame('Final', $event['score']['status']);
        self::assertSame($awayScore, $event['score']['result']['away']['score']);
        self::assertSame($homeScore, $event['score']['result']['home']['score']);
        // A control pick checks orientation. This is not a production analyst submission.
        $pick = (new RecommendationParser)->parse($game, "推 不讓分 $away");
        $decision = (new FinalScoreJudge)->judge($pick, 'NFL', $event['score']);
        self::assertSame($awayScore > $homeScore ? 1 : 2, $decision['state']);
    }
}
