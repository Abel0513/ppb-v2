<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('ppb_staff_pay')
            ->whereIn('staff_id', DB::table('ppb_staff')->select('id')->where('category', 'admin'))
            ->where('base_amount', '<>', 0)
            ->update(['base_amount' => 0]);
    }

    public function down(): void
    {
        // Historical amounts can only be restored from a pre-migration backup.
    }
};
