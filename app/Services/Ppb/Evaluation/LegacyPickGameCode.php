<?php
namespace App\Services\Ppb\Evaluation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Stored pick.game_id is independent of renumbered schedules (ADM:1770–1776). */
final class LegacyPickGameCode
{
    public static function stored(array $row):?string
    {
        if(($row['_source_type']??null)!=='legacy'||!Schema::hasColumn('ppb_legacy_pick_contents','legacy_pick_game_code'))return null;
        $value=DB::table('ppb_legacy_pick_contents')->where('source_pick_id',$row['_source_id'])->value('legacy_pick_game_code');
        return $value===null?null:(string)$value; // No trim, reconstruction, prefix conversion or format rewriting.
    }
}
