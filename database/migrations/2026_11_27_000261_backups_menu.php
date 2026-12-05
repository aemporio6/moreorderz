<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Phase 10.3: System › Backups (#/backups), the real Owner's screen – beside System health & jobs. */
return new class extends Migration
{
    public function up(): void
    {
        $p = DB::table('sidebar_modules')->where('module_key', 'M_17_20_SYSTEM_HEALTH_JOBS')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_17_21_BACKUPS')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_17_21_BACKUPS', 'module_name' => 'Backups', 'icon' => 'shield', 'url' => '#/backups', 'parent_id' => $p,
                'sort_order' => 21, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => 'OWNER', 'screen_no' => '17.21', 'forms' => null]);
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_17_21_BACKUPS')->delete(); }
};
