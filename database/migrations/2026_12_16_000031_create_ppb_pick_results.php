<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ADM:2113-2140 toggleWin: one 勝負 state per old analyst_pick row (pick 1-5 and BONUS only).
// V2 keeps it here so imported and native slots share one source. Create only; no existing row changes.
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ppb_pick_results')) return;
        Schema::create('ppb_pick_results', function (Blueprint $t) {
            $t->id();
            // legacy = ppb_legacy_pick_contents.source_pick_id; assignment = ppb_assignments.id (native slot).
            $t->string('source_type', 12);
            $t->unsignedBigInteger('source_id');
            // No FK: the audit trail (ppb_schedule_events) also keeps game IDs after safe hard deletion.
            $t->unsignedBigInteger('game_id')->index();
            $t->tinyInteger('result_state'); // 0 未結算, 1 勝, 2 敗 (ADM:2129-2131)
            $t->unsignedBigInteger('revision')->default(1);
            $t->foreignId('actor_id')->nullable()->constrained('ppb_accounts')->nullOnDelete();
            $t->timestamps();
            $t->unique(['source_type', 'source_id'], 'ppb_pick_results_source_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ppb_pick_results');
    }
};
