<?php

declare(strict_types=1);

namespace Tests\Unit\Ppb;

use App\Services\Ppb\Judging\AgreementReport;
use App\Services\Ppb\Judging\FinalScoreJudge;
use App\Services\Ppb\Judging\JbotScoresClient;
use App\Services\Ppb\Judging\RecommendationJudging;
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
        $predictions = [];
        $service = new RecommendationJudging(new JbotScoresClient, new RecommendationParser, new FinalScoreJudge);
        foreach ($this->games as $game) {
            self::assertCount(6, $game['picks']);
            foreach (['away', 'home'] as $side) {
                $team = $game['jbot']['result'][$side];
                self::assertSame($team['score'], array_sum($team['box']));
            }
            array_push($predictions, ...$service->predictions($game, $game['jbot']));
        }
        self::assertCount(60, array_unique(array_column($predictions, 'pick_id')));
        // Open the separate answer file only after every prediction exists.
        $expected = json_decode(file_get_contents(__DIR__.'/../../Fixtures/legacy/jbot-20261217.expected.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($predictions as $row) {
            $id = $row['pick_id'];
            self::assertSame(in_array($id, $expected['abstain'], true) ? null : $expected['is_win'][$row['gid']][$id], $row['auto'], 'pick '.$id);
        }
        $lines = (new AgreementReport)->lines($predictions, $expected['is_win']);
        self::assertContains('overall | 59/59 | 100.00% | 1 | 0 | 0/60', $lines);
        self::assertContains('market 角球 | 0/0 | N/A | 1 | 0 | 0/1', $lines);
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
}
