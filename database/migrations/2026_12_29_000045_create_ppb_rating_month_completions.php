<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ppb_rating_month_completions', function (Blueprint $table) {
            $table->char('rating_month', 7)->primary();
            $table->timestamp('completed_at');
            $table->unsignedBigInteger('actor_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ppb_rating_month_completions');
    }
};
