<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

/** Create-only audit history; never invent request metadata for earlier signatures. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('ppb_labor_signature_events',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();
            $t->foreignId('labor_report_id')->constrained('ppb_labor_reports')->restrictOnDelete();
            $t->unsignedInteger('report_revision');$t->timestamp('signed_at');
            $t->string('ip_address',45)->nullable();$t->longText('user_agent')->nullable();
            $t->string('signature_path',200);$t->char('signature_sha256',64);
            $t->string('signed_path',200);$t->char('signed_sha256',64);
            $t->char('template_sha256',64);
            $t->unique(['labor_report_id','report_revision'],'ppb_labor_signature_event_revision_unique');
        });
    }
    public function down(): void
    {
        if(Schema::hasTable('ppb_labor_signature_events')&&DB::table('ppb_labor_signature_events')->exists())
            throw new RuntimeException('PPB_LABOR_SIGNATURE_EVENTS_REQUIRE_PRIVATE_BACKUP_BEFORE_ROLLBACK');
        Schema::dropIfExists('ppb_labor_signature_events');
    }
};
