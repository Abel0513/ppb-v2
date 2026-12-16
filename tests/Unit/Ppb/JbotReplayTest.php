<?php

declare(strict_types=1);

namespace Tests\Unit\Ppb;

use App\Services\Ppb\Judging\AgreementReport;
use App\Services\Ppb\Judging\FinalScoreJudge;
use App\Services\Ppb\Judging\RecommendationParser;
use PHPUnit\Framework\TestCase;

final class JbotReplayTest extends TestCase
{
    private array $games;

    protected function setUp(): void
    {
        $this->games = array_column(json_decode(file_get_contents(__DIR__.'/../../Fixtures/legacy/jbot-20261217.json'), true, 512, JSON_THROW_ON_ERROR), null, 'gid');
    }

    public function test_all_owner_supplied_results(): void
    {
        self::assertSame(range(760, 751), array_keys($this->games));
        $ids = [];
        foreach ($this->games as $game) {
            self::assertCount(6, $game['picks']);
            foreach (['away', 'home'] as $side) {
                $team = $game['jbot']['result'][$side];
                self::assertSame($team['score'], array_sum($team['box']));
            }
            foreach ($game['picks'] as $row) {
                $ids[] = $row['pick_id'];
                $parsed = (new RecommendationParser)->parse($game, $row['recommend_pick']);
                $actual = (new FinalScoreJudge)->judge($parsed, $game['sport'], $game['jbot']);
                self::assertSame($row['pick_id'] === 4707 ? null : $row['is_win'], $actual['state'], 'pick '.$row['pick_id']);
            }
        }
        self::assertCount(60, array_unique($ids));
        $lines = (new AgreementReport)->lines($this->games);
        foreach (['overall' => [59, 1], 'short' => [50, 0], 'bonus' => [9, 1], '讓分' => [40, 0], '大小' => [15, 0], '不讓分' => [3, 0], '單隊總分' => [1, 0]] as $group => [$n,$skip]) {
            self::assertContains("| $group | $n / $n | 100.0% | $skip |", $lines);
        }
        self::assertContains('| 角球 | 0 / 0 | N/A | 1 |', $lines);
    }

    public function test_context_aliases_and_home_relative_fallback(): void
    {
        $parser = new RecommendationParser;
        $game = $this->games[759];
        self::assertSame('home', $parser->parse($game, '騎士+4.5')['side']);
        [$game['home'],$game['away']] = [$game['away'], $game['home']];
        self::assertSame('away', $parser->parse($game, '騎士+4.5')['side']);
        $game['home'] = '首爾SK騎士';
        self::assertArrayHasKey('error', $parser->parse($game, '騎士+4.5'));
        self::assertSame('+1.5', $parser->parse($this->games[751], '全場讓分 黃蜂讓分')['line']);
        self::assertSame('-3.5', $parser->parse($this->games[758], 'SK讓分')['line']);
        self::assertSame('away', $parser->parse($this->games[756], '七六人-2.5')['side']);
        self::assertSame('2.5', $parser->parse($this->games[752], '推2•5球大分')['line']);
        foreach (['第一節騎士讓分', '第二節不讓分騎士', '騎士受讓-3.5', '騎士不敗', '騎士+2.5大小', '小2.5大', '黃牌小2.5'] as $text) {
            self::assertArrayHasKey('error', $parser->parse($this->games[759], $text));
        }
    }

    public function test_period_scores_and_missing_data(): void
    {
        $parser = new RecommendationParser;
        $judge = new FinalScoreJudge;
        $game = $this->games[759];
        $pick = $parser->parse($game, '上半場不讓分 騎士');
        $final = $game['jbot'];
        self::assertSame('score 59-65 selects 客隊', $judge->judge($pick, 'NBA', $final)['reason']);
        self::assertNull($judge->judge($pick, 'NBA', ['status' => 'Live'] + $final)['state']);
        unset($final['result']['home']['box'][1]);
        self::assertNull($judge->judge($pick, 'NBA', $final)['state']);
        $game = $this->games[752];
        $draw = $parser->parse($game, '上半場不讓分和局');
        self::assertSame(1, $judge->judge($draw, 'FTB', $game['jbot'])['state']);
        $quarter = $parser->parse($game, '第一節不讓分兵工廠');
        self::assertNull($judge->judge($quarter, 'FTB', $game['jbot'])['state']);
    }

    public function test_manual_labels_do_not_affect_judging_or_expose_free_text(): void
    {
        $game = $this->games[760];
        $game['picks'][0]['is_win'] = 1;
        $game['picks'][1]['is_win'] = null;
        $game['picks'][2]['recommend_pick'] = 'private text';
        $lines = (new AgreementReport)->lines([$game]);
        self::assertContains('| overall | 3 / 4 | 75.0% | 2 |',$lines);
        self::assertStringContainsString('敗 | 勝 | ✗ 主隊 margin -7.5',implode(' ',$lines));
        self::assertStringNotContainsString('private text',implode(' ',$lines));
    }
}
