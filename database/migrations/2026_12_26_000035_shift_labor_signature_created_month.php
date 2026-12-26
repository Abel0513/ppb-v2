<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\{DB,Schema};

/** Owner 2026-12-26: only the two verified records, only created_at, UTC storage. */
return new class extends Migration {
    public function up(): void { $this->shift(false); }
    public function down(): void { $this->shift(true); }
    private function shift(bool $reverse): void
    {
        if (!Schema::hasTable('ppb_labor_reports')) return;
        DB::transaction(function () use ($reverse) {
            foreach ([ [1,49,'09:28:43'], [3,3,'14:37:41'] ] as [$id,$analyst,$time]) {
                $old='2026-12-25 '.$time; $new='2026-11-25 '.$time;
                DB::table('ppb_labor_reports')->where('id',$id)->where('analyst_id',$analyst)
                    ->where('created_at',$reverse?$new:$old)->update(['created_at'=>$reverse?$old:$new]);
            }
        });
    }
};
