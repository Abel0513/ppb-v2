<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ppb_line_pending_contacts', function (Blueprint $t) {
            $t->engine = 'InnoDB'; $t->id();
            $t->char('realm_hash',64)->collation('utf8mb4_bin');
            $t->char('user_hash',64)->collation('utf8mb4_bin');
            $t->text('line_user_id_encrypted');
            $t->text('line_display_name_encrypted')->nullable();
            $t->string('status',16)->default('pending');
            $t->timestamps();
            $t->unique(['realm_hash','user_hash'],'ppb_line_pending_realm_user_uq');
        });
        Schema::create('ppb_line_webhook_receipts', function (Blueprint $t) {
            $t->engine = 'InnoDB'; $t->id();
            $t->char('realm_hash',64)->collation('utf8mb4_bin');
            $t->char('event_hash',64)->collation('utf8mb4_bin');
            $t->string('status',16); $t->string('result_code',40)->nullable();
            $t->timestamps();
            $t->unique(['realm_hash','event_hash'],'ppb_line_webhook_event_uq');
        });
    }
    public function down(): void { throw new RuntimeException('PPB_LINE_WEBHOOK_REQUIRES_REVIEWED_RECOVERY'); }
};
