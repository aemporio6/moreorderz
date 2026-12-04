<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** THE BIG PLAN 5.2: Forecasts (cash for 13 weeks + demand per product) in the menu – Money, beside Payables & cash forecast. */
return new class extends Migration
{
    public function up(): void
    {
        $p = DB::table('sidebar_modules')->where('module_key', 'M_9_10_PAYABLES_CASH_FORECAST')->value('parent_id') ?: DB::table('sidebar_modules')->where('module_key', 'M_1_0_TODAY')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_9_0_FORECASTS')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_9_0_FORECASTS', 'module_name' => 'Forecasts – 13 weeks', 'icon' => 'chart', 'url' => '#/forecasts', 'parent_id' => $p,
                'sort_order' => 9, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'Money', 'f_new_tab' => 0, 'roles' => 'OWNER, MANAGER, PARTNER, SOURCING, FINANCE, ACCOUNTANT', 'screen_no' => null, 'forms' => null]);
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_9_0_FORECASTS')->delete(); }
};
