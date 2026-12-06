<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 11.1 / 11.2 (owner 06-12 20:53): risk levels per screen, visits to high-risk screens kept, menu line Setup › Risk map. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_risk_visits')) Schema::create('sys_risk_visits', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->index(); $t->unsignedBigInteger('fk_id_ent')->default(0); $t->string('route', 190); $t->string('title', 190)->nullable();
            $t->string('level', 8); $t->string('ip', 64)->nullable(); $t->dateTime('started_at')->index(); $t->unsignedInteger('seconds')->default(0);
        });
        $p = DB::table('sidebar_modules')->where('module_key', 'M_17_20_SYSTEM_HEALTH_JOBS')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_17_26_RISK_MAP')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_17_26_RISK_MAP', 'module_name' => 'Risk map', 'icon' => 'shield', 'url' => '#/risk-map', 'parent_id' => $p,
                'sort_order' => 26, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => 'OWNER', 'screen_no' => '17.26', 'forms' => null]);
    }

    public function down(): void
    {
        DB::table('sidebar_modules')->where('module_key', 'M_17_26_RISK_MAP')->delete();
        Schema::dropIfExists('sys_risk_visits');
    }
};
