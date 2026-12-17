<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Ppb\Judging\AgreementReport;
use App\Services\Ppb\Judging\GptPickInterpreter;
use App\Services\Ppb\Judging\RecommendationJudging;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class JbotGptInterpretationTest extends TestCase
{
    private const URL = 'https://api.openai.com/v1/chat/completions';

    private const SPREAD = ['ambiguous' => false, 'market' => '讓分', 'period' => '全場', 'side' => 'away', 'choice' => '客隊', 'line' => '+2.5'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'ppb_line.gpt_api_key' => bin2hex(random_bytes(24)),
            'ppb_schedule.jbot_token' => bin2hex(random_bytes(16)), 'ppb_line.wp_user' => '', 'ppb_line.wp_app_password' => '']);
        Http::preventStrayRequests();
    }

    private function game(): array
    {
        return ['gid' => 741, 'date' => '2026-11-30', 'sport' => 'NBA', 'lottery_no' => '0123',
            'league' => '美國職籃', 'away' => '甲隊', 'home' => '乙隊', 'play_type' => 1, 'play_value' => '-2.5',
            'picks' => [['pick_id' => 1, 'kind' => 'short', 'recommend_pick' => '偏好客方受讓兩分半', 'short_analysis' => '測試短文']]];
    }

    private function finalScore(): array
    {
        return ['status' => 'Final', 'result' => ['away' => ['score' => 101], 'home' => ['score' => 103]]];
    }

    private function completion(array $pick): array
    {
        return ['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($pick, JSON_THROW_ON_ERROR)]]]];
    }

    public function test_only_unknowns_call_gpt_blind_with_the_selected_text_and_php_grades(): void
    {
        $game = $this->game();
        $game['expert_id'] = 9001;
        $game['picks'][] = ['pick_id' => 2, 'kind' => 'bonus', 'recommend_pick' => '推 小分210.5'];
        $game['picks'][] = ['pick_id' => 3, 'kind' => 'short', 'recommend_pick' => '角球大小10.5小'];
        $game['picks'][] = ['pick_id' => 4, 'kind' => 'short', 'recommend_pick' => '推 不讓分 乙隊'];
        $game['picks'][] = ['pick_id' => 5, 'kind' => 'short', 'recommend_pick' => '推 讓分 乙隊-2'];
        Http::fake([
            'https://api.sportsbot.tech/v2/scores*' => Http::response([array_intersect_key($game, array_flip(['league', 'away', 'home'])) + $this->finalScore()]),
            'https://csdatw.com/wp-json/wp/v2/expert/9001*' => Http::response(['id' => 9001, 'type' => 'expert', 'status' => 'publish', 'acf' => [
                '分析師1推薦短文' => '測試短文', '分析師1推薦投注' => '本場選客隊受讓 +2.5',
            ]]),
            self::URL => Http::response($this->completion(self::SPREAD)),
        ]);
        $batch = app(RecommendationJudging::class)->run([$game], 1, 1, fn () => self::fail('skip'));
        self::assertSame(1, $batch['gpt_calls']);
        self::assertSame(['gpt', 'raw', 'raw', 'raw', 'raw'], array_column($batch['rows'], 'source'));
        self::assertSame('wp', $batch['rows'][0]['text_source']);
        self::assertSame([1, 1, null, 1, null], array_column($batch['rows'], 'auto'));
        Http::assertSentCount(3);
        $requests = Http::recorded(fn ($r) => $r->url() === self::URL);
        self::assertCount(1, $requests);
        $request = $requests->first()[0];
        self::assertTrue($request->hasHeader('Authorization'));
        self::assertFalse($request->hasHeader('X-JBot-Token'));
        self::assertSame('json_schema', $request['response_format']['type']);
        self::assertTrue($request['response_format']['json_schema']['strict']);
        self::assertCount(2, $request['messages']);
        self::assertSame(['recommendation' => '本場選客隊受讓 +2.5', 'league' => '美國職籃', 'away' => '甲隊', 'home' => '乙隊', 'play_type' => 1, 'play_value' => '-2.5'],
            json_decode($request['messages'][1]['content'], true));
        self::assertStringNotContainsString('測試短文', json_encode($batch, JSON_UNESCAPED_UNICODE));
    }

    public function test_same_text_different_scores_and_draw_abstention(): void
    {
        $game = $this->game();
        $game['picks'][0]['recommend_pick'] = '客方獨贏';
        $pick = ['market' => '不讓分', 'line' => null] + self::SPREAD;
        Http::fake([self::URL => Http::response($this->completion($pick))]);
        $gpt = new GptPickInterpreter(2);
        $service = app(RecommendationJudging::class);
        $draw = $this->finalScore();
        $draw['result']['home']['score'] = 101;
        $rows = [...$service->predictions($game, $this->finalScore(), $gpt), ...$service->predictions($game, $draw, $gpt)];
        self::assertSame([2, null], array_column($rows, 'auto'));
        self::assertSame(['gpt', 'gpt'], array_column($rows, 'source'));
        self::assertSame(Http::recorded()[0][0]->body(), Http::recorded()[1][0]->body());
        $summary = (new AgreementReport)->lines($rows, [741 => [1 => 2]]);
        self::assertContains('source gpt | 1/1 | 100.00% | 1 | 0 | 0/2', $summary);
        Http::assertSentCount(2);
    }

    public function test_valid_total_and_period_team_total_use_php_box_scores(): void
    {
        $game = $this->game();
        $game['picks'][0]['recommend_pick'] = '看好總得分超過 202.5';
        $game['picks'][] = ['pick_id' => 2, 'kind' => 'bonus', 'recommend_pick' => '首節主隊得分低於 25.5'];
        $final = $this->finalScore();
        $final['result']['home']['box'] = [27, 24, 24, 28];
        $final['result']['away']['box'] = [20, 25, 25, 31];
        Http::fake([self::URL => Http::sequence()
            ->push($this->completion(['market' => '大小', 'side' => null, 'choice' => '大分', 'line' => '202.5'] + self::SPREAD))
            ->push($this->completion(['market' => '單隊總分', 'period' => '第一節', 'side' => 'home', 'choice' => '小分', 'line' => '25.5'] + self::SPREAD))]);
        $rows = app(RecommendationJudging::class)->predictions($game, $final, new GptPickInterpreter(2));
        self::assertSame(['gpt', 'gpt'], array_column($rows, 'source'));
        self::assertSame([1, 2], array_column($rows, 'auto'));
        Http::assertSentCount(2);
    }

    public static function invalid(): array
    {
        return [
            [['ambiguous' => true]],
            [['side' => 'home']],
            [['market' => '角球']],
            [['period' => '下半場']],
            [['line' => '+4.5']],
            [['line' => '+2.25']],
            [['line' => 2.5]],
            [['winner' => 'away']],
            [['market' => '不讓分']],
            [['market' => '大小', 'choice' => '大分', 'line' => '2.5']],
        ];
    }

    #[DataProvider('invalid')]
    public function test_rejects_ambiguous_invalid_or_unsubstantiated_output(array $change): void
    {
        Http::fake([self::URL => Http::response($this->completion($change + self::SPREAD))]);
        $row = app(RecommendationJudging::class)->predictions($this->game(), $this->finalScore(), new GptPickInterpreter(1))[0];
        self::assertNull($row['auto']);
        self::assertSame('raw', $row['source']);
        self::assertSame(isset($change['ambiguous']) ? 'ambiguous' : 'invalid', $row['gpt_status']);
        Http::assertSentCount(1);
    }

    public function test_failures_consume_budget_once_across_games_and_do_not_leak(): void
    {
        $game = $this->game();
        $next = ['gid' => 740, 'away' => '丙隊'] + $game;
        $games = [$game, $next];
        $next['picks'][] = ['pick_id' => 2, 'kind' => 'bonus', 'recommend_pick' => '本場小於 210.5'];
        $next['picks'][] = ['pick_id' => 3, 'kind' => 'short', 'recommend_pick' => '推 小分210.5'];
        Http::fake([
            'https://api.sportsbot.tech/v2/scores*' => Http::response(array_map(fn ($g) => array_intersect_key($g, array_flip(['league', 'away', 'home'])) + $this->finalScore(), $games)),
            self::URL => Http::sequence()->push('private error', 429, ['X-Private' => 'private header'])
                ->push(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => 'bad json']]]]),
        ]);
        $batch = app(RecommendationJudging::class)->run([$game, $next], 2, 1, fn () => self::fail('skip'), 2);
        self::assertSame(2, $batch['gpt_calls']);
        self::assertSame(['http_429', 'invalid', 'cap', 'not_needed'], array_column($batch['rows'], 'gpt_status'));
        self::assertSame([null, null, null, 1], array_column($batch['rows'], 'auto'));
        self::assertStringNotContainsString('private', json_encode($batch));
        $lines = (new AgreementReport)->lines($batch['rows'], [741 => [1 => 1], 740 => [1 => 2, 2 => 1, 3 => 1]]);
        self::assertContains('GPT attempts | 0/0 | N/A | 2 | 0 | 0/2', $lines);
        self::assertContains('source gpt | 0/0 | N/A | 0 | 0 | 0/0', $lines);
        Http::assertSentCount(3);
    }

    public function test_zero_and_missing_credentials_never_send_and_bad_budget_is_invalid(): void
    {
        $service = app(RecommendationJudging::class);
        self::assertSame('disabled', $service->predictions($this->game(), $this->finalScore(), new GptPickInterpreter(0))[0]['gpt_status']);
        config(['ppb_line.gpt_api_key' => '']);
        self::assertSame('no_key', $service->predictions($this->game(), $this->finalScore(), new GptPickInterpreter(20))[0]['gpt_status']);
        $this->artisan('ppb:jbot-judge --dry-run --max-gpt-calls=-1')->assertExitCode(2);
        Http::assertNothingSent();
    }
}
