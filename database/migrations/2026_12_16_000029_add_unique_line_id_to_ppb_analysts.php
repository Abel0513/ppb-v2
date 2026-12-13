<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

// Candidate only. V2 release migration/backup gate must authorize live execution.
return new class extends Migration {
    public function up():void
    {
        if(DB::table('ppb_analysts')->where('line_id','')->exists()
            || DB::table('ppb_analysts')->select('line_id')->whereNotNull('line_id')->groupBy('line_id')->havingRaw('COUNT(*) >= 2')->exists())throw new RuntimeException('ANALYST_LINE_ID_DUPLICATES_PRESENT');
        if(!Schema::hasIndex('ppb_analysts','ppb_analysts_line_id_uq'))Schema::table('ppb_analysts',fn(Blueprint $t)=>$t->unique('line_id','ppb_analysts_line_id_uq'));
    }
    public function down():void{throw new LogicException('ANALYST_LINE_ID_UNIQUE_ROLLBACK_REQUIRES_REVIEW');}
};
