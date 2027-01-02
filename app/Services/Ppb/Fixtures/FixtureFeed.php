<?php

namespace App\Services\Ppb\Fixtures;

use App\Models\PpbGame;
use App\Services\Ppb\FixtureLookup;
use App\Services\Ppb\GameMatchup;
use App\Services\Ppb\Judging\EspnNflScores;
use App\Services\Ppb\Judging\JbotScoresClient;
use App\Services\Ppb\Judging\ManualSportResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class FixtureFeed
{
    /** Local schedule only. Never substitute the recommendation date for kickoff. */
    public function day(?string $date, array $ids = [], bool $recoverManual = false): array
    {
        $from = $date ? CarbonImmutable::parse($date, 'Asia/Taipei')->utc() : null;
        $to = $from?->addDay();
        $byPrefix = static fn (string $prefix) => collect($ids)->filter(fn ($id) => str_starts_with($id, $prefix))->map(fn ($id) => (int) substr($id, 2));
        $fixtures = DB::table('ppb_sport_fixtures')->when($ids, fn ($q) => $q->whereIntegerInRaw('id', $byPrefix('f:')))->when($date, fn ($q) => $q->where('starts_at', '>=', $from)->where('starts_at', '<', $to))->get()->keyBy('id');
        $latest = DB::table('ppb_fixture_results')->when($ids, fn ($q) => $q->whereIn('fixture_key', $ids))->when($date, fn ($q) => $q->where('starts_at', '>=', $from)->where('starts_at', '<', $to))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ppb_fixture_results as newer')
                ->whereColumn('newer.fixture_key', 'ppb_fixture_results.fixture_key')->whereColumn('newer.version', '>', 'ppb_fixture_results.version'))->select('id');
        $results = DB::table('ppb_fixture_results')->whereIn('id', $latest)->get()->keyBy('fixture_key');
        $manualIds = $results->keys()->filter(fn ($id) => str_starts_with($id, 'g:'))->map(fn ($id) => (int) substr($id, 2));
        $games = PpbGame::query()->when($ids, fn ($q) => $q->where(fn ($q) => $q
            ->whereIntegerInRaw('fixture_id', $byPrefix('f:'))->orWhereIntegerInRaw('id', $byPrefix('g:'))
            ->orWhere(fn ($q) => $q->whereNull('fixture_id')->where('matchup_mode', 'manual')->whereIn('away_team', $fixtures->pluck('away_team')))))
            ->when($date, fn ($q) => $q->where(fn ($q) => $q->whereIn('fixture_id', $fixtures->keys())
                ->orWhere(fn ($q) => $q->where('starts_at', '>=', $from)->where('starts_at', '<', $to))
                ->orWhereIn('id', $manualIds)
                ->orWhere(fn ($q) => $q->whereNull('fixture_id')->where('matchup_mode', 'manual')
                    ->where('recommended_at', '<', $to)->where('recommended_at', '>=', $from->subDays(14)))))
            ->get();
        $rows = [];
        foreach ($results as $key => $result) {
            if (str_starts_with($key, 'x:')) {
                $rows[$key] = json_decode($result->identity_json, true, 512, JSON_THROW_ON_ERROR)
                    + ['start' => $result->starts_at, 'updated' => $result->observed_at, 'label' => null];
            }
        }
        foreach ($fixtures as $f) {
            $rows['f:'.$f->id] = ['league' => $f->league, 'away' => $f->away_team, 'home' => $f->home_team,
                'start' => $f->starts_at, 'label' => $f->sport, 'updated' => $f->updated_at ?? $f->created_at ?? null];
        }
        $resolver = new ManualSportResolver;
        foreach ($games as $game) {
            $id = $game->fixture_id ?? FixtureLookup::forJudging($game)?->id;
            $key = $id ? 'f:'.$id : 'g:'.$game->id;
            if (! isset($rows[$key])) {
                $f = $id ? DB::table('ppb_sport_fixtures')->find($id) : null;
                $rows[$key] = GameMatchup::resolve($game, $f) + [
                    'start' => $f?->starts_at ?? $results->get($key)?->starts_at,
                    'label' => $f?->sport ?? $game->sport, 'updated' => $f?->updated_at ?? null];
                if ($recoverManual && ! $id && ! $rows[$key]['start'] && $game->matchup_mode === 'manual' && $game->recommended_at && ! EspnNflScores::supports((string) $game->league)) {
                    $identity = GameMatchup::resolve($game, null);
                    $sport = $resolver->resolve($identity['league']);
                    if ($sport) {
                        $rows[$key]['label'] = $sport;
                        // Never use recommendation time as kickoff. Only a previously verified match is admissible.
                        if (! $game->starts_at) {
                            $rows[$key]['start'] = JbotScoresClient::verifiedStart($identity + ['sport' => $sport], $game->recommended_at->toImmutable()->utc());
                        }
                    }
                }
            }
            $rows[$key]['games'][] = $game;
        }
        $day = [];
        foreach ($rows as $key => $row) {
            $games = collect($row['games'] ?? []);
            $active = $games->where('status', '!=', 'cancelled');
            $relevant = $active->isEmpty() ? $games : $active;
            $starts = $relevant->map(fn ($g) => $g->getRawOriginal('starts_at'))->filter()->unique();
            $start = $starts->count() === 1 ? $starts->first() : $row['start'];
            if (! $start || ($date && ($start < $from->toDateTimeString() || $start >= $to->toDateTimeString()))) {
                continue;
            }
            $numbers = $relevant->map(fn ($g) => $g->lotteryNumber())->filter(fn ($n) => self::number($n) !== null)->uniqueStrict();
            $league = (string) $row['league'];
            $sport = EspnNflScores::supports($league) ? 'NFL' : (config('ppb_schedule.jbot_sport_map.leagues')[$league]
                ?? config('ppb_schedule.jbot_sport_map.sports')[$row['label']] ?? $row['label']);
            $result = $results->get($key);
            $identity = $result ? json_decode($result->identity_json, true, 512, JSON_THROW_ON_ERROR) : [];
            if ($result && ($result->starts_at !== $start || $identity['away'] !== $row['away'] || $identity['home'] !== $row['home']
                || ($identity['league'] !== $league && $sport !== 'NFL'))) {
                $result = null;
            }
            $day[$key] = [
                'start' => $start, 'league' => $league, 'sport' => $result ? $identity['sport'] : FixtureIdentity::sport((string) $sport, $league),
                'away' => $row['away'], 'home' => $row['home'],
                'number' => $numbers->count() === 1 ? $numbers->first() : null,
                'cancelled' => $games->isNotEmpty() && $active->isEmpty(),
                'updated' => max($row['updated'], $games->max(fn ($g) => $g->getRawOriginal('updated_at')), $result?->observed_at),
                'result' => $result, 'game_ids' => $active->pluck('id')->all(),
            ];
        }

        return $day;
    }

    /** Include independent x: fixtures even when no analyst has a game that day. */
    public function missingScoreSports(string $date, CarbonImmutable $now, bool $reportOnly = false): array
    {
        $day = $this->day($date, recoverManual: true);
        $linked = $reportOnly ? DB::table('ppb_fixture_events')
            ->whereIn('fixture_key', array_keys($day))
            ->where(fn ($q) => $q->whereNull('reason')->orWhere('reason', '等待來源比對'))
            ->pluck('fixture_key')->flip() : null;
        $cutoff = $now->utc()->subHours(4)->toDateTimeString();
        $targets = [];
        foreach ($day as $key => $fixture) {
            if (($reportOnly && ! isset($linked[$key])) || $fixture['cancelled'] || $fixture['start'] > $cutoff) {
                continue;
            }
            $score = json_decode($fixture['result']?->score_json ?? '{}', true);
            if (! isset($score['result']) && ! in_array($score['status'] ?? null, ['Postponed', 'Suspended', 'Cancelled'], true)) {
                $targets[$fixture['sport']] = true;
            }
        }

        return $targets;
    }

    public static function number(mixed $number): ?string
    {
        return (is_string($number) || is_int($number)) && (string) $number !== '0' && preg_match('/^\d{1,10}$/D', (string) $number) && (string) $number !== '8888' ? (string) $number : null;
    }

    public function list(?string $date, ?CarbonImmutable $since, array $ids = []): array
    {
        $items = [];
        if (! $date && ! $ids && $since) {
            // Discover changes by timestamp first. Include manual games whose effective key is a resolved fixture.
            $cut = $since->format('Y-m-d H:i:s.u');
            $changed = DB::table('ppb_fixture_results')->where('observed_at', '>', $cut)->distinct()->pluck('fixture_key')
                ->merge(DB::table('ppb_fixture_events')->whereNotNull('fixture_key')->where('updated_at', '>', $cut)->pluck('fixture_key'))
                ->merge(DB::table('ppb_sport_fixtures')->where('updated_at', '>', $cut)->pluck('id')->map(fn ($id) => 'f:'.$id));
            foreach (PpbGame::where('updated_at', '>', $cut)->cursor() as $game) {
                $fixture = $game->fixture_id ?? FixtureLookup::forJudging($game)?->id;
                $changed->push($fixture ? 'f:'.$fixture : 'g:'.$game->id);
            }
            $ids = $changed->unique()->values()->all();
            if (! $ids) {
                return [];
            }
        }
        // Keep SQL bind lists small even on an initial historical catch-up.
        $days = $ids ? array_chunk($ids, 400) : [[]];
        foreach ($days as $chunk) {
            $fixtures = $this->day($date, $chunk);
            $events = collect();
            foreach (array_chunk(array_keys($fixtures), 400) as $keys) {
                $events = $events->merge(DB::table('ppb_fixture_events')->whereIn('fixture_key', $keys)->get(['fixture_key', 'reason', 'event_key', 'updated_at']));
            }
            $events = $events->groupBy('fixture_key');
            foreach ($fixtures as $key => $row) {
                if ($chunk && ! in_array($key, $chunk, true)) {
                    continue;
                }
                $links = $events->get($key, collect());
                $updated = CarbonImmutable::parse(max($links->max('updated_at'), $row['updated']) ?? '1970-01-01', 'UTC');
                if ($since && $updated->lte($since)) {
                    continue;
                }
                $result = $row['result'];
                $start = CarbonImmutable::parse($row['start'], 'UTC');
                $score = $result ? json_decode($result->score_json, true, 512, JSON_THROW_ON_ERROR) : [];
                $status = $row['cancelled'] ? 'cancelled' : match ($score['status'] ?? null) {
                    'Suspended' => 'suspended','Final' => 'finished', 'Live' => 'live', 'Cancelled' => 'cancelled', 'Postponed' => 'postponed', 'Scheduled' => 'scheduled',
                    default => $start->isFuture() ? 'scheduled' : 'unknown',
                };
                $parts = ScoreBreakdown::split((string) $row['sport'], $status === 'finished' ? $score : ['status' => $status]);
                $items[] = [
                    'event_keys' => $links->whereIn('reason', [null, '等待來源比對'])->pluck('event_key')->values()->all(),
                    'original_starts_at' => CarbonImmutable::parse($result?->original_starts_at ?? $row['start'], 'UTC')->toIso8601ZuluString(),
                    'status_reason' => $row['cancelled'] ? '取消' : ($score['reason'] ?? null), 'settlement_status' => null,
                    'score' => $parts['score'], 'regulation_score' => $parts['score']['away'] === null ? null : $parts['score'],
                    'final_score' => $parts['final_score'] ?? null, 'period_scores' => $parts['periods'] ?? null,
                    'overtime' => $parts['overtime'] ?? null, 'market_stats' => $score['market_stats'] ?? null,
                    'fixture_id' => $key, 'sport' => $row['sport'], 'league' => $row['league'],
                    'away_team' => $row['away'], 'home_team' => $row['home'], 'starts_at' => $start->toIso8601ZuluString(),
                    'lottery_no' => $row['number'] ?? self::number($score['lottery_no'] ?? null),
                    'status' => $status, 'result_version' => $result?->version ?? 0,
                    'updated_at' => $updated->toISOString(), 'source' => $result?->source ?? 'manual',
                ];
            }

        }

        return collect($items)->sortBy([['starts_at', 'asc'], ['fixture_id', 'asc']])->values()->all();
    }
}
