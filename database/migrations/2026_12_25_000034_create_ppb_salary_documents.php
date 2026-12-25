<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Schema,DB};

/** Create-only; existing migration gate, no backfill or production execution. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('ppb_salary_documents',function(Blueprint $t){
            $t->engine='InnoDB'; $t->id();
            $t->foreignId('analyst_id')->constrained('ppb_analysts')->restrictOnDelete();
            $t->char('salary_month',7); $t->unsignedBigInteger('created_by_account_id');
            $t->string('pdf_path',200); $t->char('pdf_sha256',64); $t->string('filename',255);
            $t->longText('snapshot_json');
            $t->char('token_hash',64)->nullable()->unique(); $t->timestamp('expires_at')->nullable();
            $t->timestamp('sent_at')->nullable(); $t->char('send_request_id',36)->nullable();
            $t->timestamp('send_started_at')->nullable(); $t->string('send_status',20)->default('not_sent');
            $t->unsignedInteger('revision')->default(1); $t->timestamps();
            $t->index(['analyst_id','salary_month','id']);
        });
    }
    public function down(): void
    {
        if(Schema::hasTable('ppb_salary_documents')&&DB::table('ppb_salary_documents')->exists())
            throw new RuntimeException('PPB_SALARY_REQUIRES_PRIVATE_BACKUP_BEFORE_ROLLBACK');
        Schema::dropIfExists('ppb_salary_documents');
    }
};
