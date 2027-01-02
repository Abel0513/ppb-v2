<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

final class RecommendationParser
{
    /** A colon handicap is handled by the PHP ratio path, never as a signed point line. */
    public static function hasRatio(string $text): bool
    {
        return preg_match('/[0-9０-９]\s*[:：]\s*[0-9０-９]/u', $text) === 1;
    }

    /** Lines in the returned pick are relative to the selected team. */
    public function parse(array $game, string $text): array
    {
        if (preg_match('/(?:不含延長賽?|正規時間|含延長賽?)/u', $text, $scope)) {
            $clean = str_replace(['（'.$scope[0].'）', '('.$scope[0].')', $scope[0]], '', $text);
            if (preg_match('/延長|正規時間/u', $clean)) {
                return ['market' => '區段', 'error' => '區段不明'];
            }

            return $this->parse($game, $clean) + ['regulation_only' => ! str_starts_with($scope[0], '含')];
        }
        if (str_contains($text, '角球')) {
            $compact = preg_replace('/\s+/u', '', mb_convert_kana($text, 'as', 'UTF-8'));
            if (($game['sport'] ?? 'FTB') === 'FTB' && preg_match('/^(?:推薦?)?(?<period>全場|上半場|下半場)?角球(?:大小[,:：]?(?:角球)?)?([大小])分?([0-9]{1,6}(?:\.[05]0*)?)球?$/uD', $compact, $corner)) {
                return ['period' => $corner['period'] ?: '全場', 'market' => '角球大小', 'choice' => $corner[2].'分', 'line' => $corner[3], 'side' => null];
            }
            $description = '角球';
            if (preg_match('/大小([0-9]+(?:\.[0-9]+)?)[，,]?(小|大)分?$/uD', $text, $corner)) {
                $description .= ' '.$corner[2].'分 '.$corner[1];
            }

            return ['error' => '角球無比分資料', 'market' => '角球', 'description' => $description];
        }
        if (preg_match('/^(?:推薦?)?(?:全場)?兩隊是否都進球[:：,，]?(是|否)$/uD', preg_replace('/\s+/u', '', $text), $both)) {
            return ['period' => '全場', 'market' => '兩隊是否都進球', 'side' => null, 'choice' => $both[1], 'line' => null];
        }
        $compact = preg_replace('/[\s，,]+/u', '', mb_convert_kana($text, 'as', 'UTF-8'));
        $bare = preg_replace('/^(?:推薦?)?(?:全場)?/u', '', $compact);
        $ratioDefault = $game['play_type'] === 1 && self::ratio($game['play_value'] ?? null) !== null
            && (preg_match('/^(?:讓分|受讓)/u', $bare) || in_array($bare, ['主隊', '客隊', '和局', ...$this->aliases($game['away']), ...$this->aliases($game['home'])], true));
        if (self::hasRatio($text) || $ratioDefault) {
            return $this->ratioPick($game, $text);
        }
        $text = str_replace(['•', '七六人'], ['.', '76人'], $text);
        $text = preg_replace('/[\s，,]+/u', '', $text);
        $text = preg_replace('/^推薦?/u', '', $text);
        preg_match('/^(全場|第[一二三四五六七八九1-9][節局]|[上下]半場)/u', $text, $match);
        $period = $match[1] ?? '全場';
        $text = substr($text, strlen($match[0] ?? ''));
        $teamTotal = str_contains($text, '單隊');
        if ($teamTotal) {
            $text = str_replace(['單隊總分', '單隊'], '', $text);
        }
        $number = '[0-9]+(?:\.[0-9]+)?';
        if (! $teamTotal && preg_match('/^(?:總分)?(?:大小)?(?:(大|小)分?('.$number.')球?|('.$number.')球?(大|小)分?)$/uD', $text, $m)) {
            return ['period' => $period, 'market' => '大小', 'choice' => ($m[1] ?: $m[4]).'分', 'line' => $m[1] !== '' ? $m[2] : $m[3], 'side' => null];
        }
        if (! $teamTotal && $text === '不讓分和局') {
            return ['period' => $period, 'market' => '不讓分', 'choice' => '和局', 'line' => null, 'side' => null];
        }

        // Resolve aliases against this matchup only. Never infer a side from a league-wide nickname.
        $matches = [];
        foreach (['away', 'home'] as $side) {
            $name = $game[$side];
            if ($name === '') {
                continue;
            }
            $aliases = $this->aliases($name);
            // The signed line is already parsed below. Match the numeric nickname only in this matchup.
            if (str_ends_with($name, '四九人') && preg_match('/49人[+-]'.$number.'$/uD', $text)) {
                $aliases[] = '49人';
                $aliases[] = str_replace('四九人', '49人', $name);
            }
            foreach ($aliases as $alias) {
                if (substr_count($text, $alias) !== 1) {
                    continue;
                }
                $rest = str_replace($alias, '', $text);
                // Some legacy picks use 總分讓分 as a spread label.
                if (str_starts_with($rest, '總分讓分')) {
                    $rest = substr($rest, strlen('總分'));
                }
                if ($teamTotal && preg_match('/^(大|小)分?('.$number.')$/uD', $rest, $m)) {
                    $matches[$side] = ['market' => '單隊總分', 'choice' => $m[1].'分', 'line' => $m[2]];
                } elseif (! $teamTotal && $rest === '不讓分') {
                    $matches[$side] = ['market' => '不讓分', 'choice' => $side === 'home' ? '主隊' : '客隊', 'line' => null];
                } elseif (! $teamTotal && preg_match('/^(?:讓分|受讓分?){0,2}([+-]'.$number.')?(?:讓分|受讓分?){0,2}$/uD', $rest, $m) && $rest !== '') {
                    $line = $m[1] ?? null;
                    if ($line === null && $period === '全場' && $game['play_type'] === 1 && is_string($game['play_value'])) {
                        $line = $side === 'home' ? $game['play_value'] : self::opposite($game['play_value']);
                    }
                    if ($line === null || (str_contains($rest, '受讓') && ! str_starts_with($line, '+'))) {
                        continue;
                    }
                    $matches[$side] = ['market' => '讓分', 'choice' => $side === 'home' ? '主隊' : '客隊', 'line' => $line];
                }
                if (isset($matches[$side])) {
                    break;
                }
            }
        }
        if (count($matches) !== 1) {
            return ['error' => '無法唯一辨識玩法或隊伍'];
        }

        return ['period' => $period, 'side' => array_key_first($matches)] + reset($matches);
    }

    /** Official rule supplied by the owner: 客:主 additions; no signed/decimal inference. */
    public static function ratio(?string $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $value = mb_convert_kana($value, 'as', 'UTF-8');
        if (! preg_match('/^\s*([0-9]{1,6})\s*[:：]\s*([0-9]{1,6})\s*$/uD', $value, $m)) {
            return null;
        }

        return ['away' => (int) $m[1], 'home' => (int) $m[2]];
    }

    private function ratioPick(array $game, string $text): array
    {
        $error = fn (string $why) => ['market' => '比分格式讓分', 'error' => $why];
        $value = $game['play_value'] ?? '';
        $line = self::ratio($value);
        // A malformed ratio market must not be silently replaced by the recommendation.
        if (preg_match('/[:：]/u', $value) && ($game['play_type'] !== 1 || $line === null)) {
            return $error('比分格式讓分缺少有效場次盤口');
        }
        $text = str_replace('：', ':', mb_convert_kana($text, 'as', 'UTF-8'));
        $text = preg_replace('/[\s，,]+/u', '', $text);
        $text = preg_replace('/^推薦?/u', '', $text);
        preg_match('/^(全場|第一節|上半場)/u', $text, $period);
        if (($period[1] ?? '全場') !== '全場') {
            return $error('比分格式讓分時段無法由場次盤口確認');
        }
        $text = substr($text, strlen($period[0] ?? ''));
        $pattern = '/(?<![0-9.+−-])([0-9]{1,6}):([0-9]{1,6})(?![0-9.])/u';
        preg_match_all($pattern, $text, $ratios, PREG_SET_ORDER);
        foreach ($ratios as $ratio) {
            $explicit = ['away' => (int) $ratio[1], 'home' => (int) $ratio[2]];
            $line ??= $explicit;
            if ($explicit !== $line) {
                return $error('推薦讓分與場次盤口不一致');
            }
        }
        if ($line === null) {
            return $error('比分格式讓分缺少有效場次盤口');
        }
        $text = preg_replace($pattern, '', $text);
        $text = preg_replace('/^讓分|讓分$/u', '', $text);
        $choices = [];
        if ($text === '和局') {
            $choices['draw'] = ['side' => null, 'choice' => '和局'];
        }
        foreach (['away' => '客隊', 'home' => '主隊'] as $side => $choice) {
            if ($text === $choice || in_array($text, $this->aliases($game[$side]), true)) {
                $choices[$side] = compact('side', 'choice');
            }
        }
        if (count($choices) !== 1) {
            return $error('無法唯一辨識比分格式讓分隊伍或和局');
        }

        return ['period' => '全場', 'market' => '比分格式讓分', 'line' => $line['away'].':'.$line['home']] + reset($choices);
    }

    private function aliases(string $name): array
    {
        if ($name === '') {
            return [];
        }
        $aliases = [$name];
        for ($i = 1; $i <= mb_strlen($name) - 2; $i++) {
            if (! preg_match('/[0-9]/', mb_substr($name, $i - 1, 1))) {
                $aliases[] = mb_substr($name, $i);
            }
        }
        if (preg_match('/[A-Z]{2,}/', $name, $code)) {
            $aliases[] = $code[0];
        }

        return $aliases;
    }

    public static function opposite(string $line): string
    {
        return str_starts_with($line, '-') ? '+'.substr($line, 1) : '-'.ltrim($line, '+');
    }
}
