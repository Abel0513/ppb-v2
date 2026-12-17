<?php

namespace App\Services\Ppb\Schedule;

final class JbotTeam
{
    private static function normalize(string $s): string
    {
        $s = class_exists(\Normalizer::class) ? (\Normalizer::normalize($s, \Normalizer::FORM_KC) ?: $s) : mb_convert_kana($s, 'KVas');

        return preg_replace('/[\s\p{Z}\p{P}\p{S}]+/u', '', mb_strtolower($s));
    }

    public static function key(string $s): string
    {
        $s = self::normalize($s);
        foreach (config('ppb_schedule.jbot_team_aliases', []) as $alias => $canonical) {
            if ($s === self::normalize((string) $alias)) {
                return self::normalize((string) $canonical);
            }
        }

        return $s;
    }
}
