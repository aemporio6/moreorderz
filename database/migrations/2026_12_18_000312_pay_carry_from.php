<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 17-12 20:11: the minus-carried rule runs only for the people who came from 2026; the people from before keep their own account. The day is a setting. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sys_settings') && ! DB::table('sys_settings')->where('setting_key', 'PAY_CARRY_FROM')->exists())
            DB::table('sys_settings')->insert(\App\Services\RecordService::fillNotNull('sys_settings', ['setting_key' => 'PAY_CARRY_FROM', 'setting_value' => '2026-01-01']));
        echo "DONE pay carry from\n";
    }

    public function down(): void {}
};
