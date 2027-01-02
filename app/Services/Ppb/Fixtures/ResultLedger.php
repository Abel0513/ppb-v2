<?php

namespace App\Services\Ppb\Fixtures;

use App\Services\Ppb\Judging\JudgingSlots;
use App\Services\Ppb\LegacyUnsettledCount;
use Illuminate\Support\Facades\DB;

final class ResultLedger
{
    public static function latest(string $key): ?object
    {
        return DB::table('ppb_fixture_results')->where('fixture_key', $key)->orderByDesc('version')->first();
    }

    /** Lottery metadata is not a score correction. Keep the same result version and decision IDs. */
    public function fillNumber(string $key, int $expectedId, string $number): void
    {
        DB::transaction(function () use ($key, $expectedId, $number) {
            $latest = DB::table('ppb_fixture_results')->where('fixture_key', $key)->orderByDesc('version')->lockForUpdate()->first();
            if ($latest?->id !== $expectedId) {
                return;
            }
            $score = json_decode($latest->score_json, true, 512, JSON_THROW_ON_ERROR);
            if (FixtureFeed::number($score['lottery_no'] ?? null)) {
                return;
            }
            $score['lottery_no'] = $number;
            DB::table('ppb_fixture_results')->where('id', $expectedId)->update([
                'score_json' => json_encode($score, JSON_THROW_ON_ERROR),
                'observed_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, 3);
    }

    // Recheck expired interruptions under the same lock as score corrections.
    public function expire(): void
    {
        DB::table('ppb_fixture_results')->whereIn('score_json->status', ['Postponed', 'Suspended'])
            ->where('score_json->eligibility', 'pending')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ppb_fixture_results as newer')
                ->whereColumn('newer.fixture_key', 'ppb_fixture_results.fixture_key')->whereColumn('newer.version', '>', 'ppb_fixture_results.version'))
            ->chunkById(100, function ($events) {
                foreach ($events as $event) {
                    $game = json_decode($event->identity_json, true) + ['start' => $event->starts_at];
                    $score = json_decode($event->score_json, true);
                    if (SettlementWindow::state($game['sport'], $event->original_starts_at, $score) === 'void') {
                        $this->record($event->fixture_key, $game, $score, $event->source, expectedId: $event->id);
                    }
                }
            });
    }

    public function record(string $key, array $game, array $score, string $source, bool $seed = false, ?int $expectedId = null): object
    {
        return DB::transaction(function () use ($key, $game, $score, $source, $seed, $expectedId) {
            $old = DB::table('ppb_fixture_results')->where('fixture_key', $key)->orderByDesc('version')->lockForUpdate()->first();
            $identity = array_intersect_key($game, array_flip(['sport', 'league', 'away', 'home']));
            $original = $old?->original_starts_at ?? $game['start'];
            if ($old) {
                $prior = json_decode($old->score_json, true, 512, JSON_THROW_ON_ERROR);
                if ($expectedId && $old->id != $expectedId) {
                    return $old;
                }
                $interrupted = in_array($prior['status'], ['Suspended', 'Postponed'], true);
                if (($old->starts_at !== $game['start'] && ! ($interrupted && ($expectedId || str_starts_with($key, 'f:')))) || json_decode($old->identity_json, true) != $identity) {
                    throw new \DomainException('Fixture identity changed before settlement');
                }
                if ($seed && ($prior['status'] !== 'Final' || isset($prior['result'])) && ! in_array($prior['status'], ['Scheduled', 'Unknown', 'Live'], true)) {
                    return $old;
                }
                if (isset($prior['lottery_no'])) {
                    $score['lottery_no'] ??= $prior['lottery_no'];
                }
                if (isset($prior['market_stats'])) {
                    $score['market_stats'] ??= $prior['market_stats'];
                }
                if (isset($prior['venue_timezone'])) {
                    $score['venue_timezone'] ??= $prior['venue_timezone'];
                }
                if ($interrupted && $original !== $game['start']) {
                    $score['resumed_at'] ??= $game['start'];
                }
                if (! $interrupted && isset($prior['resumed_at'])) {
                    $score['resumed_at'] ??= $prior['resumed_at'];
                }
                if (isset($score['resumed_at'])) {
                    $score['reason'] ??= '補賽';
                }
                if ($score['status'] === 'Final' && $interrupted) {
                    $score['reason'] ??= '補賽';
                    if ($original !== $game['start']) {
                        $score['resumed_at'] ??= $game['start'];
                    }
                    if (! isset($score['resumed_at'])) {
                        $score['unverified_resume'] = true;
                    }
                }
                if ($score['status'] === 'Final' && isset($prior['unverified_resume']) && ! isset($score['resumed_at'])) {
                    $score['unverified_resume'] = true;
                }
                $score['eligibility'] = SettlementWindow::state($game['sport'], $original, $score);
                if ($prior == $score && $old->starts_at === $game['start'] && $old->source === $source) {
                    return $old;
                }
            }
            $score['eligibility'] = SettlementWindow::state($game['sport'], $original, $score);
            $id = DB::table('ppb_fixture_results')->insertGetId([
                'fixture_key' => $key, 'version' => ($old?->version ?? 0) + 1, 'source' => $source,
                'identity_json' => json_encode($identity, JSON_THROW_ON_ERROR),
                'starts_at' => $game['start'], 'original_starts_at' => $original,
                'score_json' => json_encode($score, JSON_THROW_ON_ERROR),
                'observed_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            $new = DB::table('ppb_fixture_results')->find($id);
            $slots = app(JudgingSlots::class);
            $changed = false;
            if ($old) {
                $decisions = DB::table('ppb_fixture_decisions')->where('fixture_result_id', $old->id)->get();
                foreach ($decisions as $decision) {
                    $slots->correct($decision, $new, $game, $score);
                }
                $changed = $decisions->isNotEmpty();
            }
            if ((! $seed && $slots->adoptExisting($new, $game, $score)) || $changed) {
                DB::afterCommit(fn () => LegacyUnsettledCount::forgetToday());
            }

            return $new;
        }, 3);
    }

    public static function fingerprint(array $slot): string
    {
        $game = $slot['context'];

        return hash('sha256', json_encode([$slot['author'], $slot['submission'], $slot['text'], $game['play_type'], $game['play_value']], JSON_THROW_ON_ERROR));
    }

    public static function audit(int $versionId, int $game, int $assignment, ?int $result, int $revision, string $hash, array $pick, ?int $before, int $after, string $reason): void
    {
        DB::table('ppb_fixture_decisions')->insert([
            'fixture_result_id' => $versionId, 'game_id' => $game, 'assignment_id' => $assignment,
            'pick_result_id' => $result, 'revision' => $revision, 'pick_hash' => $hash,
            'pick_json' => json_encode($pick, JSON_THROW_ON_ERROR), 'before_state' => $before, 'after_state' => $after,
            'reason' => $reason, 'created_at' => now('UTC'),
        ]);
    }
}
