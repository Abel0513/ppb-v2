<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use App\Models\PpbGame;
use App\Services\Ppb\FixtureLookup;
use App\Services\Ppb\Fixtures\ResultLedger;
use App\Services\Ppb\Fixtures\SettlementWindow;
use App\Services\Ppb\GameMatchup;
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\LegacyUnsettledCount;
use App\Services\Ppb\ManuscriptStatus;
use App\Services\Ppb\SchedulePickDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Only the local V2 schedule and its active admin slots participate. */
final class JudgingSlots
{
    private ?JbotScoresClient $scores = null;

    private EspnNflScores $nfl;

    private int $discoveryErrors = 0;

    public function __construct(private SchedulePickDisplay $display, private ManualSportResolver $sports)
    {
        $this->nfl = new EspnNflScores;
    }

    public function discoveryErrors(): int
    {
        return $this->discoveryErrors;
    }

    public function eligible(?JbotScoresClient $scores = null)
    {
        $this->scores = $scores ?? $this->scores ?? app(JbotScoresClient::class);
        $this->discoveryErrors = 0;
        $this->nfl = new EspnNflScores;
        $now = CarbonImmutable::now('UTC');
        $window = [$now->subDays(14), $now->subHours(4)];
        $ids = PpbGame::query()->join('ppb_sport_fixtures as f', 'f.id', '=', 'ppb_games.fixture_id')
            ->whereBetween(DB::raw('COALESCE(ppb_games.starts_at, f.starts_at)'), [$window[0], $now])
            ->where(function ($q) use ($window) {
                $q->whereRaw('COALESCE(ppb_games.starts_at, f.starts_at) <= ?', [$window[1]]);
                foreach (['ppb_games.league', 'f.league'] as $column) {
                    $q->orWhere($column, 'like', '%NFL%')->orWhere($column, 'like', '%國家美式足球聯盟%');
                }
            })
            ->orderByRaw('COALESCE(ppb_games.starts_at, f.starts_at)')->pluck('ppb_games.id');

        $remoteIds = [];
        $manual = PpbGame::whereNull('fixture_id')->where('matchup_mode', 'manual')
            ->where('status', '!=', 'cancelled')->where(function ($q) use ($window, $now) {
                $q->where('recommended_at', '<', $window[1])
                    ->orWhere(fn ($nfl) => $nfl->where('recommended_at', '<', $now)
                        ->where(fn ($league) => $league->where('league', 'like', '%NFL%')->orWhere('league', 'like', '%國家美式足球聯盟%')));
            })
            ->orderByDesc('recommended_at')->orderBy('id')->cursor();
        foreach ($manual as $game) {
            // Keep the existing earliest/ambiguous local fixture policy, even outside the window.
            $fixture = FixtureLookup::forJudging($game);
            if ($fixture) {
                $nfl = EspnNflScores::supports((string) $game->league) || EspnNflScores::supports((string) $fixture->league);
                if (CarbonImmutable::parse($fixture->starts_at, 'UTC')->betweenIncluded($window[0], $nfl ? $now : $window[1])) {
                    $ids->push($game->id);
                }

                continue;
            }
            if ($this->manualExclusion($game) !== null || FixtureLookup::hasJudgingCandidates($game)) {
                Log::info('ppb.auto_judge', ['gid' => $game->id, 'reason' => $this->manualExclusion($game) ?? 'local fixture identity rejected']);

                continue;
            }
            if (! collect($this->readSlots($game, [], false))->contains(fn ($slot) => $slot['reason'] === null)) {
                continue;
            }
            // Discover lazily in snapshot(): settle bound/local games before spending on remote history.
            $remoteIds[] = $game->id;
        }

        return $ids->merge($remoteIds)->unique()->values();
    }

    private function manualExclusion(PpbGame $game): ?string
    {
        $number = $game->lotteryNumber();
        if (! is_string($number) || ! preg_match('/^[0-9]{1,10}$/D', $number) || $number === '8888') {
            return 'missing fixture identity';
        }
        if ($game->recommended_at && ($reason = JbotScoresClient::historyGapReason($game->recommended_at->toImmutable()))) {
            return $reason;
        }
        $now = CarbonImmutable::now('UTC');
        $latest = EspnNflScores::supports((string) $game->league) ? $now : $now->subHours(4);
        if ($game->starts_at && ! $game->starts_at->toImmutable()->utc()->betweenIncluded($now->subDays(14), $latest)) {
            return 'manual explicit kickoff outside judging window';
        }

        return null;
    }

    private function manualMatch(PpbGame $game, bool $lock): array
    {
        $identity = GameMatchup::resolve($game, null);
        if (! $game->recommended_at || ! $identity['league'] || ! $identity['away'] || ! $identity['home']
            || $identity['away'] === $identity['home']) {
            return ['error' => 'missing manual match identity'];
        }
        if (EspnNflScores::supports($identity['league'])) {
            $event = $this->nfl->lookup($identity, $game->starts_at?->toImmutable(), $lock);
            if (isset($event['start'])) {
                // Reject a previous meeting. This is only an identity check, never the final clock.
                if (CarbonImmutable::parse($event['start'], 'UTC')->lte($game->recommended_at)) {
                    return ['error' => 'ESPN NFL kickoff before recommendation'];
                }
                if (! $lock && ! $game->starts_at) {
                    EspnNflScores::rememberKickoff($game, $event['start']);
                }
            }

            return $event
                + ['identity' => $identity, 'sport' => 'NFL'];
        }
        $sport = $this->sports->resolve($identity['league'], $lock);
        if (! $sport) {
            return ['error' => 'manual league sport unmapped or ambiguous'];
        }
        $this->scores ??= app(JbotScoresClient::class);

        return $this->scores->manual($identity + ['sport' => $sport], $game->recommended_at->toImmutable()->utc(),
            $game->starts_at?->toImmutable(), $lock) + ['identity' => $identity, 'sport' => $sport];
    }

    private function recordFailure(int $id, array $failure): void
    {
        if ($failure['service_error'] ?? false) {
            $this->discoveryErrors++;
        }
        Log::info('ppb.auto_judge', ['gid' => $id, 'reason' => $failure['error']]);
    }

    public function snapshot(int $id, bool $lock = false, ?string &$nflReason = null): array
    {
        $nflReason = null;
        $game = PpbGame::find($id);

        return $game ? $this->readSnapshot($game, $lock, $nflReason) : [];
    }

    private function readSnapshot(PpbGame $game, bool $lock, ?string &$nflReason = null): array
    {
        $clock = app(GameStartTime::class);
        if ($game->status === 'cancelled') {
            return [];
        }
        $manual = $game->fixture_id === null;
        if ($manual && $game->matchup_mode !== 'manual') {
            return [];
        }
        $fixture = $manual ? FixtureLookup::forJudging($game, $lock) : null;
        $match = null;
        if ($manual && ! $fixture) {
            $reason = $this->manualExclusion($game);
            if ($reason !== null || FixtureLookup::hasJudgingCandidates($game, $lock)) {
                if (! $lock) {
                    Log::info('ppb.auto_judge', ['gid' => $game->id, 'reason' => $reason ?? 'local fixture identity rejected']);
                }

                return [];
            }
            if (! $lock && ! collect($this->readSlots($game, [], false))->contains(fn ($slot) => $slot['reason'] === null)) {
                return [];
            }
            $match = $this->manualMatch($game, $lock);
            if (isset($match['error'])) {
                if (! $lock) {
                    if (($match['sport'] ?? null) === 'NFL') {
                        $nflReason = $match['error'];
                    }
                    $this->recordFailure($game->id, $match);
                }

                return [];
            }
        }
        if ($lock) {
            // Lock candidates before the game, in the same order as official sync.
            $locked = $clock->lockGame($game);
            $identity = ['matchup_mode', 'matchup_text', 'league', 'away_team', 'home_team', 'recommended_at', 'starts_at', 'sport'];
            if ($manual) {
                foreach ($identity as $field) {
                    if ($locked->getRawOriginal($field) !== $game->getRawOriginal($field)) {
                        return [];
                    }
                }
            }
            $game = $locked;
        }
        $fixture ??= $clock->fixture($game);
        $id = $game->id;
        if ($game->status === 'cancelled') {
            return [];
        }
        $now = CarbonImmutable::now('UTC');
        $start = $match ? CarbonImmutable::parse($match['start'], 'UTC') : ($fixture ? $clock->actual($game, $fixture) : null);
        $isNfl = EspnNflScores::supports((string) ($match['identity']['league'] ?? $fixture?->league)) || EspnNflScores::supports((string) $game->league);
        if (! $start || ! $start->betweenIncluded($now->subDays(14), $isNfl ? $now : $now->subHours(4))) {
            return [];
        }
        // A single unnumbered JBOT row cannot identify one game of a local doubleheader.
        $day = $start->startOfDay();
        $duplicate = $fixture && DB::table('ppb_sport_fixtures as f')
            ->leftJoin('ppb_games as g', 'g.fixture_id', '=', 'f.id')
            ->where('f.id', '!=', $fixture->id)->where('f.league', $fixture->league)
            ->where('f.away_team', $fixture->away_team)->where('f.home_team', $fixture->home_team)
            ->whereRaw('COALESCE(g.starts_at, f.starts_at) >= ? AND COALESCE(g.starts_at, f.starts_at) < ?',
                [$day->utc(), $day->addDay()->utc()])->exists();
        $context = [
            'binding' => $game->fixture_id, 'fixture' => $fixture?->id,
            'start' => $start->utc()->toDateTimeString(), 'duplicate' => $duplicate, 'number' => $game->lotteryNumber(),
            'sport' => $match ? $match['sport'] : (config('ppb_schedule.jbot_sport_map.leagues', [])[$fixture->league] ?? config('ppb_schedule.jbot_sport_map.sports', [])[$fixture->sport] ?? null),
            'league' => $match['identity']['league'] ?? (string) $fixture->league, 'away' => $match['identity']['away'] ?? (string) $fixture->away_team, 'home' => $match['identity']['home'] ?? (string) $fixture->home_team,
            'play_type' => (int) $game->play_type, 'play_value' => $game->play_value,
        ];
        if ($isNfl) {
            $context['sport'] = 'NFL';
            if (! $match && ! $lock && ! collect($this->readSlots($game, $context, false))->contains(fn ($slot) => $slot['reason'] === null)) {
                return [];
            }
            // Remote manual discovery already located this event. Local games require an exact instant.
            $event = $match ?? $this->nfl->lookup($context, $start, $lock);
            if (isset($event['error'])) {
                if (! $lock) {
                    $nflReason = $event['error'];
                    $this->recordFailure($id, $event);
                }

                return [];
            }
            $context += ['score_source' => 'espn_nfl', 'event_id' => $event['event_id'], 'espn_score' => $event['score'],
                'recommended_at' => $game->getRawOriginal('recommended_at')];
        } elseif ($match) {
            $context += ['score_source' => 'manual_jbot', 'manual_score' => $match['score']];
        }

        return $this->readSlots($game, $context, $lock);
    }

    private function readSlots(PpbGame $game, array $context, bool $lock, bool $correction = false): array
    {
        $id = $game->id;
        $game->setRelation('assignments', $game->assignments()->where('status', 'active')->whereIn('kind', ['pick', 'bonus'])
            ->when($lock, fn ($q) => $q->lockForUpdate())->get());
        $rows = DB::table('ppb_submissions')->where('game_id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->get();
        if ($lock) {
            DB::table('ppb_evaluation_ratings')->where('source_type', 'v2')->whereIn('source_id', $rows->pluck('id'))->lockForUpdate()->get();
        }
        $cards = $this->display->load(collect([$game]), false)['assigned'];
        $slots = [];
        foreach ($game->assignments as $a) {
            $card = $cards[$a->id];
            [$type,$pick] = $card['_result_key'];
            $key = ['source_type' => $type, 'source_id' => $pick];
            $linked = $rows->where('assignment_id', $a->id);
            $row = $linked->first();
            $reason = null;
            if (! $correction && (! empty($card['is_win']) || ! empty($card['_stored_result']))) {
                $reason = 'existing result or manual reset';
            } elseif ($linked->count() > 1 || ($row && ($row->kind !== $a->kind || $row->submitted_analyst_id != $a->current_analyst_id ||
                ! ManuscriptStatus::formal($row->status)
                || ($row->status === 'changes_requested' && ! $row->submitted_at)))) {
                $reason = 'no unique submitted pick';
            }
            $text = trim((string) ($card['recommend_pick'] ?? ''));
            if ($text === '') {
                $text = trim((string) ($row->recommend_pick ?? ''));
            }
            if ($text === '') {
                $reason ??= 'missing recommendation';
            }
            if ($context !== [] && (! $context['sport'] || ! preg_match('/^[0-9]{1,10}$/D', $context['number'] ?? '') || $context['number'] === '8888'
                || ! $context['league'] || ! $context['away'] || ! $context['home'] || $context['away'] === $context['home'])) {
                $reason ??= 'missing fixture identity';
            }
            $slots[$a->id] = compact('context', 'key', 'text', 'reason') + ['author' => $a->current_analyst_id, 'submission' => $row?->id];
        }

        return $slots;
    }

    /** Before the ledger, auto-judge only inserted revision 1. Deleted admin accounts can also leave actor_id null. */
    public function adoptExisting(object $version, array $context, array $score): bool
    {
        if (! in_array($score['status'], ['Final', 'Cancelled', 'Postponed', 'Suspended'], true)) {
            return false;
        }
        $key = $version->fixture_key;
        $ids = $context['game_ids'] ?? [];
        if (str_starts_with($key, 'g:')) {
            $ids[] = (int) substr($key, 2);
        }
        if (str_starts_with($key, 'f:') && ! $ids) {
            $ids = PpbGame::where('fixture_id', (int) substr($key, 2))->pluck('id')->all();
        }
        if (! $ids) {
            return false;
        }

        $pending = DB::table('ppb_pick_results as r')->whereIn('r.game_id', $ids)
            ->whereNull('r.actor_id')->where('r.revision', 1)->whereIn('r.result_state', [1, 2])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ppb_fixture_decisions as d')
                ->whereColumn('d.pick_result_id', 'r.id'));
        $adopted = false;
        foreach ((clone $pending)->distinct()->pluck('r.game_id') as $gid) {
            $game = PpbGame::whereKey($gid)->lockForUpdate()->first();
            if (! $game || $game->status === 'cancelled') {
                continue;
            }
            $fixture = $game->fixture_id ?? FixtureLookup::forJudging($game)?->id;
            if (($fixture ? 'f:'.$fixture : 'g:'.$gid) !== $key) {
                continue;
            }
            $context['play_type'] = (int) $game->play_type;
            $context['play_value'] = $game->play_value;
            $context['number'] = $game->lotteryNumber();
            $results = (clone $pending)->where('r.game_id', $gid)->lockForUpdate()->get();
            $manual = DB::table('ppb_schedule_events')->where('game_id', $gid)->whereIn('event', ['pick.result_toggled', 'pick.result_rated'])
                ->pluck('detail_json')->map(fn ($detail) => json_decode($detail, true));
            foreach ($this->readSlots($game, $context, true, true) as $assignment => $slot) {
                if ($slot['reason']) {
                    continue;
                }
                $result = $results->first(fn ($r) => $r->source_type === $slot['key']['source_type'] && $r->source_id == $slot['key']['source_id']);
                if (! $result || $manual->contains(fn ($event) => ! is_array($event) || ($event['assignment_id'] ?? null) == $assignment ||
                    (($event['source_type'] ?? null) === $result->source_type && ($event['source_id'] ?? null) == $result->source_id))) {
                    continue;
                }
                if (DB::table('ppb_fixture_decisions')->where('assignment_id', $assignment)->exists()) {
                    continue;
                }
                $pick = app(RecommendationParser::class)->parse($context, $slot['text']);
                // Never erase a historical outcome on a parsing failure or incomplete period statistics.
                $decision = app(FinalScoreJudge::class)->judge($pick, $context['sport'], $score);
                if (isset($pick['error']) || ($decision['state'] === null && ! in_array($decision['reason'], ['push settlement unverified', 'void', 'pending'], true))) {
                    Log::warning('ppb.fixture.recheck_unresolved', ['assignment' => $assignment, 'reason' => $decision['reason']]);

                    continue;
                }
                $this->writeCorrection($version, $game, $assignment, $slot, $pick, $result, $decision, (int) $result->result_state);
                $adopted = true;
            }
        }

        return $adopted;
    }

    /** Called inside the version transaction. No network/GPT while holding locks. */
    public function correct(object $decision, object $version, array $context, array $score): void
    {
        $game = PpbGame::whereKey($decision->game_id)->lockForUpdate()->first();
        if (! $game || $game->status === 'cancelled') {
            return;
        }
        $fixture = $game->fixture_id ?? FixtureLookup::forJudging($game)?->id;
        if (($fixture ? 'f:'.$fixture : 'g:'.$game->id) !== $version->fixture_key) {
            return;
        }
        $context['play_type'] = (int) $game->play_type;
        $context['play_value'] = $game->play_value;
        $context['number'] = $game->lotteryNumber();
        $slot = $this->readSlots($game, $context, true, (bool) $decision->pick_result_id)[$decision->assignment_id] ?? null;
        if (! $slot || $slot['reason'] || ResultLedger::fingerprint($slot) !== $decision->pick_hash) {
            return;
        }
        $result = DB::table('ppb_pick_results')->where($slot['key'])->where('game_id', $game->id)
            ->whereNull('actor_id')->where('id', $decision->pick_result_id)->where('revision', $decision->revision)
            ->where('result_state', $decision->after_state)->lockForUpdate()->first();
        if ($decision->pick_result_id && ! $result) {
            return;
        }
        if (! $decision->pick_result_id && DB::table('ppb_pick_results')->where($slot['key'])->lockForUpdate()->exists()) {
            return;
        }
        $pick = json_decode($decision->pick_json, true, 512, JSON_THROW_ON_ERROR);
        $score['eligibility'] = SettlementWindow::state($context['sport'], $version->original_starts_at, $score);
        $outcome = app(FinalScoreJudge::class)->judge($pick, $context['sport'], $score);
        $this->writeCorrection($version, $game, $decision->assignment_id, $slot, $pick, $result, $outcome, $decision->after_state);
    }

    private function writeCorrection(object $version, PpbGame $game, int $assignment, array $slot, array $pick, ?object $result, array $outcome, int $before): void
    {
        $after = $outcome['state'] ?? 0;
        $revision = (int) $result?->revision;
        $resultId = $result?->id;
        if (! $result && $after) {
            $revision = 1;
            $resultId = DB::table('ppb_pick_results')->insertGetId($slot['key'] + [
                'game_id' => $game->id, 'result_state' => $after, 'created_at' => now(), 'updated_at' => now()]);
        } elseif ($result && $after !== (int) $result->result_state) {
            DB::table('ppb_pick_results')->where('id', $result->id)->update(['result_state' => $after, 'revision' => ++$revision, 'updated_at' => now()]);
        }
        ResultLedger::audit($version->id, $game->id, $assignment, $resultId, $revision, ResultLedger::fingerprint($slot),
            $pick, $before, $after, $outcome['reason']);
    }

    public function store(int $gid, int $assignment, array $snapshot, int $state, ?object $version = null, array $pick = []): bool
    {
        // Same game lock as PickResultToggle. Network calls finish before entering here.
        $hint = PpbGame::find($gid);
        if (! $hint || $hint->fixture_id !== $snapshot['context']['binding']) {
            return false;
        }
        try {
            $saved = DB::transaction(function () use ($gid, $assignment, $snapshot, $state, $hint, $version, $pick) {
                if ($version && DB::table('ppb_fixture_results')->where('fixture_key', $version->fixture_key)
                    ->orderByDesc('version')->lockForUpdate()->value('id') != $version->id) {
                    return false;
                }
                $current = $this->readSnapshot($hint, true)[$assignment] ?? null;
                if ($current !== $snapshot || $current['reason'] !== null || ! in_array($state, $version ? [0, 1, 2] : [1, 2], true)) {
                    return false;
                }

                if (! $state) {
                    if (! DB::table('ppb_fixture_decisions')->where('fixture_result_id', $version->id)->where('assignment_id', $assignment)->exists()) {
                        ResultLedger::audit($version->id, $gid, $assignment, null, 0, ResultLedger::fingerprint($current), $pick, null, 0, 'push');
                    }

                    return false;
                }
                $result = DB::table('ppb_pick_results')->insertGetId($current['key'] + [
                    'game_id' => $gid, 'result_state' => $state, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($version) {
                    ResultLedger::audit($version->id, $gid, $assignment, $result, 1, ResultLedger::fingerprint($current), $pick, null, $state, 'initial');
                }

                return true;
            }, 3);
        } catch (ModelNotFoundException $e) {
            if ($e->getModel() !== PpbGame::class) {
                throw $e;
            }

            return false;
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }

            return false;
        }
        if ($saved) {
            LegacyUnsettledCount::forgetToday();
        }

        return $saved;
    }
}
