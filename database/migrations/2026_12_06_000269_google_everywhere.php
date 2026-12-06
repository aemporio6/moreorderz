<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 06-12 14:25: every Google product joined – the task's Google Calendar event, and System › Google (#/google). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tasks', 'google_event_id')) Schema::table('tasks', fn (Blueprint $t) => $t->string('google_event_id', 120)->nullable());
        $p = DB::table('sidebar_modules')->where('module_key', 'M_17_20_SYSTEM_HEALTH_JOBS')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_17_24_GOOGLE')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_17_24_GOOGLE', 'module_name' => 'Google', 'icon' => 'link', 'url' => '#/google', 'parent_id' => $p,
                'sort_order' => 24, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => 'OWNER', 'screen_no' => '17.24', 'forms' => null]);
    }

    public function down(): void
    {
        DB::table('sidebar_modules')->where('module_key', 'M_17_24_GOOGLE')->delete();
        if (Schema::hasColumn('tasks', 'google_event_id')) Schema::table('tasks', fn (Blueprint $t) => $t->dropColumn('google_event_id'));
    }
};
