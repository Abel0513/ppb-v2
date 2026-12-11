<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** P9 / ULF:219; owner verified unique exact-name identity on 2026-12-11. Insert-only. */
return new class extends Migration {
    private const SOURCE='exact_name_20261211';
    public function up():void
    {
        DB::transaction(function(){
            foreach([3,5,35] as $id){
                if(DB::table('ppb_legacy_analyst_links')->where('legacy_analyst_id',$id)->exists())continue;
                if(!DB::table('ppb_analysts')->where('id',$id)->exists())throw new RuntimeException('PPB_AUTHOR_LINK_TARGET_MISSING');
                DB::table('ppb_legacy_analyst_links')->insertOrIgnore(['legacy_analyst_id'=>$id,'analyst_id'=>$id,'source'=>self::SOURCE,'created_at'=>now(),'updated_at'=>now()]);
            }
        });
    }
    public function down():void
    {
        foreach([3,5,35] as $id)DB::table('ppb_legacy_analyst_links')->where('legacy_analyst_id',$id)->where('analyst_id',$id)->where('source',self::SOURCE)->delete();
    }
};
