<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use Illuminate\Support\Facades\DB;

/** Exact, evidenced league classification. Never infer from a team name or "other". */
final class ManualSportResolver
{
    private ?array $snapshot = null;

    public function resolve(string $league, bool $lock = false): ?string
    {
        $leagues = config('ppb_schedule.jbot_sport_map.leagues', []);
        if (isset($leagues[$league])) {
            return $leagues[$league];
        }
        $sports = DB::table('ppb_sport_fixtures')->where('league', $league)->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get(['league', 'sport'])->filter(fn ($row) => $row->league === $league)->pluck('sport')->all();
        if ($sports === []) {
            // Reviewed source: legacy-import-20261126/fixtures.json (e.g. Premier League = 足球).
            // New leagues use current fixture evidence; this is not a guessed league-name map.
            if ($this->snapshot === null) {
                $this->snapshot = [];
                $path = database_path('data/legacy-import-20261126/fixtures.json');
                $bytes = is_readable($path) ? file_get_contents($path) : false;
                $rows = is_string($bytes) ? json_decode($bytes, true) : [];
                foreach (is_array($rows) ? $rows : [] as $row) {
                    if (is_array($row) && is_string($row['league'] ?? null) && is_string($row['sport'] ?? null)) {
                        $this->snapshot[$row['league']][] = $row['sport'];
                    }
                }
            }
            $sports = $this->snapshot[$league] ?? [];
        }
        $codes = [];
        foreach ($sports as $sport) {
            $code = config('ppb_schedule.jbot_sport_map.sports', [])[$sport] ?? null;
            if (! $code) {
                return null;
            }
            $codes[$code] = true;
        }

        return count($codes) === 1 ? array_key_first($codes) : null;
    }
}
