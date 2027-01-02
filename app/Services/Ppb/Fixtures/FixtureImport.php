<?php

namespace App\Services\Ppb\Fixtures;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FixtureImport
{
    public function __construct(private FixtureFeed $feed, private FixtureIdentity $identity, private ResultLedger $ledger) {}

    public static function observe(string $sport, string $date, array $rows, bool $odds = false, bool $seed = false): void
    {
        if (! $rows || ! Schema::hasTable('ppb_fixture_results')) {
            return;
        }
        try {
            app(self::class)->batch($sport, $date, $rows, $odds, $seed);
        } catch (\Throwable $error) {
            // A secondary write must not discard an already paid day response or cause a retry.
            if ($seed) {
                throw $error;
            }
            report($error);
        }
    }

    /** Cache replay fills missing finals only. A stale day cannot reverse an official correction. */
    public static function cachedFinals(string $sport, string $date, array $rows): void
    {
        $finals = array_filter($rows, fn ($row) => is_array($row) && in_array(strtolower((string) ($row['status'] ?? '')), ['final', 'finished'], true));
        if ($finals) {
            // Retain all candidates for ambiguity checks, even if just one is Final.
            self::observe($sport, $date, $rows, seed: true);
        }
    }

    private function review(string $key, array $game, ?string $fixture, ?string $reason): void
    {
        $values = ['fixture_key' => $fixture, 'reason' => $reason, 'event_json' => json_encode($game, JSON_THROW_ON_ERROR)];
        $old = DB::table('ppb_fixture_events')->where('event_key', $key)->first();
        if ($old && $old->fixture_key === $fixture && $old->reason === $reason && json_decode($old->event_json, true) == $game) {
            return;
        }
        DB::table('ppb_fixture_events')->updateOrInsert(['event_key' => $key], $values + ['updated_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
    }

    /** No schedule or assignment writes. Data from scores.id is never a lottery number. */
    public function batch(?string $sport, string $date, array $rows, bool $odds = false, bool $seed = false, bool $backfill = false, ?array $oddsTargets = null): void
    {
        $report = $sport === null;
        Cache::lock('ppb:fixture-import:'.$date, 180)->block(30, function () use ($rows, $date, $report, $sport, $odds, $seed, $backfill, $oddsTargets) {
            $local = $this->feed->day($date, recoverManual: true);
            $incoming = [];
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $start = FixtureIdentity::kickoff($report ? ($row['starts_at'] ?? null) : ($row['time'] ?? null), $date);
                $league = $row['league'] ?? null;
                $away = $row[$report ? 'away_team' : 'away'] ?? null;
                $home = $row[$report ? 'home_team' : 'home'] ?? null;
                $label = $sport ?? ($row['sport'] ?? null);
                foreach ([$league, $away, $home, $label] as $field) {
                    if (! is_string($field) || trim($field) === '' || mb_strlen($field) > 150) {
                        continue 2;
                    }
                }
                $code = $sport ?? FixtureIdentity::sport($label, $league);
                $game = compact('league', 'away', 'home', 'start') + ['sport' => $code];
                $eventKey = $report ? ($row['event_key'] ?? null) : 'jbot:'.hash('sha256', json_encode([$date, $game, $row['lottery_no'] ?? null]));
                if (! is_string($eventKey) || trim($eventKey) === '' || mb_strlen($eventKey) > 190 || ($report && str_starts_with($eventKey, 'jbot:'))) {
                    continue;
                }
                if (! $start || CarbonImmutable::parse($start, 'UTC')->tz('Asia/Taipei')->toDateString() !== $date) {
                    $this->review($eventKey, $game, null, '無法確認開賽時間');

                    continue;
                }
                $incoming[] = [$game, $eventKey, $row];
            }
            $groups = [];
            foreach ($incoming as $i => [$game]) {
                $groups[$game['sport']][FixtureIdentity::league($game['sport'], $game['league'])][$i] = $game;
            }
            foreach ($incoming as $i => [$game,$eventKey,$row]) {
                $candidates = array_filter($local, fn ($f) => $this->identity->matches($game, $f));
                if ($oddsTargets !== null && ! array_intersect_key($candidates, $oddsTargets)) {
                    continue;
                }
                $duplicate = false;
                if (! $report) {
                    foreach ($groups[$game['sport']][FixtureIdentity::league($game['sport'], $game['league'])] as $j => $other) {
                        if ($i !== $j && ($this->identity->matches($game, $other) || ($candidates && $this->identity->matches(reset($candidates), $other)))) {
                            $duplicate = true;
                            break;
                        }
                    }
                }
                if (count($candidates) > 1 || $duplicate || ! $this->identity->sameTeams($game['sport'], $game['league'], $game, $game)) {
                    $this->review($eventKey, $game, null, '場次或隊名不唯一');

                    continue;
                }
                $key = array_key_first($candidates);
                $link = $report ? DB::table('ppb_fixture_events')->where('event_key', $eventKey)->first() : null;
                $oldKey = $link?->fixture_key;
                $timestamp = $report ? FixtureIdentity::kickoff($row['updated_at'] ?? null, '') : null;
                $previous = $link ? json_decode($link->event_json, true) : [];
                if ($timestamp && $timestamp < ($previous['timestamp'] ?? '')) {
                    continue;
                }
                if ($timestamp) {
                    $game['timestamp'] = $timestamp;
                }
                // Only an already bound event with a confirmed interruption can move across dates.
                if ($oldKey && ! $key && str_starts_with($oldKey, 'x:') && $timestamp && $timestamp > ($previous['timestamp'] ?? '')) {
                    $last = ResultLedger::latest($oldKey);
                    if ($last && in_array(json_decode($last->score_json, true)['status'], ['Postponed', 'Suspended'], true)) {
                        $original = json_decode($last->identity_json, true) + ['start' => $game['start']];
                        if ($this->identity->matches($original, $game)) {
                            $moved = $this->ledger->record($oldKey, $original, ['status' => 'Scheduled', 'reason' => '補賽'], 'csda', expectedId: $last->id);
                            if ($moved->starts_at === $game['start']) {
                                $local[$oldKey] = $original;
                                $this->review($eventKey, $game, $oldKey, '等待來源比對');

                                continue;
                            }
                        }
                    }
                }
                if ($oldKey && $oldKey !== $key) {
                    $this->review($eventKey, $game, $oldKey, '開賽時間或對戰變更，請確認');

                    continue;
                }
                $key ??= 'x:'.substr(hash('sha256', json_encode(array_diff_key($game, ['timestamp' => 1]))), 0, 28);
                $match = $local[$key] ?? $game;
                $old = ResultLedger::latest($key);
                $prior = $old ? json_decode($old->score_json, true, 512, JSON_THROW_ON_ERROR) : [];
                if ($old && (($old->starts_at !== $match['start'] && ! (str_starts_with($key, 'f:') && in_array($prior['status'], ['Postponed', 'Suspended'], true))) || json_decode($old->identity_json, true) != array_intersect_key($match, array_flip(['sport', 'league', 'away', 'home'])))) {
                    $this->review($eventKey, $game, null, '原賽程識別已變更');

                    continue;
                }
                if ($report) {
                    if (! isset($local[$key])) {
                        $this->ledger->record($key, $game, ['status' => 'Scheduled'], 'csda');
                    }
                    $this->review($eventKey, $game, $key, (! $old || $old->source === 'csda') ? '等待來源比對' : null);
                } else {
                    $number = FixtureFeed::number($odds ? ($row['id'] ?? null) : ($row['lottery_no'] ?? null));
                    if ($number && isset($match['number']) && $number !== $match['number']) {
                        $this->review($eventKey, $game, null, '運彩編號不一致');

                        continue;
                    }
                    if ($number && FixtureFeed::number($prior['lottery_no'] ?? null) && $number !== (string) $prior['lottery_no']) {
                        $this->review($eventKey, $game, null, '已存運彩編號不一致');

                        continue;
                    }
                    if ($odds) {
                        if (! $number || FixtureFeed::number($prior['lottery_no'] ?? null)) {
                            continue;
                        }
                        $score = ['status' => 'Scheduled'];
                    } else {
                        $score = self::normalize($row);
                        if (! $score || (($seed || $backfill) && $score['status'] !== 'Final') || ($prior && $score['status'] === 'Unknown')) {
                            continue;
                        }
                        if ($seed && $old && isset($prior['result'])) {
                            continue;
                        }
                    }
                    if ($number) {
                        $score['lottery_no'] = $number;
                    }
                    // Only a fresh, demonstrably different result may regrade a previous final.
                    $baseline = $seed || $backfill;
                    if ($backfill && $old && $old->source === 'jbot' && ($prior['status'] ?? null) === 'Final' && isset($prior['result'])) {
                        foreach (['home', 'away'] as $side) {
                            if ($prior['result'][$side]['score'] !== $score['result'][$side]['score']) {
                                $baseline = false;
                            }
                        }
                    }
                    if ($odds && $old) {
                        $this->ledger->fillNumber($key, $old->id, $number);
                    } else {
                        $this->ledger->record($key, $match, $score, 'jbot', seed: $odds || $baseline, expectedId: $backfill ? $old?->id : null);
                    }
                    DB::table('ppb_fixture_events')->where('fixture_key', $key)->where('reason', '等待來源比對')->update(['reason' => null]);
                    DB::table('ppb_fixture_events')->where('event_key', $eventKey)->delete();
                }
                $local[$key] = $match;
            }
        });
    }

    public static function normalize(array $row): ?array
    {
        $status = match (strtolower((string) ($row['status'] ?? ''))) {
            'final','finished' => 'Final','live','inprogress','in progress' => 'Live','scheduled' => 'Scheduled',
            'canceled','cancelled' => 'Cancelled','postponed' => 'Postponed','suspended' => 'Suspended',default => 'Unknown',
        };
        $score = ['status' => $status];
        $reason = $row['status_reason'] ?? null;
        $score['reason'] = in_array($reason, ['延期', '取消', '中斷', '補賽', '重賽', '提前結束'], true) ? $reason : match ($status) {
            'Cancelled' => '取消','Postponed' => '延期','Suspended' => '中斷',default => null
        };
        if (($row['status_reason'] ?? null) === '未成立') {
            $score['reason'] = '未成立';
        }
        if (isset($row['venue_timezone']) && in_array($row['venue_timezone'], timezone_identifiers_list(), true)) {
            $score['venue_timezone'] = $row['venue_timezone'];
        }
        if (isset($row['resumed_at']) && is_string($row['resumed_at']) && strlen($row['resumed_at']) > 10) {
            $score['resumed_at'] = FixtureIdentity::kickoff($row['resumed_at'], '');
        }
        if ($status !== 'Final') {
            return $score;
        }
        foreach (['away', 'home'] as $side) {
            $team = $row['result'][$side] ?? [];
            if (! is_int($team['score'] ?? null) || $team['score'] < 0) {
                return null;
            }
            $score['result'][$side] = ['score' => $team['score'], 'box' => $team['box'] ?? null];
        }
        if (isset($row['regulation_score'])) {
            $score['regulation'] = ['away' => $row['regulation_score']['away'] ?? null, 'home' => $row['regulation_score']['home'] ?? null];
        }
        if (! empty($row['overtime']) || ! empty($row['shootout'])) {
            $score['overtime'] = true;
        }
        foreach (['corners', 'first_half_corners', 'second_half_corners'] as $stat) {
            $corners = $row['market_stats'][$stat] ?? null;
            if (is_int($corners['away'] ?? null) && is_int($corners['home'] ?? null) && min($corners['away'], $corners['home']) >= 0) {
                $score['market_stats'][$stat] = ['away' => $corners['away'], 'home' => $corners['home']];
            }
        }

        return $score;
    }
}
