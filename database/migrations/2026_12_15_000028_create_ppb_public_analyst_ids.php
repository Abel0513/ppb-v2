<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// Owner L1 2026-12-12: allocation is explicit CLI, never a GET/migration backfill.
return new class extends Migration {
 public function up():void {
  if(!Schema::hasTable('ppb_public_analyst_ids'))Schema::create('ppb_public_analyst_ids',function(Blueprint $t){$t->unsignedBigInteger('public_id')->primary();$t->string('subject_type',10);$t->unsignedBigInteger('subject_id');$t->unique(['subject_type','subject_id']);});
  if(!Schema::hasTable('ppb_public_analyst_id_scopes'))Schema::create('ppb_public_analyst_id_scopes',function(Blueprint $t){$t->unsignedInteger('id')->primary();$t->unsignedBigInteger('next_id');});
 }
 public function down():void {Schema::dropIfExists('ppb_public_analyst_ids');Schema::dropIfExists('ppb_public_analyst_id_scopes');}
};
