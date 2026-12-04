<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** THE BIG PLAN 5.1: ask in words – every question kept (what it was understood as, answered or not) so the not-understood ones show what to teach next. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_ask_log')) Schema::create('sys_ask_log', function (Blueprint $t) {
            $t->id(); $t->integer('user_id'); $t->integer('fk_id_ent'); $t->string('question', 300); $t->string('intent', 20)->nullable(); $t->boolean('answered')->default(1); $t->dateTime('created_at');
            $t->index(['fk_id_ent', 'created_at']);
        });
        if (! DB::table('sidebar_modules')->where('module_key', 'M_1_7_ASK')->exists() && ($p = DB::table('sidebar_modules')->where('module_key', 'M_1_0_TODAY')->value('parent_id')))
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_1_7_ASK', 'module_name' => 'Ask in words', 'icon' => 'help', 'url' => '#/ask', 'parent_id' => $p,
                'sort_order' => 1, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'Home', 'f_new_tab' => 0, 'roles' => null, 'screen_no' => null, 'forms' => null]);
    }

    public function down(): void { Schema::dropIfExists('sys_ask_log'); DB::table('sidebar_modules')->where('module_key', 'M_1_7_ASK')->delete(); }
};
