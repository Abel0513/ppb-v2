<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Create-only V2 metadata. No legacy mutation/backfill and no automatic live execution. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('ppb_line_manuscript_states', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->foreignId('assignment_id')->primary()->constrained('ppb_assignments')->restrictOnDelete();
            $t->boolean('open_substitute')->default(false);
            $t->unsignedBigInteger('legacy_source_pick_id')->nullable(); // Immutable local archive provenance
            $t->foreignId('source_analyst_id')->nullable()->constrained('ppb_analysts')->restrictOnDelete();
            $t->char('content_sha256', 64)->nullable();
            $t->smallInteger('score_typos')->nullable();
            $t->smallInteger('score_tone')->nullable();
            $t->string('wp_status', 16)->default('pending');
            $t->string('wp_site', 120)->nullable();
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->uuid('wp_request_id')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void { throw new RuntimeException('PPB_LINE_MANUSCRIPTS_REQUIRE_REVIEWED_RECOVERY'); }
};
