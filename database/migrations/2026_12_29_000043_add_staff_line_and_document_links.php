<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ppb_line_pending_contacts', function (Blueprint $t) {
            $t->foreignId('staff_id')->nullable()->constrained('ppb_staff');
            $t->unique(['realm_hash', 'staff_id'], 'ppb_contact_staff_unique');
        });
        Schema::create('ppb_staff_document_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('staff_id')->constrained('ppb_staff');
            $t->char('salary_month', 7);
            $t->unsignedBigInteger('actor_id');
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->char('token_hash', 64)->nullable()->unique();
            $t->char('content_hash', 64);
            $t->timestamp('expires_at');
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('signed_at')->nullable();
            $t->string('signed_path')->nullable();
            $t->timestamps();
            $t->index(['staff_id', 'salary_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ppb_staff_document_links');
        Schema::table('ppb_line_pending_contacts', function (Blueprint $t) {
            $t->dropUnique('ppb_contact_staff_unique');
            $t->dropConstrainedForeignId('staff_id');
        });
    }
};
