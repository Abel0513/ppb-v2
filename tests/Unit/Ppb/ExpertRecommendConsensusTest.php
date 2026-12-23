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

    public function test_g66_preserves_both_handicap_draws_and_recomputes_the_tie(): void
    {
        [$game, $inputs, $response] = require __DIR__.'/../../Fixtures/g66.php';
        $result = C::apply($game, $inputs, $response);
        foreach (['analyst1', 'analyst4'] as $seat) {
            self::assertSame(['recommend' => '和局', 'recommend_pick' => '推 讓分 和局1:0'], $result[$seat]);
        }
        self::assertSame('推 讓分 拉齊歐-1:0', $result['analyst2']['recommend_pick']);
        self::assertSame($response['analyst3'], $result['analyst3']);
        self::assertSame($response['analyst5'], $result['analyst5']);
        self::assertSame(C::SPLIT, $result['majority']);
    }

    public function test_handicap_draw_majority_uses_first_nonblank_draw_pick_without_inventing_a_line(): void
    {
        [$game, $inputs, $response] = require __DIR__.'/../../Fixtures/g66.php';
        $inputs[4] = ''; // Two draws, one away and one home.
        $response['analyst1']['recommend_pick'] = '推 讓分 和局１：０';
        self::assertSame('推 讓分 和局１：０', C::apply($game, $inputs, $response)['majority']);
        foreach (['', '  ', null, []] as $missing) {
            $response['analyst1']['recommend_pick'] = $missing;
            $result = C::apply($game, $inputs, $response);
            self::assertSame(['recommend' => '和局', 'recommend_pick' => ''], $result['analyst1']);
            self::assertSame('推 讓分 和局1:0', $result['majority']);
        }
        unset($response['analyst4']['recommend_pick']);
        self::assertSame('', C::apply($game, $inputs, $response)['majority']);

        $game['play_type'] = 2;
        $result = C::apply($game, $inputs, $response);
        self::assertSame('推 不讓分 和局', $result['analyst1']['recommend_pick']);
        self::assertSame('推 不讓分 和局', $result['majority']);
    }

    public function test_draw_votes_follow_only_model_labels_for_both_markets(): void
    {
        foreach ([1, 2] as $type) {
            $game = $this->game($type, '1:0', 2);
            $out = C::apply($game, ['和局', '推 不讓分 和局', '客勝'], $this->gpt(['S','H','A']));
            self::assertSame(C::SPECIAL, $out['analyst1']['recommend']);
            self::assertSame('主隊', $out['analyst2']['recommend']);
            self::assertSame(C::SPLIT, $out['majority']);
            self::assertSame(C::SPECIAL, C::apply($game, ['和局'], [])['analyst1']['recommend']);

            $votes = C::apply($game, ['甲','乙','丙','丁','戊'], $this->gpt(['D','D','A','H','H']));
            self::assertSame('和局', $votes['analyst1']['recommend']);
            self::assertSame('和局', $votes['analyst2']['recommend']);
            self::assertSame(C::SPLIT, $votes['majority']);
            $win = C::apply($game, ['甲','乙','丙','丁'], $this->gpt(['D','D','A','H']));
            self::assertSame($win['analyst1']['recommend_pick'], $win['majority']);
        }
        self::assertSame(C::SPECIAL, C::apply($this->game(3, '3'), ['和局'], $this->gpt(['D']))['majority']);
    }

    public function test_parser_accepts_only_exact_allowed_recommend_values(): void
    {
        $g = $this->game(1, '-3.5');
        self::assertSame('home', C::side($g, ['recommend'=>'主隊', 'recommend_pick'=>'']));
        self::assertSame('away', C::side($g, ['recommend'=>'客隊', 'recommend_pick'=>'']));
        self::assertSame('home', C::side($g, ['recommend'=>' 主隊 ', 'recommend_pick'=>'']));
        // aliases and pick-text fallbacks are no longer accepted
        self::assertNull(C::side($g, ['recommend'=>'主', 'recommend_pick'=>'']));
        self::assertNull(C::side($g, ['recommend'=>'客', 'recommend_pick'=>'']));
        self::assertNull(C::side($g, ['recommend'=>'', 'recommend_pick'=>'推 讓分 湖人+3.5']));
        self::assertSame('draw', C::side($g, ['recommend'=>'和局', 'recommend_pick'=>'']));
        self::assertNull(C::side($g, ['recommend'=>'??', 'recommend_pick'=>'??']));
        self::assertNull(C::side($g, 'garbage'));
        self::assertNull(C::side($g, ['recommend'=>'', 'recommend_pick'=>'']));
        self::assertNull(C::side($g, ['recommend'=>['主隊'], 'recommend_pick'=>'']));
        self::assertSame('draw', C::side($this->game(2, ''), ['recommend'=>'和局', 'recommend_pick'=>'']));
        self::assertNull(C::side($this->game(2, ''), ['recommend'=>'平手', 'recommend_pick'=>'']));
        self::assertSame('over', C::side($this->game(3, '231.5'), ['recommend'=>'大分', 'recommend_pick'=>'']));
        self::assertSame('under', C::side($this->game(3, '231.5'), ['recommend'=>'小分', 'recommend_pick'=>'']));
        self::assertNull(C::side($this->game(3, '231.5'), ['recommend'=>'OVER', 'recommend_pick'=>'']));
        self::assertNull(C::side($this->game(3, '231.5'), ['recommend'=>'', 'recommend_pick'=>'推 231.5 小分']));
        self::assertNull(C::side($this->game(3, '231.5'), ['recommend'=>'主隊', 'recommend_pick'=>'']));
        self::assertSame('+5.5', C::halfWidth('＋５.５'));
    }

    public static function malformed(): array
    {
        return [
            'N3 emoji-only seat: GPT 特殊玩法 + special-format pick' => [1, '-2.5', ['recommend'=>'特殊玩法','recommend_pick'=>'推 -2.5']],
            'N9 gibberish seat: GPT 特殊玩法 + line-only pick' => [1, '-3.5', ['recommend'=>'特殊玩法','recommend_pick'=>'推 -3.5']],
            'empty recommend, line-only pick' => [1, '-3.5', ['recommend'=>'','recommend_pick'=>'推 -3.5']],
            'empty recommend, pick with team' => [1, '-3.5', ['recommend'=>'','recommend_pick'=>'推 讓分 勇士-3.5']],
            'line-only recommend' => [1, '-3.5', ['recommend'=>'推 -3.5','recommend_pick'=>'推 -3.5']],
            'missing recommend key' => [1, '-3.5', ['recommend_pick'=>'推 讓分 勇士-3.5']],
            'unknown text' => [1, '-3.5', ['recommend'=>'無法判斷','recommend_pick'=>'推 -3.5']],
            'alias 主' => [1, '-3.5', ['recommend'=>'主','recommend_pick'=>'推 讓分 勇士-3.5']],
            'both empty but input non-empty' => [1, '-3.5', ['recommend'=>'','recommend_pick'=>'']],
            'wrong play type value 大分 on 讓分' => [1, '-3.5', ['recommend'=>'大分','recommend_pick'=>'']],
            '不讓分: line-only' => [2, '', ['recommend'=>'','recommend_pick'=>'推 不讓分 ']],
            '大小分: empty recommend' => [3, '231.5', ['recommend'=>'','recommend_pick'=>'推 231.5 大分']],
            '大小分: 特殊玩法' => [3, '231.5', ['recommend'=>'特殊玩法','recommend_pick'=>'推 231.5']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformed')]
    public function test_malformed_gpt_seat_becomes_special_and_is_not_counted(int $pt, string $pv, array $bad): void
    {
        $ok = $pt === 3 ? ['recommend'=>'大分','recommend_pick'=>'x'] : ['recommend'=>'主隊','recommend_pick'=>'x'];
        $d = ['majority'=>'GPT', 'analyst1'=>$ok, 'analyst2'=>$bad, 'analyst3'=>$ok];
        $out = C::apply($this->game($pt, $pv), ['主','???','主'], $d);
        self::assertSame(['recommend'=>'特殊玩法','recommend_pick'=>'特殊玩法'], $out['analyst2']);
        self::assertSame($pt === 3 ? '推 '.$pv.' 大分' : ($pt === 2 ? '推 不讓分 勇士' : '推 讓分 勇士'.$pv), $out['majority']);
    }

    public function test_malformed_seat_does_not_break_tie_detection(): void
    {
        // 2 home, 2 away, plus a malformed seat that must not count as a vote
        $d = ['majority'=>'GPT','analyst1'=>['recommend'=>'主隊'],'analyst2'=>['recommend'=>'客隊'],'analyst3'=>['recommend'=>'主隊'],
              'analyst4'=>['recommend'=>'客隊'],'analyst5'=>['recommend'=>'特殊玩法','recommend_pick'=>'推 -3.5']];
        $out = C::apply($this->game(1, '-3.5'), ['主','客','主','客','asdf'], $d);
        self::assertSame('意見分歧', $out['majority']);
        self::assertSame(['recommend'=>'特殊玩法','recommend_pick'=>'特殊玩法'], $out['analyst5']);
    }

    public function test_empty_submission_stays_empty_even_if_gpt_returns_malformed(): void
    {
        $d = ['majority'=>'GPT','analyst1'=>['recommend'=>'主隊'],'analyst2'=>['recommend'=>'特殊玩法','recommend_pick'=>'推 -3.5']];
        $out = C::apply($this->game(1, '-3.5'), ['主',''], $d);
        self::assertSame(['recommend'=>'','recommend_pick'=>''], $out['analyst2']);
    }

    public function test_teams_parsing(): void
    {
        self::assertSame(['勇士','湖人'], C::teams('湖人 @ 勇士'));
        self::assertSame(['H','A'], C::teams('A @ H'));
    }
}
