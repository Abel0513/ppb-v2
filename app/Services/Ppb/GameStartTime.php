<?php
namespace App\Services\Ppb;

use App\Models\PpbGame;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Schema};

/** Shared PR163/164 time resolution: explicit value, bound fixture, then read-only legacy lookup. */
final class GameStartTime
{
    /** Match official sync and admin edits: fixture first, then game. Never lock a replacement fixture out of order. */
    public function lockGame(PpbGame $hint): PpbGame
    {
        $fixture = $this->fixture($hint, true);
        $game = PpbGame::whereKey($hint->id)->lockForUpdate()->firstOrFail();
        abort_if((int)$game->fixture_id !== (int)$hint->fixture_id, 409, '賽事綁定已變更，請重新整理後再試。');

        return $game->setRelation('lockedFixture', $fixture);
    }

    public function fixture(PpbGame $game, bool $lock = false): ?object
    {
        if (!$lock && $game->relationLoaded('lockedFixture')) return $game->getRelation('lockedFixture');
        if (!$game->fixture_id || !Schema::hasTable('ppb_sport_fixtures')) return null;
        $query = DB::table('ppb_sport_fixtures')->where('id', $game->fixture_id);
        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public function actual(PpbGame $game, ?object $fixture = null, bool $lock = false): ?CarbonImmutable
    {
        if ($game->starts_at !== null) return $game->starts_at->toImmutable()->tz('Asia/Taipei');
        $fixture ??= $this->fixture($game, $lock);
        if (empty($fixture->starts_at)) $fixture = FixtureLookup::forGame($game);
        return $fixture?->starts_at ? CarbonImmutable::parse($fixture->starts_at, 'UTC')->tz('Asia/Taipei') : null;
    }

    public function articleTime(PpbGame $game, ?object $fixture = null): ?string
    {
        $start = $this->actual($game, $fixture) ?? $game->recommended_at?->toImmutable();
        return $start?->tz('Asia/Taipei')->format('n月j日 H:i');
    }

    public function hasStarted(PpbGame $game, bool $lock = false): bool
    {
        $start = $this->actual($game, lock: $lock);
        return $start !== null && CarbonImmutable::now('Asia/Taipei')->gte($start);
    }
}
