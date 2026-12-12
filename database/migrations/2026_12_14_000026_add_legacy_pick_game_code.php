<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 2026-12-12: preserve pay_analyst_pick.game_id verbatim at cutover; no backfill or legacy access. */
return new class extends Migration {
    public function up():void
    {
        if(!Schema::hasColumn('ppb_legacy_pick_contents','legacy_pick_game_code'))Schema::table('ppb_legacy_pick_contents',fn(Blueprint $table)=>$table->string('legacy_pick_game_code',30)->nullable());
    }
    public function down():void
    {
        if(Schema::hasColumn('ppb_legacy_pick_contents','legacy_pick_game_code'))Schema::table('ppb_legacy_pick_contents',fn(Blueprint $table)=>$table->dropColumn('legacy_pick_game_code'));
    }
};
