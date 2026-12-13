<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Candidate only. V2 release migration/backup gate must authorize live execution.
// D2 overrides insert-only lifecycle: retain every binding, retire via its own unique row ID.
return new class extends Migration {
    public function up():void
    {
        Schema::create('ppb_line_binding_history',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedBigInteger('analyst_id');$t->unsignedBigInteger('actor_id');
            $t->string('action',24);$t->string('mode',16);$t->char('realm_hash',64);
            $t->char('old_user_hash',64)->nullable();$t->char('new_user_hash',64)->nullable();$t->timestamp('created_at');
            $t->index(['analyst_id','id']);
        });
        Schema::table('ppb_line_bindings',function(Blueprint $t){
            $t->unsignedBigInteger('revocation_key')->default(0);$t->timestamp('revoked_at')->nullable();
            $t->unique(['provider_id','channel_id','user_hash','revocation_key'],'ppb_line_active_user_uq');
            $t->unique(['provider_id','channel_id','analyst_id','revocation_key'],'ppb_line_active_analyst_uq');
        });
        Schema::table('ppb_line_bindings',function(Blueprint $t){$t->dropUnique('ppb_line_realm_user_uq');$t->dropUnique('ppb_line_realm_analyst_uq');});
    }
    public function down():void{throw new LogicException('LINE_BINDING_LIFECYCLE_ROLLBACK_REQUIRES_REVIEW');}
};
