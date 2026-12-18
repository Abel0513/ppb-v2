<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ppb_analysts', function (Blueprint $table) {
            $table->unsignedInteger('sort_id')->nullable()->index();
        });
        Schema::table('ppb_evaluation_ratings', function (Blueprint $table) {
            $table->unsignedTinyInteger('rating_level')->nullable();
        });
        Schema::table('ppb_evaluations', function (Blueprint $table) {
            $table->string('legacy_updated_at', 32)->nullable();
            $table->unsignedBigInteger('legacy_evaluation_id')->nullable()->unique();
        });
        Schema::table('ppb_evaluation_attendance', function (Blueprint $table) {
            $table->unsignedBigInteger('legacy_record_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        throw new LogicException('RESTORE_VERIFIED_PRE_CUTOVER_BACKUP');
    }
};
