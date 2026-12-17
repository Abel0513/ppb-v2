<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Ppb\Judging\AgreementReport;
use App\Services\Ppb\Judging\RecommendationJudging;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class JbotExpertReadTest extends TestCase
{
    private const POST = 'https://csdatw.com/wp-json/wp/v2/expert/9001';

    private const ACF = 'https://csdatw.com/wp-json/acf/v3/expert/9001';

    private const META = ['id' => 9001, 'type' => 'expert', 'status' => 'publish'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['ppb_line.wp_user' => '', 'ppb_line.wp_app_password' => '']);
    }

    private function game(): array
    {
        return [
            'gid' => 700, 'expert_id' => 9001, 'lottery_no' => '0123', 'sport' => 'NBA', 'date' => '2026-11-26',
            'league' => '美國職籃', 'home' => '波特蘭拓荒者', 'away' => '聖安東尼奧馬刺', 'play_type' => 1, 'play_value' => '-1.5',
            'picks' => [
                ['pick_id' => 10, 'kind' => 'short', 'short_analysis' => '第一段 & 結論', 'recommend_pick' => '原稿甲'],
                ['pick_id' => 11, 'kind' => 'short', 'short_analysis' => '第二段', 'recommend_pick' => '推 拓荒者-1.5'],
                ['pick_id' => 12, 'kind' => 'bonus', 'short_analysis' => '加碼稿', 'recommend_pick' => '推 小分220.5'],
            ],
        ];
    }

    private function finalScore(): array
    {
        return ['status' => 'Final', 'result' => ['away' => ['score' => 100], 'home' => ['score' => 104]]];
    }

    public function test_blind_run_matches_reordered_seats_by_unique_text_and_bonus_separately(): void
    {
        config(['cache.default' => 'array', 'ppb_schedule.jbot_token' => bin2hex(random_bytes(16))]);
        $game = $this->game();
        $fields = [
            '賽事編號' => '0123',
            '分析師1推薦短文' => '第二段', '分析師1推薦投注' => '推 讓分 聖安東尼奧馬刺+1.5',
            '分析師5推薦短文' => '<p>第一段 &amp; <br>結論</p>', '分析師5推薦投注' => '<p>推 讓分 波特蘭拓荒者-1.5</p>',
            'Bonus推薦短文' => '加碼稿', 'Bonus推薦投注' => '推 200.5 大分',
            '合盤推薦' => '推 讓分 聖安東尼奧馬刺+1.5',
        ];
        Http::fake([
            'https://api.sportsbot.tech/v2/scores*' => Http::response([array_intersect_key($game, array_flip(['league', 'away', 'home'])) + $this->finalScore()]),
            self::POST.'?*' => Http::response(self::META),
            self::ACF => Http::response(['fields' => $fields]),
        ]);
        $batch = app(RecommendationJudging::class)->run([$game], 1, 1, fn () => self::fail('unexpected skip'));
        $rows = $batch['rows'];
        self::assertSame([10 => 1, 11 => 2, 12 => 1], array_column($rows, 'auto', 'pick_id'));
        self::assertSame(['wp', 'wp', 'wp'], array_column($rows, 'source'));
        self::assertStringNotContainsString('第一段', json_encode($batch, JSON_UNESCAPED_UNICODE));
        Http::assertSentCount(3);
        foreach (Http::recorded() as [$request]) {
            self::assertSame('GET', $request->method());
            if (str_starts_with($request->url(), 'https://csdatw.com/')) {
                self::assertFalse($request->hasHeader('X-JBot-Token'));
            }
        }
    }

    public function test_ambiguous_text_and_bonus_conflict_fall_back_per_pick_and_report_sources(): void
    {
        $game = $this->game();
        $fields = [
            '分析師1推薦短文' => '第一段 & 結論', '分析師1推薦投注' => '推 讓分 波特蘭拓荒者-1.5',
            '分析師2推薦短文' => '第二段', '分析師2推薦投注' => '推 讓分 聖安東尼奧馬刺+1.5',
            '分析師3推薦短文' => '第二段', '分析師3推薦投注' => '推 讓分 波特蘭拓荒者-1.5',
            'Bonus推薦短文' => '不同稿件', 'Bonus推薦投注' => '推 200.5 大分',
        ];
        Http::fake([self::POST.'?*' => Http::response(self::META + ['acf' => $fields])]);
        $rows = app(RecommendationJudging::class)->predictions($game, $this->finalScore());
        self::assertSame(['wp', 'raw', 'raw'], array_column($rows, 'source'));
        self::assertSame([1, 1, 1], array_column($rows, 'auto'));
        $lines = (new AgreementReport)->lines($rows, [700 => [10 => 2, 11 => 2, 12 => 1]]);
        self::assertContains('overall | 1/3 | 33.33% | 0 | 0 | 1/2', $lines);
        self::assertStringContainsString('pick_id=10 source=wp', implode("\n", $lines));
        self::assertStringContainsString('pick_id=11 source=raw', implode("\n", $lines));
        $oldRows = array_map(static fn ($row) => array_diff_key($row, ['source' => true, 'text_source' => true, 'gpt_status' => true]), $rows);
        $oldReport = (new AgreementReport)->lines($oldRows, [700 => [10 => 2, 11 => 2, 12 => 1]]);
        self::assertContains('overall | 1/3 | 33.33% | 0 | 0 | 0/3', $oldReport);
        Http::assertSentCount(1);
    }

    public function test_duplicate_local_copy_and_placeholder_are_not_mapped_by_position(): void
    {
        $game = $this->game();
        $game['picks'][0]['short_analysis'] = '第二段';
        Http::fake([self::POST.'?*' => Http::response(self::META + ['acf' => [
            '分析師4推薦短文' => '第二段', '分析師4推薦投注' => '推 讓分 聖安東尼奧馬刺+1.5',
            'Bonus推薦投注' => '特殊玩法',
        ]])]);
        $rows = app(RecommendationJudging::class)->predictions($game, $this->finalScore());
        self::assertSame(['raw', 'raw', 'raw'], array_column($rows, 'source'));
        Http::assertSentCount(1);
    }

    public function test_connection_failure_keeps_raw_without_exposing_request(): void
    {
        Http::fake([self::POST.'?*' => Http::failedConnection()]);
        $rows = app(RecommendationJudging::class)->predictions($this->game(), $this->finalScore());
        self::assertSame(['raw', 'raw', 'raw'], array_column($rows, 'source'));
    }

    public static function unavailable(): array
    {
        $fields = ['Bonus推薦投注' => '推 200.5 大分'];

        return [
            [404, []], [302, []],
            [200, ['id' => 9002, 'acf' => $fields] + self::META],
            [200, ['status' => 'draft', 'acf' => $fields] + self::META],
            [200, ['type' => 'post', 'acf' => $fields] + self::META],
            [200, ['acf' => ['賽事編號' => '123'] + $fields] + self::META],
        ];
    }

    #[DataProvider('unavailable')]
    public function test_unavailable_or_wrong_post_uses_raw(int $status, array $body): void
    {
        Http::fake([self::POST.'?*' => Http::response($body, $status)]);
        $rows = app(RecommendationJudging::class)->predictions($this->game(), $this->finalScore());
        self::assertSame(['raw', 'raw', 'raw'], array_column($rows, 'source'));
        Http::assertSentCount(1);
    }

    public function test_post_missing_id_skips_http_and_draw_abstains_even_when_wp_matches(): void
    {
        $game = $this->game();
        $service = app(RecommendationJudging::class);
        $service->predictions(['expert_id' => null] + $game, $this->finalScore());
        Http::assertNothingSent();
        Http::fake([
            self::POST.'?*' => Http::response(self::META),
            self::ACF => Http::response(['acf' => ['分析師1推薦短文' => '第二段', '分析師1推薦投注' => '推 不讓分 波特蘭拓荒者']]),
        ]);
        $draw = $this->finalScore();
        $draw['result']['away']['score'] = 104;
        $rows = $service->predictions($game, $draw);
        self::assertSame('wp', $rows[1]['source']);
        self::assertNull($rows[1]['auto']);
        self::assertSame('不讓分', $rows[1]['market']);
    }
}
