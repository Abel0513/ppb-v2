<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ppb_analyst_labor_details',function (Blueprint $t) {
            $t->engine='InnoDB'; $t->id();
            $t->foreignId('analyst_id')->unique()->constrained('ppb_analysts')->restrictOnDelete();
            $t->text('details_encrypted');
            $t->string('front_path',200)->nullable(); $t->string('back_path',200)->nullable();
            $t->timestamps();
        });
    }
    public function down(): void
    {
        if (Schema::hasTable('ppb_analyst_labor_details') && DB::table('ppb_analyst_labor_details')->exists())
            throw new RuntimeException('PPB_LABOR_DETAILS_BACKUP_REQUIRED');
        Schema::dropIfExists('ppb_analyst_labor_details');
    }
};
