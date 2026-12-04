<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 04-12 17:55 (8.2f): person codes 001, 002 … – every rename kept (with the company and bank codes made from it) for Undo; the screen in the menu. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_code_renames')) Schema::create('sys_code_renames', function (Blueprint $t) {
            $t->id(); $t->integer('fk_id_ent'); $t->integer('people'); $t->integer('rows'); $t->longText('log_json'); $t->integer('created_by')->nullable(); $t->dateTime('created_at'); $t->dateTime('undone_at')->nullable();
        });
        $p = DB::table('sidebar_modules')->where('url', '#/person-tree')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_PERSON_CODES')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_PERSON_CODES', 'module_name' => 'Person codes 001, 002 …', 'icon' => 'hash', 'url' => '#/person-codes', 'parent_id' => $p,
                'sort_order' => 90, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'People', 'f_new_tab' => 0, 'roles' => 'OWNER', 'screen_no' => null, 'forms' => null]);
    }

    public function down(): void { Schema::dropIfExists('sys_code_renames'); DB::table('sidebar_modules')->where('module_key', 'M_PERSON_CODES')->delete(); }
};
