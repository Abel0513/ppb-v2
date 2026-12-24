<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Schema,DB};

/** Create-only, gated with the existing V2 migration process; no backfill. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('ppb_labor_reports', function (Blueprint $t) {
            $t->engine = 'InnoDB'; $t->id();
            $t->foreignId('analyst_id')->constrained('ppb_analysts')->restrictOnDelete();
            $t->unsignedBigInteger('created_by_account_id');
            $t->string('blank_path', 200); $t->char('template_sha256', 64);
            $t->char('token_hash', 64)->nullable()->unique(); $t->timestamp('expires_at')->nullable();
            $t->char('send_request_id', 36)->nullable(); $t->timestamp('send_started_at')->nullable();
            $t->timestamp('sent_at')->nullable(); $t->timestamp('signed_at')->nullable();
            $t->string('signature_path', 200)->nullable(); $t->string('signed_path', 200)->nullable();
            $t->char('signature_sha256', 64)->nullable(); $t->char('signed_sha256', 64)->nullable();
            $t->unsignedInteger('revision')->default(1); $t->timestamps();
            $t->index(['analyst_id', 'id']);
        });
    }
    public function down(): void
    {
        if (Schema::hasTable('ppb_labor_reports') && DB::table('ppb_labor_reports')->exists()) {
            throw new RuntimeException('PPB_LABOR_REQUIRES_PRIVATE_BACKUP_BEFORE_ROLLBACK');
        }
        Schema::dropIfExists('ppb_labor_reports');
    }
};
