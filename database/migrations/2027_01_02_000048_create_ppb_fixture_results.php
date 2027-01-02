<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ppb_fixture_aliases', function (Blueprint $t) {
            $t->id();
            $t->string('sport', 30);
            $t->string('league', 80);
            $t->string('alias', 100);
            $t->string('canonical', 100);
            $t->unique(['sport', 'league', 'alias']);
        });
        Schema::create('ppb_fixture_events', function (Blueprint $t) {
            $t->id();
            $t->string('event_key', 190)->unique();
            $t->string('fixture_key', 32)->nullable()->index();
            $t->json('event_json');
            $t->string('reason')->nullable();
            $t->dateTime('updated_at', 6)->index();
        });
        Schema::create('ppb_fixture_results', function (Blueprint $t) {
            $t->id();
            $t->string('fixture_key', 32);
            $t->unsignedInteger('version');
            $t->dateTime('original_starts_at');
            $t->dateTime('starts_at')->index();
            $t->string('source', 16);
            $t->json('identity_json');
            $t->json('score_json');
            $t->dateTime('observed_at', 6)->index();
            $t->unique(['fixture_key', 'version']);
        });
        // Append-only provenance. A manual toggle changes revision and ends automatic ownership.
        Schema::create('ppb_fixture_decisions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('fixture_result_id')->index();
            $t->unsignedBigInteger('game_id');
            $t->unsignedBigInteger('assignment_id');
            $t->unsignedBigInteger('pick_result_id')->nullable()->index();
            $t->unique(['fixture_result_id', 'assignment_id'], 'ppb_fixture_decision_slot');
            $t->unsignedInteger('revision');
            $t->char('pick_hash', 64);
            $t->json('pick_json');
            $t->tinyInteger('before_state')->nullable();
            $t->tinyInteger('after_state');
            $t->string('reason');
            $t->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ppb_fixture_decisions');
        Schema::dropIfExists('ppb_fixture_results');
        Schema::dropIfExists('ppb_fixture_aliases');
        Schema::dropIfExists('ppb_fixture_events');
    }
};
