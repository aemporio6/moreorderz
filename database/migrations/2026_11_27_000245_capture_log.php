<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** THE BIG PLAN 2.4: every capture keeps the device it came from; the Capture log (Home). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mo_intake', 'device_id')) Schema::table('mo_intake', function (Blueprint $t) { $t->integer('device_id')->nullable()->after('source'); $t->index(['fk_id_ent', 'created_at']); });
        if (! DB::table('sidebar_modules')->where('module_key', 'M_1_3_CAPTURE_LOG')->exists() && ($p = DB::table('sidebar_modules')->where('module_key', 'M_1_0_TODAY')->value('parent_id')))
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_1_3_CAPTURE_LOG', 'module_name' => 'Capture log', 'icon' => 'docs', 'url' => '#/captures', 'parent_id' => $p,
                'sort_order' => 2, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'Home', 'f_new_tab' => 0, 'roles' => null, 'screen_no' => null, 'forms' => null]);
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_1_3_CAPTURE_LOG')->delete(); if (Schema::hasColumn('mo_intake', 'device_id')) Schema::table('mo_intake', fn (Blueprint $t) => $t->dropColumn('device_id')); }
};
