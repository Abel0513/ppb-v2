<?php

namespace App\Services\Ppb\Fixtures;

use App\Services\Ppb\Schedule\JbotTeam;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FixtureIdentity
{
    private array $aliases = [];

    public function __construct()
    {
        if (Schema::hasTable('ppb_fixture_aliases')) {
            foreach (DB::table('ppb_fixture_aliases')->get() as $row) {
                $this->aliases[$row->sport][self::league($row->sport, $row->league)][JbotTeam::key($row->alias)] = JbotTeam::key($row->canonical);
            }
        }
    }

    public static function sport(string $label, string $league): string
    {
        $generic = config('ppb_schedule.jbot_sport_map.sports')[$label] ?? match (strtoupper($label)) {
            'NHL','HOCKEY','ICE HOCKEY' => 'ICE','NBL','KBL','BASKETBALL' => 'BSK','美式足球' => 'NFL','SOCCER' => 'FTB','BASEBALL' => 'BSE',default => $label
        };
        $specific = config('ppb_schedule.jbot_sport_map.leagues')[$league] ?? null;
        if ($specific === 'NBA' && $generic === 'BSK') {
            return 'NBA';
        }
        if ($specific && $generic === 'BSE' && in_array($specific, ['MLB', 'NPB', 'CPB', 'KBO'], true)) {
            return $specific;
        }

        return $generic;
    }

    public static function league(string $sport, string $league): string
    {
        return match ($sport) {
            'ICE' => in_array($league, ['NHL', '國家冰球', '國家冰球聯盟', '北美冰球聯盟'], true) ? 'NHL' : $league,
            'BSK' => in_array($league, ['澳洲職籃', '國家籃球聯賽-澳洲', '國家籃球聯賽(澳洲)', 'NBL', '澳洲籃球聯賽', '澳洲國家籃球聯賽', '澳洲職業籃球聯賽'], true) ? '澳洲職籃' : $league,
            'NFL' => in_array($league, ['NFL', '國家美式足球聯盟'], true) ? 'NFL' : $league,
            default => $league,
        };
    }

    public function sameTeams(string $sport, string $league, array $a, array $b): bool
    {
        $map = $this->aliases[$sport][self::league($sport, $league)] ?? [];
        $name = static fn ($v) => $map[JbotTeam::key($v)] ?? JbotTeam::key($v);

        return $name($a['away']) !== '' && $name($a['home']) !== '' && $name($a['away']) !== $name($a['home'])
            && $name($a['away']) === $name($b['away']) && $name($a['home']) === $name($b['home']);
    }

    public static function kickoff(mixed $raw, string $date): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        if (preg_match('/^\d{1,2}:\d\d(:\d\d)?$/D', $raw)) {
            $raw = "$date $raw";
        }
        if (! preg_match('/^\d{4}-\d\d-\d\d[T ]\d{1,2}:\d\d(?::\d\d(?:\.\d+)?)?(?:Z|[+-]\d\d:\d\d)?$/D', $raw)
            || date_parse($raw)['error_count'] || date_parse($raw)['warning_count']) {
            return null;
        }
        try {
            return CarbonImmutable::parse($raw, 'Asia/Taipei')->utc()->toDateTimeString();
        } catch (\Exception) {
            return null;
        }
    }

    public function matches(array $a, array $b): bool
    {
        if (empty($a['sport']) || empty($a['league']) || empty($a['away']) || empty($a['home']) || empty($b['away']) || empty($b['home'])) {
            return false;
        }

        return $a['sport'] === $b['sport'] && self::league($a['sport'], $a['league']) === self::league($b['sport'], $b['league'])
            && $this->sameTeams($a['sport'], $a['league'], $a, $b)
            && abs(strtotime($a['start'].' UTC') - strtotime($b['start'].' UTC')) <= 900;
    }
}
