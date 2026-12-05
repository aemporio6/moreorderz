<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Phase 9.9: System › Security (#/security) – the real Owner's one page for access, two-step, devices, reveals, exports and backups. */
return new class extends Migration
{
    public function up(): void
    {
        $p = DB::table('sidebar_modules')->where('module_key', 'M_17_20_SYSTEM_HEALTH_JOBS')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_17_23_SECURITY')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_17_23_SECURITY', 'module_name' => 'Security', 'icon' => 'shield', 'url' => '#/security', 'parent_id' => $p,
                'sort_order' => 23, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => 'OWNER', 'screen_no' => '17.23', 'forms' => null]);
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_17_23_SECURITY')->delete(); }
};
