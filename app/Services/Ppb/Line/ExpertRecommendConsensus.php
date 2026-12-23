<?php
namespace App\Services\Ppb\Line;

/**
 * Owner request 2026-12-16 (pt273u): normalize GPT per-analyst answers and compute 合盤推薦 in PHP.
 * GPT's own "majority" is ignored. Majority rules follow the written 【合盤推薦規則】 of the
 * owner prompt (ExpertRecommendPrompt / WPF:689-708): empty recommends are not counted, a unique
 * plurality wins, and a tie is resolved with the written 不敗 (double-chance) logic.
 */
final class ExpertRecommendConsensus
{
    public const SPLIT = '意見分歧';
    public const SPECIAL = '特殊玩法';

    /** Full-width ASCII -> half-width. */
    public static function halfWidth(string $s): string
    {
        $map = ['０'=>'0','１'=>'1','２'=>'2','３'=>'3','４'=>'4','５'=>'5','６'=>'6','７'=>'7','８'=>'8','９'=>'9',
            '＋'=>'+','－'=>'-','−'=>'-','．'=>'.','：'=>':','　'=>' '];
        return strtr($s, $map);
    }

    private static function flip(string $v): string
    {
        $v = self::halfWidth(trim($v));
        if ($v === '') return '';
        if ($v[0] === '-') return '+'.substr($v, 1);
        if ($v[0] === '+') return '-'.substr($v, 1);
        return '-'.$v;
    }

    public static function teams(string $matchup): array
    {
        $parts = explode('@', $matchup);
        return [trim(end($parts)), trim(preg_replace('/.*\s/', '', trim($parts[0])))];
    }

    public static function teamsFor(array $game): array
    {
        return isset($game['home'], $game['away'])
            ? [$game['home'], $game['away']]
            : self::teams((string) $game['matchup']);
    }

    /**
     * Side of one GPT answer, decided ONLY by recommend being exactly an allowed value for the play type:
     * 讓分: 主隊|客隊|和局; 不讓分: 主隊|客隊|和局; 大小分: 大分|小分.
     * Returns home|away|draw|over|under, or null for anything else (特殊玩法, empty, line-only, unknown text).
     * recommend_pick is never used to guess a side.
     */
    public static function side(array $game, $rec): ?string
    {
        if (!is_array($rec) || !isset($rec['recommend']) || !is_string($rec['recommend'])) return null;
        $r = trim($rec['recommend']);
        $pt = (int)$game['play_type'];
        if ($pt === 3) return ['大分' => 'over', '小分' => 'under'][$r] ?? null;
        if ($r === '主隊') return 'home';
        if ($r === '客隊') return 'away';
        if ($r === '和局' && in_array($pt, [1, 2], true)) return 'draw';
        return null;
    }

    /** Canonical [recommend, recommend_pick] for a side, using the existing V2/legacy format strings. */
    public static function format(array $game, string $side, string $input, string $drawPick = ''): array
    {
        [$home, $away] = self::teamsFor($game);
        $pv = self::halfWidth(trim((string)($game['play_value'] ?? '')));
        $pt = (int)$game['play_type'];
        switch ($side) {
            case 'home': return ['主隊', $pt === 2 ? '推 不讓分 '.$home : '推 讓分 '.$home.$pv];
            case 'away': return ['客隊', $pt === 2 ? '推 不讓分 '.$away : '推 讓分 '.$away.self::flip($pv)];
            case 'draw': return ['和局', $pt === 1 ? $drawPick : '推 不讓分 和局'];
            case 'over': case 'under':
                $w = $side === 'over' ? '大分' : '小分';
                return [$w, str_contains($input, '總分') ? '推 總分大小 '.$pv.' '.$w : '推 '.$pv.' '.$w];
        }
        return [self::SPECIAL, self::SPECIAL];
    }

    /**
     * @param array $game matchup, play_type, market_type, play_value
     * @param array $inputs seat inputs (recommend_pick) of assigned seats, index 0..n-1
     * @param array $data decoded GPT JSON
     * @return array same shape as $data with normalized analysts and PHP-computed majority
     */
    public static function apply(array $game, array $inputs, array $data): array
    {
        $pt = (int)$game['play_type'];
        $sides = []; $votes = []; $anyInput = false;
        $firstDrawPick = '';
        for ($i = 0; $i < 5; $i++) {
            $k = 'analyst'.($i + 1);
            $assigned = array_key_exists($i, $inputs);
            $input = $assigned ? trim((string)$inputs[$i]) : '';
            if (!$assigned) continue;                  // D17: payload ignores GPT for unassigned slots
            if ($input === '') { $data[$k] = ['recommend' => '', 'recommend_pick' => '']; continue; } // empty submission
            $anyInput = true;
            $side = self::side($game, $data[$k] ?? null);
            if ($pt === 4) { $sides[$i] = 'special'; continue; }
            if ($side === null) {
                // Non-empty input whose GPT recommend is not an allowed value: 特殊玩法, not counted.
                $data[$k] = ['recommend' => self::SPECIAL, 'recommend_pick' => self::SPECIAL];
                $sides[$i] = null; continue;
            }
            $sides[$i] = $side;
            $modelPick = $data[$k]['recommend_pick'] ?? null;
            $drawPick = is_string($modelPick) && trim($modelPick) !== '' ? $modelPick : '';
            [$r, $p] = self::format($game, $side, $input, $drawPick);
            // A missing description still counts as a vote. Never borrow a losing side's text.
            if ($side === 'draw' && $firstDrawPick === '') {
                $firstDrawPick = $p;
            }
            $data[$k] = ['recommend' => $r, 'recommend_pick' => $p];
            $votes[] = $side;
        }
        if ($pt === 4) { $data['majority'] = self::SPECIAL; return $data; }
        if (!$votes) {
            // No valid picks. All assigned inputs empty -> keep GPT's majority (existing behaviour);
            // inputs existed but none could be classified -> D15 value.
            $data['majority'] = $anyInput ? self::SPECIAL : (isset($data['majority']) && is_string($data['majority']) ? $data['majority'] : self::SPECIAL);
            return $data;
        }
        $win = self::majoritySide($pt, $votes);
        if ($win === null) { $data['majority'] = self::SPLIT; return $data; }
        if ($pt === 3) {
            $pv = self::halfWidth(trim((string)($game['play_value'] ?? '')));
            $w = $win === 'over' ? '大分' : '小分';
            $total = false; foreach ($inputs as $in) if (str_contains((string)$in, '總分')) $total = true;
            $data['majority'] = $total ? '推 總分大小 '.$pv.' '.$w : '推 '.$pv.' '.$w;
            return $data;
        }
        $data['majority'] = self::format($game, $win, '', $firstDrawPick)[1];
        return $data;
    }

    /** @return string|null winning side, null = 意見分歧 */
    public static function majoritySide(int $pt, array $votes): ?string
    {
        $c = array_count_values($votes);
        if ($pt === 3) {
            $o = $c['over'] ?? 0; $u = $c['under'] ?? 0;
            return $o === $u ? null : ($o > $u ? 'over' : 'under');
        }
        $h = $c['home'] ?? 0; $a = $c['away'] ?? 0; $d = $c['draw'] ?? 0;
        $max = max($h, $a, $d);
        $top = array_keys(array_filter(['home'=>$h, 'away'=>$a, 'draw'=>$d], fn($n) => $n === $max));
        if (count($top) === 1) return $top[0];          // 唯一最多票
        // 平票：不敗邏輯
        $homeNL = ($h + $d > $a) && ($a + $d <= $h);
        $awayNL = ($a + $d > $h) && ($h + $d <= $a);
        if ($homeNL && $awayNL) return $h === $a ? null : ($h > $a ? 'home' : 'away');
        if ($homeNL) return 'home';
        if ($awayNL) return 'away';
        return null;                                    // 完全平手 / 兩邊不敗皆不成立
    }
}
