<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Ppb\Judging\FinalScoreJudge;
use App\Services\Ppb\Judging\GptPickInterpreter;
use App\Services\Ppb\Judging\RecommendationJudging;
use App\Services\Ppb\Judging\RecommendationParser;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class JbotSoccerMarketTest extends TestCase
{
    private const BOTH = ['ambiguous' => false, 'period' => '全場', 'market' => '兩隊是否都進球', 'side' => null, 'choice' => '是', 'line' => null];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ppb_line.gpt_api_key' => bin2hex(random_bytes(16))]);
        Http::preventStrayRequests();
    }

    private function score(int $away, int $home): array
    {
        return ['status' => 'Final', 'result' => ['away' => ['score' => $away], 'home' => ['score' => $home]]];
    }

    public static function outcomes(): array
    {
        return [
            ['推 兩隊是否都進球：是', 1, 1, 1],
            ['推 兩隊是否都進球，是', 0, 2, 2],
            ['推薦 全場 兩隊是否都進球: 是', 2, 0, 2],
            ['兩隊是否都進球,是', 0, 0, 2],
            ['推 兩隊是否都進球：否', 0, 0, 1],
            ['推 兩隊是否都進球，否', 2, 1, 2],
            ['推 兩隊是否都進球:否', 0, 1, 1],
            ['全場兩隊是否都進球,否', 1, 0, 1],
        ];
    }

    #[DataProvider('outcomes')]
    public function test_full_time_from_jbot_only(string $text, int $away, int $home, int $expected): void
    {
        $pick = (new RecommendationParser)->parse(['play_type' => 1, 'play_value' => '1：0'], $text);
        self::assertSame('兩隊是否都進球', $pick['market']);
        $score = $this->score($away, $home);
        $judge = new FinalScoreJudge;
        self::assertSame($expected, $judge->judge($pick, 'FTB', $score)['state']);
        self::assertNull($judge->judge($pick, 'NBA', $score)['state']);
        self::assertNull($judge->judge($pick, 'FTB', ['status' => 'Live'] + $score)['state']);
        self::assertNull($judge->judge($pick, 'FTB', $this->score(-1, 0))['state']);
        self::assertNull($judge->judge(['period' => '上半場'] + $pick, 'FTB', $score)['state']);
    }

    public function test_owner_lines_use_no_gpt_and_ratio_never_becomes_a_signed_line(): void
    {
        $cases = [
            [741, '1060', '皇家馬德里', '兵工廠', [...array_fill(0, 5, '推 讓分 皇家馬德里1：0'), '推 兩隊是否都進球：是']],
            [749, '1186', '里茲聯', '利物浦', ['推 兩隊是否都進球，是']],
            [747, '1035', '沙爾克04', '漢堡', ['推 讓分0:1，漢堡0:1']],
        ];
        $gpt = new GptPickInterpreter(20);
        $service = app(RecommendationJudging::class);
        $rows = [];
        // Recommendations supplied by owner. Scores and pick IDs are synthetic.
        foreach ($cases as [$gid,$number,$away,$home,$lines]) {
            $picks = [];
            foreach ($lines as $index => $line) {
                $picks[] = ['pick_id' => $index + 1, 'kind' => $index === count($lines) - 1 ? 'bonus' : 'short', 'recommend_pick' => $line];
            }
            $game = compact('gid', 'away', 'home', 'picks') + ['lottery_no' => $number, 'league' => '足球', 'sport' => 'FTB', 'play_type' => 1, 'play_value' => '1:0'];
            array_push($rows, ...$service->predictions($game, $this->score(2, 1), $gpt));
        }
        self::assertSame([null, null, null, null, null, 1, 1, null], array_column($rows, 'auto'));
        self::assertSame(6, array_count_values(array_column($rows, 'market'))['比分格式']);
        self::assertSame(0, $gpt->calls());
        Http::assertNothingSent();
    }

    public function test_gpt_interprets_other_wording_without_scores_and_rejects_invalid_fields(): void
    {
        $responses = [self::BOTH, ['choice' => '否'] + self::BOTH, ['choice' => '大分'] + self::BOTH,
            ['side' => 'home'] + self::BOTH, ['line' => '1.5'] + self::BOTH, ['period' => '上半場'] + self::BOTH];
        $sequence = Http::fakeSequence('https://api.openai.com/v1/chat/completions');
        foreach ($responses as $response) {
            $sequence->push(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($response)]]]]);
        }
        $gpt = new GptPickInterpreter(6);
        $judge = new FinalScoreJudge;
        foreach ($responses as $i => $response) {
            $text = $i === 1 ? 'BTTS No' : 'BTTS Yes';
            $result = $gpt->interpret($text, '英超', '里茲聯', '利物浦', 1, '0:1');
            if ($i < 2) {
                self::assertSame('interpreted', $result['status']);
                self::assertSame($i === 0 ? 2 : 1, $judge->judge($result['pick'], 'FTB', $this->score(0, 3))['state']);
            } else {
                self::assertSame('invalid', $result['status']);
            }
        }
        $request = Http::recorded()->first()[0];
        $properties = $request['response_format']['json_schema']['schema']['properties'];
        self::assertContains('兩隊是否都進球', $properties['market']['enum']);
        self::assertContains('是', $properties['choice']['enum']);
        self::assertContains('否', $properties['choice']['enum']);
        self::assertSame(['recommendation' => 'BTTS Yes', 'league' => '英超', 'away' => '里茲聯', 'home' => '利物浦', 'play_type' => 1, 'play_value' => '0:1'],
            json_decode($request['messages'][1]['content'],true));
    }
}
