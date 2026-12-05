<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 9.8: every export / download writes one line (who, what, rows, columns, device); the real Owner's list System › Exports (#/exports). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_exports')) Schema::create('sys_exports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('fk_id_ent')->nullable();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('kind', 20)->index();
            $t->boolean('is_data')->default(false);
            $t->string('what', 190);
            $t->string('path', 190);
            $t->string('file_name', 190)->nullable();
            $t->string('format', 10)->nullable();
            $t->unsignedInteger('row_count')->nullable();
            $t->text('columns')->nullable();
            $t->string('hidden', 255)->nullable();
            $t->unsignedBigInteger('bytes')->nullable();
            $t->string('device', 80)->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('unusual', 255)->nullable();
            $t->timestamp('seen_at')->nullable();
            $t->timestamp('created_at')->nullable()->index();
        });
        $p = DB::table('sidebar_modules')->where('module_key', 'M_17_20_SYSTEM_HEALTH_JOBS')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_17_22_EXPORTS')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_17_22_EXPORTS', 'module_name' => 'Exports and downloads', 'icon' => 'shield', 'url' => '#/exports', 'parent_id' => $p,
                'sort_order' => 22, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => 'OWNER', 'screen_no' => '17.22', 'forms' => null]);
    }

    public function down(): void
    {
        DB::table('sidebar_modules')->where('module_key', 'M_17_22_EXPORTS')->delete();
        Schema::dropIfExists('sys_exports');
    }
};
