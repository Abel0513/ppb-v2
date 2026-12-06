<?php
namespace App\Services\Ppb\Line;

use Illuminate\Support\Facades\DB;

final class LineAudit
{
    /** Callers pass only fixed codes/internal row IDs; never exception text, HTTP bodies or identity tokens. */
    public static function event(int $game, string $event, array $details = [], ?int $actor = null): void
    {
        DB::table('ppb_schedule_events')->insert(['game_id' => $game, 'actor_id' => $actor, 'event' => $event,
            'detail_json' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }
}
