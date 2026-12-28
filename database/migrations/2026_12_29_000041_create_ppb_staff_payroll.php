<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ppb_staff', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('category', 12);
            $table->char('first_month', 7);
            $table->char('last_month', 7)->nullable();
            $table->timestamps();
        });
        Schema::create('ppb_staff_pay', function (Blueprint $table) {
            $table->foreignId('staff_id')->constrained('ppb_staff');
            $table->char('salary_month', 7);
            $table->unsignedInteger('base_amount');
            $table->json('extras');
            $table->unsignedBigInteger('updated_by_account_id');
            $table->timestamps();
            $table->primary(['staff_id', 'salary_month']);
        });
        Schema::create('ppb_salary_columns', function (Blueprint $table) {
            $table->id();
            $table->string('title', 60);
            $table->char('salary_month', 7);
            $table->string('mode', 10);
            $table->unique(['title', 'salary_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ppb_salary_columns');
        Schema::dropIfExists('ppb_staff_pay');
        Schema::dropIfExists('ppb_staff');
    }
};
