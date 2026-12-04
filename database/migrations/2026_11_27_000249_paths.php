<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** THE BIG PLAN 4.1: where each person is on the step-by-step path of a job (resumable), what was skipped with its reason, and what was done. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_paths')) Schema::create('sys_paths', function (Blueprint $t) {
            $t->id(); $t->integer('user_id'); $t->integer('fk_id_ent'); $t->string('job', 12); $t->unsignedTinyInteger('step')->default(0); $t->text('skipped_json')->nullable(); $t->text('start_json')->nullable();
            $t->dateTime('started_at'); $t->dateTime('updated_at'); $t->dateTime('finished_at')->nullable(); $t->unique(['user_id', 'fk_id_ent', 'job']);
        });
        if (! DB::table('sidebar_modules')->where('module_key', 'M_1_6_PATHS')->exists() && ($p = DB::table('sidebar_modules')->where('module_key', 'M_1_0_TODAY')->value('parent_id')))
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_1_6_PATHS', 'module_name' => 'Step by step', 'icon' => 'check', 'url' => '#/paths', 'parent_id' => $p,
                'sort_order' => 2, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'Home', 'f_new_tab' => 0, 'roles' => null, 'screen_no' => null, 'forms' => null]);
    }

    public function down(): void { Schema::dropIfExists('sys_paths'); DB::table('sidebar_modules')->where('module_key', 'M_1_6_PATHS')->delete(); }
};
