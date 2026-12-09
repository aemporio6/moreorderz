<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 13.7 (owner 09-12 18:51): one reference-code book – every list value and every reference gets a 3-letter code and its meaning, shown and searched in every dropdown. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sys_field_options', 'reference_items'] as $t) Schema::table($t, function (Blueprint $b) use ($t) {
            if (! Schema::hasColumn($t, 'short_code')) $b->string('short_code', 4)->nullable();
            if (! Schema::hasColumn($t, 'meaning')) $b->string('meaning', 255)->nullable();
        });
        \App\Services\RefCodes::fill();
        $p = DB::table('sidebar_modules')->where('module_key', 'M_17_20_SYSTEM_HEALTH_JOBS')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_17_29_REF_CODES')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_17_29_REF_CODES', 'module_name' => 'Reference codes', 'icon' => 'list', 'url' => '#/ref-codes', 'parent_id' => $p,
                'sort_order' => 29, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => null, 'screen_no' => '17.29', 'forms' => null]);
    }

    public function down(): void
    {
        DB::table('sidebar_modules')->where('module_key', 'M_17_29_REF_CODES')->delete();
        foreach (['sys_field_options', 'reference_items'] as $t) Schema::table($t, fn (Blueprint $b) => $b->dropColumn(['short_code', 'meaning']));
    }
};
