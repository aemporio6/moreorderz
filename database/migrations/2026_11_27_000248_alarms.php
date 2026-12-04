<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** THE BIG PLAN 3.3: alarms – each found once (code + what), cleared when the problem is gone, never again after "not a problem". */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_alarms')) Schema::create('sys_alarms', function (Blueprint $t) {
            $t->id(); $t->integer('fk_id_ent'); $t->string('code', 20); $t->string('ref_key', 190); $t->string('title', 255); $t->string('detail', 255)->nullable(); $t->decimal('amount', 14, 2)->nullable();
            $t->string('link', 190)->nullable(); $t->string('status', 10)->default('OPEN'); $t->dateTime('first_seen'); $t->dateTime('last_seen'); $t->dateTime('closed_at')->nullable(); $t->integer('closed_by')->nullable();
            $t->unique(['fk_id_ent', 'code', 'ref_key']); $t->index(['fk_id_ent', 'status']);
        });
        if (! DB::table('sidebar_modules')->where('module_key', 'M_1_5_ALARMS')->exists() && ($p = DB::table('sidebar_modules')->where('module_key', 'M_1_0_TODAY')->value('parent_id')))
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_1_5_ALARMS', 'module_name' => 'Alarms', 'icon' => 'alert', 'url' => '#/alarms', 'parent_id' => $p,
                'sort_order' => 4, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'Home', 'f_new_tab' => 0, 'roles' => 'OWNER, MANAGER, FINANCE, ACCOUNTANT', 'screen_no' => null, 'forms' => null]);
    }

    public function down(): void { Schema::dropIfExists('sys_alarms'); DB::table('sidebar_modules')->where('module_key', 'M_1_5_ALARMS')->delete(); }
};
