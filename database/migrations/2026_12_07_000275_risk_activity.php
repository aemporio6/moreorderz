<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Phase 11.4: the Owner's Risk activity page in the menu, next to the Risk map. */
return new class extends Migration
{
    public function up(): void
    {
        $p = DB::table('sidebar_modules')->where('module_key', 'M_17_26_RISK_MAP')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_17_27_RISK_ACTIVITY')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_17_27_RISK_ACTIVITY', 'module_name' => 'Risk activity', 'icon' => 'shield', 'url' => '#/risk-activity', 'parent_id' => $p,
                'sort_order' => 27, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => 'OWNER', 'screen_no' => '17.27', 'forms' => null]);
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_17_27_RISK_ACTIVITY')->delete(); }
};
