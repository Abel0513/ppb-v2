<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ppb_line_manuscript_states', function (Blueprint $table) {
            // Null keeps existing manuscripts unchanged until audited.
            $table->char('score_defaults_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ppb_line_manuscript_states', function (Blueprint $table) {
            $table->dropColumn('score_defaults_sha256');
        });
    }
};
