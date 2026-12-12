<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// Owner D2: create only; no existing attendance rows or tombstones are changed.
return new class extends Migration {
 public function up():void { if(!Schema::hasTable('ppb_attendance_waivers'))Schema::create('ppb_attendance_waivers',function(Blueprint $t){
  $t->id();$t->foreignId('submission_id')->unique()->constrained('ppb_submissions')->restrictOnDelete();
  $t->string('subject_type',10);$t->unsignedBigInteger('subject_id');$t->foreignId('game_id')->constrained('ppb_games')->restrictOnDelete();
  $t->tinyInteger('source_status');$t->foreignId('actor_id')->nullable()->constrained('ppb_accounts')->nullOnDelete();$t->uuid('request_id')->unique();$t->timestamp('created_at');
 }); }
 public function down():void { Schema::dropIfExists('ppb_attendance_waivers'); }
};
