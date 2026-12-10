<?php
namespace App\Services\Ppb;

use App\Models\PpbGame;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

/** Shared PR163/164 time resolution: explicit game value, then its ID-bound fixture. */
final class GameStartTime
{
    public const CLOSED_MESSAGE = '此場比賽已開賽，無法上傳。';

    public function fixture(PpbGame $game, bool $lock = false): ?object
    {
        if (!$game->fixture_id || !Schema::hasTable('ppb_sport_fixtures')) return null;
        $query = DB::table('ppb_sport_fixtures')->where('id', $game->fixture_id);
        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public function actual(PpbGame $game, ?object $fixture = null, bool $lock = false): ?CarbonImmutable
    {
        if ($game->starts_at !== null) return $game->starts_at->toImmutable()->tz('Asia/Taipei');
        $fixture ??= $this->fixture($game, $lock);
        return $fixture?->starts_at ? CarbonImmutable::parse($fixture->starts_at, 'UTC')->tz('Asia/Taipei') : null;
    }

    public function hasStarted(PpbGame $game, bool $lock = false): bool
    {
        $start = $this->actual($game, lock: $lock);
        return $start !== null && CarbonImmutable::now('Asia/Taipei')->gte($start);
    }

    public function assertUploadOpen(PpbGame $game, bool $lock = false): void
    {
        if ($this->hasStarted($game, $lock)) throw ValidationException::withMessages(['kickoff' => self::CLOSED_MESSAGE]);
    }
}
