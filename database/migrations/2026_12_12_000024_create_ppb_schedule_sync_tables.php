<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void
    {
        Schema::create('ppb_schedule_sync_states',function(Blueprint $t){
            $t->engine='InnoDB';$t->comment('V2 official schedule accepted snapshot and pending review');
            $t->string('name',60)->primary()->comment('Singleton feed identity');
            $t->bigInteger('udt')->nullable()->comment('Accepted official update milliseconds');
            $t->unsignedInteger('row_count')->default(0)->comment('Accepted official row count');
            $t->char('fingerprint',64)->nullable()->comment('Accepted canonical snapshot hash');
            $t->longText('verified_keys')->nullable()->comment('Accepted identity keys JSON');
            $t->dateTime('applied_at')->nullable()->comment('Last accepted application UTC');
            $t->char('review_digest',64)->nullable()->comment('Pending approval hash');
            $t->string('review_reason',60)->nullable()->comment('Pending review reason code');
            $t->string('review_plan_path',255)->nullable()->comment('Private review file path');
            $t->dateTime('last_run_at')->nullable()->comment('Last completed run UTC');
            $t->string('last_mode',16)->nullable()->comment('Last run mode');
            $t->string('last_result',60)->nullable()->comment('Last run result code');
            $t->text('last_counts')->nullable()->comment('Numeric summary JSON');
            $t->timestamp('created_at')->nullable()->comment('Creation UTC');$t->timestamp('updated_at')->nullable()->comment('Update UTC');
        });
        Schema::create('ppb_schedule_sync_runs',function(Blueprint $t){
            $t->engine='InnoDB';$t->comment('V2 bounded numeric-only official schedule run history');
            $t->id()->comment('Run identifier');$t->string('mode',16)->comment('Requested mode');$t->string('result',60)->comment('Sanitized result code');
            $t->bigInteger('udt')->nullable()->comment('Official update milliseconds');$t->char('digest',64)->nullable()->comment('Plan hash');
            $t->json('counts')->comment('Numeric-only counts JSON');$t->dateTime('started_at')->comment('Start UTC');$t->dateTime('finished_at')->comment('Finish UTC');
        });
    }
    public function down():void{throw new RuntimeException('PPB_SCHEDULE_SYNC_REQUIRES_REVIEWED_RECOVERY');}
};
