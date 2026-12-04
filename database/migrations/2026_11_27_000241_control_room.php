<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** THE BIG PLAN 1.5: the Control room – each run of the self-checks is kept; a menu line under Close month. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_control_runs')) Schema::create('sys_control_runs', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('fk_id_ent'); $t->dateTime('run_at'); $t->unsignedInteger('by_user')->nullable();
            $t->mediumText('results_json'); $t->unsignedSmallInteger('reds')->default(0); $t->unsignedSmallInteger('warns')->default(0); $t->unsignedInteger('ms')->default(0);
            $t->index(['fk_id_ent', 'run_at']);
        });
        if (! DB::table('sidebar_modules')->where('module_key', 'M_10_0_CONTROL_ROOM')->exists() && ($sec = DB::table('sidebar_modules')->where('module_key', 'SEC_10')->value('id_module')))
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_10_0_CONTROL_ROOM', 'module_name' => 'Control room', 'icon' => 'check', 'url' => '#/control', 'parent_id' => $sec,
                'sort_order' => 0, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'Month Close & Audit', 'f_new_tab' => 0, 'roles' => 'OWNER, MANAGER, FINANCE, ACCOUNTANT', 'screen_no' => null, 'forms' => null]);
    }

    public function down(): void { Schema::dropIfExists('sys_control_runs'); DB::table('sidebar_modules')->where('module_key', 'M_10_0_CONTROL_ROOM')->delete(); }
};
