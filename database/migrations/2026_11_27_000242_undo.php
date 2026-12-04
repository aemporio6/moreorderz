<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** THE BIG PLAN 1.6: Undo – what a person did that can be taken back, for a short time after it (sys_undo); "My last actions" in the Today group. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_undo')) Schema::create('sys_undo', function (Blueprint $t) {
            $t->id(); $t->integer('fk_id_ent')->default(0); $t->integer('user_id'); $t->string('kind', 20); $t->string('label', 255);
            $t->text('payload_json'); $t->dateTime('created_at'); $t->dateTime('expires_at'); $t->dateTime('undone_at')->nullable(); $t->string('result', 255)->nullable();
            $t->index(['user_id', 'created_at']);
        });
        if (! DB::table('sidebar_modules')->where('module_key', 'M_1_1_UNDO')->exists() && ($p = DB::table('sidebar_modules')->where('module_key', 'M_1_0_TODAY')->value('parent_id')))
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_1_1_UNDO', 'module_name' => 'My last actions', 'icon' => 'refresh', 'url' => '#/undo', 'parent_id' => $p,
                'sort_order' => 1, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'Home', 'f_new_tab' => 0, 'roles' => null, 'screen_no' => null, 'forms' => null]);
    }

    public function down(): void { Schema::dropIfExists('sys_undo'); DB::table('sidebar_modules')->where('module_key', 'M_1_1_UNDO')->delete(); }
};
