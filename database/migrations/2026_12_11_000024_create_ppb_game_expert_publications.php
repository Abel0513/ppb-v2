<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner-authorized create-only game-level Expert identity. No backfill or legacy writes. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('ppb_game_expert_publications', function (Blueprint $t) {
            $t->engine='InnoDB';$t->id();
            $t->foreignId('game_id')->unique()->constrained('ppb_games')->restrictOnDelete();
            $t->string('wp_site',120);$t->unsignedBigInteger('wp_expert_id')->nullable();
            $t->char('wp_request_id',36)->nullable();$t->string('status',16)->default('pending');
            $t->char('payload_sha256',64)->nullable();$t->timestamps();
            $t->unique(['wp_site','wp_expert_id'],'ppb_game_expert_wp_uq');
        });
    }
    public function down(): void
    {
        // Empty-table rollback only. Existing identities must be exported and reconciled first.
        if (Schema::hasTable('ppb_game_expert_publications') && \Illuminate\Support\Facades\DB::table('ppb_game_expert_publications')->exists()) {
            throw new RuntimeException('PPB_GAME_EXPERT_REQUIRES_REVIEWED_RECOVERY');
        }
        Schema::dropIfExists('ppb_game_expert_publications');
    }
};
