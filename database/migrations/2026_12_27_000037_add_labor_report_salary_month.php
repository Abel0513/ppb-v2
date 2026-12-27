<?php
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

return new class extends Migration {
    public function up(): void
    {
        // Existing records already belong to their Taipei created_at month (owner's previous backfill).
        // Preflight before DDL: never resolve duplicates or missing provenance by deleting/guessing.
        $seen=[];
        foreach(DB::table('ppb_labor_reports')->orderBy('id')->get(['id','analyst_id','created_at']) as $row) {
            if(!$row->created_at) throw new RuntimeException('LABOR_MONTH_CREATED_AT_MISSING');
            $month=CarbonImmutable::parse($row->created_at,'UTC')->tz('Asia/Taipei')->format('Y-m');
            $key=$row->analyst_id.':'.$month;
            if(isset($seen[$key])) throw new RuntimeException('LABOR_MONTH_DUPLICATE_REQUIRES_REVIEW');
            $seen[$key]=true;
        }
        if(!Schema::hasColumn('ppb_labor_reports','salary_month')) Schema::table('ppb_labor_reports',function(Blueprint $t){
            $t->char('salary_month',7)->nullable();$t->longText('settlement_json')->nullable();
        });
        DB::transaction(function(){
            foreach(DB::table('ppb_labor_reports')->whereNull('salary_month')->orderBy('id')->lockForUpdate()->get(['id','created_at']) as $row) {
                DB::table('ppb_labor_reports')->where('id',$row->id)->update(['salary_month'=>CarbonImmutable::parse($row->created_at,'UTC')->tz('Asia/Taipei')->format('Y-m')]);
            }
        });
        if(!Schema::hasIndex('ppb_labor_reports','ppb_labor_analyst_month_unique')) Schema::table('ppb_labor_reports',fn(Blueprint $t)=>$t->unique(['analyst_id','salary_month'],'ppb_labor_analyst_month_unique'));
    }
    public function down(): void
    {
        // Old application assumes a single lifetime row: do not silently lose month provenance.
        if(DB::table('ppb_labor_reports')->exists()) throw new RuntimeException('LABOR_MONTH_ROLLBACK_REQUIRES_PRIVATE_BACKUP');
        Schema::table('ppb_labor_reports',function(Blueprint $t){$t->dropUnique('ppb_labor_analyst_month_unique');$t->dropColumn(['salary_month','settlement_json']);});
    }
};
