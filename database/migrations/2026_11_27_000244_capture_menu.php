<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** THE BIG PLAN 2.1: Capture – the one screen that brings anything in and puts it where it belongs (Home group, everybody who may import). */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('sidebar_modules')->where('module_key', 'M_1_2_CAPTURE')->exists() && ($p = DB::table('sidebar_modules')->where('module_key', 'M_1_0_TODAY')->value('parent_id')))
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_1_2_CAPTURE', 'module_name' => 'Capture', 'icon' => 'import', 'url' => '#/capture', 'parent_id' => $p,
                'sort_order' => 1, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'Home', 'f_new_tab' => 0, 'roles' => null, 'screen_no' => null, 'forms' => null]);
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_1_2_CAPTURE')->delete(); }
};
