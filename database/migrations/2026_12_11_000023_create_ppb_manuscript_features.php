<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** V2 create-only. Live execution remains behind the existing migration gate. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('ppb_standalone_posts', function (Blueprint $t) {
            $t->engine='InnoDB';$t->id();
            $t->foreignId('submitted_analyst_id')->constrained('ppb_analysts')->restrictOnDelete();
            $t->foreignId('author_analyst_id')->constrained('ppb_analysts')->restrictOnDelete();
            $t->unsignedInteger('category_id');$t->unsignedInteger('template_id');$t->string('title',255)->nullable();
            $t->string('status',16)->default('submitted');$t->char('request_id',36);$t->char('content_sha256',64);
            $t->string('wp_site',120)->nullable();$t->unsignedBigInteger('wp_post_id')->nullable();$t->char('wp_request_id',36)->nullable();$t->string('wp_url',500)->nullable();$t->timestamps();
            $t->unique(['submitted_analyst_id','request_id'],'ppb_standalone_request_uq');$t->index('status');
        });
        Schema::create('ppb_expert_publications', function (Blueprint $t) {
            $t->engine='InnoDB';$t->id();$t->foreignId('assignment_id')->unique()->constrained('ppb_assignments')->restrictOnDelete();
            $t->string('wp_site',120);$t->unsignedBigInteger('wp_expert_id')->nullable();$t->char('wp_request_id',36)->nullable();
            $t->string('status',16)->default('pending');$t->char('payload_sha256',64);$t->timestamps();$t->unique(['wp_site','wp_expert_id'],'ppb_expert_wp_uq');
        });
        Schema::create('ppb_manuscript_drafts', function (Blueprint $t) {
            $t->engine='InnoDB';$t->id();$t->foreignId('assignment_id')->constrained('ppb_assignments')->restrictOnDelete();
            $t->foreignId('analyst_id')->constrained('ppb_analysts')->restrictOnDelete();$t->text('recommend_pick')->nullable();$t->longText('body')->nullable();
            $t->char('base_revision',64);$t->unsignedBigInteger('draft_seq');$t->timestamps();$t->unique(['assignment_id','analyst_id'],'ppb_draft_owner_uq');
        });
        Schema::create('ppb_manuscript_versions', function (Blueprint $t) {
            $t->engine='InnoDB';$t->id();$t->string('subject_type',16);$t->unsignedBigInteger('subject_id');$t->unsignedInteger('version_no');
            $t->unsignedBigInteger('analyst_id');$t->string('kind',16);$t->string('source',24);$t->char('request_id',36)->nullable();
            $t->longText('raw_text');$t->char('raw_sha256',64);$t->string('raw_file_path',255)->nullable();$t->char('raw_file_sha256',64)->nullable();
            $t->string('raw_file_ext',8)->nullable();$t->string('raw_file_name',120)->nullable();$t->unsignedInteger('raw_file_bytes')->nullable();
            $t->longText('adjusted_text')->nullable();$t->longText('render_html')->nullable();$t->longText('published_html')->nullable();
            $t->unsignedBigInteger('published_wp_id')->nullable();$t->timestamp('published_at')->nullable();$t->timestamp('created_at');
            $t->unique(['subject_type','subject_id','version_no'],'ppb_manuscript_version_uq');
        });
    }
    public function down(): void {throw new RuntimeException('PPB_MANUSCRIPT_FEATURES_REQUIRE_REVIEWED_RECOVERY');}
};
