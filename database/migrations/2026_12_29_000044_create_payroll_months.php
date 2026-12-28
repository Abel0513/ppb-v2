<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ppb_payroll_months', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 12);
            $t->unsignedBigInteger('person_id');
            $t->char('salary_month', 7);
            $t->unique(['kind', 'person_id', 'salary_month']);
            $t->bigInteger('amount');
            $t->char('first_month', 7);
            $t->bigInteger('accrued');
            $t->char('recipient_hash', 64)->nullable();
            $t->char('token_hash', 64)->nullable()->unique();
            $t->text('encrypted_token')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ppb_payroll_months');
    }
};
