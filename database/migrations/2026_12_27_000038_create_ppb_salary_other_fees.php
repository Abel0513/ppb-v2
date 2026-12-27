<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ppb_salary_other_fees',function(Blueprint $t){
            $t->id();$t->foreignId('analyst_id')->constrained('ppb_analysts')->restrictOnDelete();
            $t->char('salary_month',7);$t->string('title',150);$t->bigInteger('amount');
            $t->boolean('include_in_labor')->default(true);$t->unsignedInteger('revision')->default(1);
            $t->unsignedBigInteger('created_by_account_id');$t->unsignedBigInteger('updated_by_account_id');
            $t->timestamps();$t->index(['analyst_id','salary_month']);
        });
    }
    public function down(): void { Schema::dropIfExists('ppb_salary_other_fees'); }
};
