<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ppb_analysts', function (Blueprint $table) {
            $table->boolean('schedule_visible')->default(true);
        });
        Schema::create('ppb_analyst_tags', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40)->unique();
        });
        DB::table('ppb_analyst_tags')->insert([['name'=>'籃球'], ['name'=>'棒球'], ['name'=>'足球']]);
        Schema::create('ppb_analyst_tag_links', function (Blueprint $table) {
            $table->foreignId('analyst_id')->constrained('ppb_analysts')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('ppb_analyst_tags')->cascadeOnDelete();
            $table->primary(['analyst_id', 'tag_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ppb_analyst_tag_links');
        Schema::dropIfExists('ppb_analyst_tags');
        Schema::table('ppb_analysts', fn (Blueprint $table) => $table->dropColumn('schedule_visible'));
    }
};
