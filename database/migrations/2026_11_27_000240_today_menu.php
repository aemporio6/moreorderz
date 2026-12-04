<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** THE BIG PLAN 1.1: "Today" – the first line of the menu, for every role. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('sidebar_modules')->where('module_key', 'M_1_0_TODAY')->exists()) return;
        $sec = DB::table('sidebar_modules')->where('module_key', 'SEC_1')->value('id_module'); if (! $sec) return;
        $id = (int) DB::table('sidebar_modules')->max('id_module') + 1;
        DB::table('sidebar_modules')->insert(['id_module' => $id, 'module_key' => 'M_1_0_TODAY', 'module_name' => 'Today', 'icon' => 'check', 'url' => '#/today', 'parent_id' => $sec, 'sort_order' => 0, 'e_status' => 'ACTIVE',
            'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'Home', 'f_new_tab' => 0, 'roles' => null, 'screen_no' => '1.0', 'forms' => null]);
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_1_0_TODAY')->delete(); }
};
