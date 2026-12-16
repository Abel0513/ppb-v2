<?php
namespace Tests\Unit\Ppb;

use App\Services\Ppb\Line\ExpertRecommendConsensus as C;
use PHPUnit\Framework\TestCase;

class ExpertRecommendConsensusTest extends TestCase
{
    private function game(int $pt, string $pv, int $mt = 1): array
    {
        return ['matchup' => '湖人 @ 勇士', 'play_type' => $pt, 'market_type' => $mt, 'play_value' => $pv];
    }

    private function gpt(array $sides, string $majority = 'GPT-MAJORITY'): array
    {
        $map = ['H' => ['主隊', 'x'], 'A' => ['客隊', 'x'], 'D' => ['和局', 'x'], 'O' => ['大分', 'x'], 'U' => ['小分', 'x'], 'S' => ['特殊玩法', '特殊玩法'], '' => ['', '']];
        $d = ['majority' => $majority];
        for ($i = 0; $i < 5; $i++) { [$r, $p] = $map[$sides[$i] ?? '']; $d['analyst'.($i + 1)] = ['recommend' => $r, 'recommend_pick' => $p]; }
        return $d;
    }

    public static function votes(): array
    {
        return [
            // [play_type, sides, expected majoritySide or null for 意見分歧]
            'unique plurality 3-1-1 不讓分' => [2, ['H','H','H','A','D'], 'home'],
            'unique plurality 3-1-1 away' => [2, ['A','A','A','H','D'], 'away'],
            '2-2-1 不讓分 (2主1和2客) tie -> 意見分歧' => [2, ['H','A','D','H','A'], null],
            '3-2 讓分' => [1, ['H','A','H','A','H'], 'home'],
            '2-2 讓分 tie, one empty' => [1, ['H','A','H','A',''], null],
            '2主1客1和 不讓分 unique top' => [2, ['H','H','A','D',''], 'home'],
            'draw unique plurality 3和' => [2, ['D','D','D','H','A'], 'draw'],
            'tie 和局 vs 主隊 2-2-1客: 不敗 home? see rules' => [2, ['D','D','H','H','A'], null],
            'tie 1主1和 (no away): 主不敗' => [2, ['H','D'], 'home'],
            'tie 1客1和 (no home): 客不敗' => [2, ['A','D'], 'away'],
            'unique plurality 2和1主1客 -> 和局' => [2, ['D','D','H','A'], 'draw'],
            '大小分 3-2' => [3, ['O','O','O','U','U'], 'over'],
            '大小分 2-2 tie' => [3, ['O','U','O','U'], null],
            'single vote' => [1, ['A'], 'away'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('votes')]
    public function test_majority_side(int $pt, array $sides, ?string $expected): void
    {
        $m = ['H'=>'home','A'=>'away','D'=>'draw','O'=>'over','U'=>'under'];
        $votes = array_map(fn($s) => $m[$s], array_filter($sides, fn($s) => $s !== ''));
        self::assertSame($expected, C::majoritySide($pt, $votes));
    }

    public function test_apply_ignores_gpt_majority_and_formats_majority(): void
    {
        $g = $this->game(1, '-3.5');
        $out = C::apply($g, ['主勝-3.5','讓分主隊','主隊-3.5','客+1.5','推 讓分 勇士 -3.5'], $this->gpt(['H','H','H','A','H'], '意見分歧'));
        self::assertSame('推 讓分 勇士-3.5', $out['majority']);
        self::assertSame(['recommend'=>'客隊','recommend_pick'=>'推 讓分 湖人+3.5'], $out['analyst4']);
    }

    public function test_positive_handicap_sign_flip_for_away(): void
    {
        $out = C::apply($this->game(1, '+5.5'), ['a','b','c','d','e'], $this->gpt(['H','A','A','A','H']));
        self::assertSame('推 讓分 湖人-5.5', $out['majority']);
        self::assertSame('推 讓分 勇士+5.5', $out['analyst1']['recommend_pick']);
    }

    public function test_empty_submission_is_forced_empty_and_not_counted(): void
    {
        // seat 5 assigned but submitted empty; GPT hallucinated a pick there
        $d = $this->gpt(['H','H','A','A','A']);
        $out = C::apply($this->game(1, '-3.5'), ['主','主','客','客',''], $d);
        self::assertSame(['recommend'=>'','recommend_pick'=>''], $out['analyst5']);
        self::assertSame('意見分歧', $out['majority']);
    }

    public function test_unassigned_slot_is_not_counted(): void
    {
        // only 3 assigned seats (2 home, 1 away); GPT filled analyst4/5 anyway
        $out = C::apply($this->game(1, '-3.5'), ['主','客','主'], $this->gpt(['H','A','H','A','A']));
        self::assertSame('推 讓分 勇士-3.5', $out['majority']);
    }

    public function test_substitute_seat_counts_once_like_any_submitted_seat(): void
    {
        // 代班 seats are ordinary submitted seats in recommends(); duplicates by analyst are not merged
        $out = C::apply($this->game(1, '-3.5'), ['主','主','主','客','主'], $this->gpt(['H','H','H','A','H']));
        self::assertSame('推 讓分 勇士-3.5', $out['majority']);
    }

    public function test_all_inputs_empty_keeps_existing_majority(): void
    {
        $out = C::apply($this->game(1, '-3.5'), ['','','','',''], $this->gpt(['','','','',''], ''));
        self::assertSame('', $out['majority']);
        for ($i = 1; $i <= 5; $i++) self::assertSame(['recommend'=>'','recommend_pick'=>''], $out['analyst'.$i]);
    }

    public function test_all_unparseable_inputs_give_d15_value(): void
    {
        $out = C::apply($this->game(1, '-3.5'), ['???','abc'], $this->gpt(['S','S']));
        self::assertSame('特殊玩法', $out['majority']);
    }

    public function test_unparseable_seat_is_not_counted_but_others_are(): void
    {
        $out = C::apply($this->game(1, '-3.5'), ['主','主','???','客',''], $this->gpt(['H','H','S','A','']));
        self::assertSame('推 讓分 勇士-3.5', $out['majority']);
        self::assertSame('特殊玩法', $out['analyst3']['recommend']);
    }

    public function test_no_handicap_draw_and_tie(): void
    {
        $out = C::apply($this->game(2, '', 2), ['主勝','客隊勝','和局','主','客'], $this->gpt(['H','A','D','H','A'], '推 不讓分 勇士'));
        self::assertSame('意見分歧', $out['majority']);
        self::assertSame(['recommend'=>'和局','recommend_pick'=>'推 不讓分 和局'], $out['analyst3']);
    }

    public function test_totals_formats_and_total_prefix_per_seat(): void
    {
        $out = C::apply($this->game(3, '231.5'), ['大231.5','總分小分','OVER 大','小 230','大分!!'], $this->gpt(['O','U','O','U','O']));
        self::assertSame('推 231.5 大分', $out['analyst1']['recommend_pick']);
        self::assertSame('推 總分大小 231.5 小分', $out['analyst2']['recommend_pick']);
        self::assertSame('推 總分大小 231.5 大分', $out['majority']);
    }

    public function test_parser_fullwidth_and_variants(): void
    {
        $g = $this->game(1, '-3.5');
        self::assertSame('home', C::side($g, ['recommend'=>'主', 'recommend_pick'=>'']));
        self::assertSame('away', C::side($g, ['recommend'=>'客隊', 'recommend_pick'=>'']));
        self::assertSame('away', C::side($g, ['recommend'=>'', 'recommend_pick'=>'推 讓分 湖人+3.5']));
        self::assertSame('home', C::side($g, ['recommend'=>'', 'recommend_pick'=>'推 讓分 勇士－３.５']));
        self::assertNull(C::side($g, ['recommend'=>'和局', 'recommend_pick'=>'']));
        self::assertNull(C::side($g, ['recommend'=>'??', 'recommend_pick'=>'??']));
        self::assertNull(C::side($g, 'garbage'));
        self::assertSame('', C::side($g, ['recommend'=>'', 'recommend_pick'=>'']));
        self::assertSame('draw', C::side($this->game(2, ''), ['recommend'=>'平手', 'recommend_pick'=>'']));
        self::assertSame('over', C::side($this->game(3, '231.5'), ['recommend'=>'OVER', 'recommend_pick'=>'']));
        self::assertSame('under', C::side($this->game(3, '231.5'), ['recommend'=>'', 'recommend_pick'=>'推 231.5 小分']));
        self::assertSame('+5.5', C::halfWidth('＋５.５'));
    }

    public function test_teams_parsing(): void
    {
        self::assertSame(['勇士','湖人'], C::teams('湖人 @ 勇士'));
        self::assertSame(['H','A'], C::teams('A @ H'));
    }
}
