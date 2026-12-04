<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** THE BIG PLAN 3.1: every automatic step with its confidence (sure → done by itself; fairly sure → suggested; not sure → asked) and what a person answered. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_auto_steps')) Schema::create('sys_auto_steps', function (Blueprint $t) {
            $t->id(); $t->integer('fk_id_ent')->default(0); $t->string('area', 20); $t->string('ref_key', 190); $t->string('ref_type', 40)->nullable(); $t->bigInteger('ref_id')->nullable();
            $t->unsignedTinyInteger('score')->default(0); $t->string('level', 6); $t->string('result', 12); $t->string('title', 255); $t->string('reason', 255)->nullable(); $t->text('suggest_json')->nullable();
            $t->dateTime('created_at'); $t->dateTime('updated_at'); $t->dateTime('resolved_at')->nullable(); $t->integer('resolved_by')->nullable();
            $t->unique(['fk_id_ent', 'area', 'ref_key']); $t->index(['fk_id_ent', 'result', 'created_at']);
        });
        if (! DB::table('sidebar_modules')->where('module_key', 'M_1_4_AUTO_STEPS')->exists() && ($p = DB::table('sidebar_modules')->where('module_key', 'M_1_0_TODAY')->value('parent_id')))
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_1_4_AUTO_STEPS', 'module_name' => 'Automatic steps', 'icon' => 'bolt', 'url' => '#/auto-steps', 'parent_id' => $p,
                'sort_order' => 3, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'Home', 'f_new_tab' => 0, 'roles' => 'OWNER, MANAGER, FINANCE, ACCOUNTANT', 'screen_no' => null, 'forms' => null]);
    }

    public function down(): void { Schema::dropIfExists('sys_auto_steps'); DB::table('sidebar_modules')->where('module_key', 'M_1_4_AUTO_STEPS')->delete(); }
};
