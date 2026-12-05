<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ppb_line_bindings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('provider_id', 32)->collation('utf8mb4_bin');
            $table->string('channel_id', 32)->collation('utf8mb4_bin');
            $table->char('user_hash', 64)->collation('utf8mb4_bin');
            $table->foreignId('analyst_id')->constrained('ppb_analysts')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['provider_id', 'channel_id', 'user_hash'], 'ppb_line_realm_user_uq');
            $table->unique(['provider_id', 'channel_id', 'analyst_id'], 'ppb_line_realm_analyst_uq');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('PPB_LINE_BINDINGS_REQUIRE_REVIEWED_RECOVERY');
    }
};
