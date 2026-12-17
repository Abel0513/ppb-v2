<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

final class RecommendationParser
{
    /** A colon score is not a signed point line. No verified settlement rule. */
    public static function hasRatio(string $text): bool
    {
        return preg_match('/[0-9０-９]\s*[:：]\s*[0-9０-９]/u', $text) === 1;
    }

    /** Lines in the returned pick are relative to the selected team. */
    public function parse(array $game, string $text): array
    {
        if (str_contains($text, '角球')) {
            $description = '角球';
            if (preg_match('/大小([0-9]+(?:\.[0-9]+)?)[，,]?(小|大)分?$/uD', $text, $corner)) {
                $description .= ' '.$corner[2].'分 '.$corner[1];
            }

            return ['error' => '角球無比分資料', 'market' => '角球', 'description' => $description];
        }
        if (self::hasRatio($text)) {
            // Set a market so the generic GPT fallback cannot reinterpret the ratio.
            return ['market' => '比分格式', 'error' => '比分格式結算規則未核實'];
        }
        if (preg_match('/^(?:推薦?)?(?:全場)?兩隊是否都進球[:：,，]?(是|否)$/uD', preg_replace('/\s+/u', '', $text), $both)) {
            return ['period' => '全場', 'market' => '兩隊是否都進球', 'side' => null, 'choice' => $both[1], 'line' => null];
        }
        $text = str_replace(['•', '七六人'], ['.', '76人'], $text);
        $text = preg_replace('/[\s，,]+/u', '', $text);
        $text = preg_replace('/^推薦?/u', '', $text);
        preg_match('/^(全場|第一節|上半場)/u', $text, $match);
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
            $aliases = [$name];
            for ($i = 1; $i <= mb_strlen($name) - 2; $i++) {
                $suffix = mb_substr($name, $i);
                if (! preg_match('/[0-9]/', mb_substr($name, $i - 1, 1))) {
                    $aliases[] = $suffix;
                }
            }
            if (preg_match('/[A-Z]{2,}/', $name, $code)) {
                $aliases[] = $code[0];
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

    public static function opposite(string $line): string
    {
        return str_starts_with($line, '-') ? '+'.substr($line, 1) : '-'.ltrim($line, '+');
    }
}
