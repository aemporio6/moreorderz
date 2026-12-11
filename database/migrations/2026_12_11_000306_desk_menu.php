<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 11-12 12:50 / 13:49: the Document desk in the menu, beside Import a file – drop any paper, it is read, filled, checked and sent where it belongs. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sidebar_modules') || DB::table('sidebar_modules')->where('module_key', 'M_DOC_DESK')->exists()) return;
        $tpl = DB::table('sidebar_modules')->where('url', '#/import')->first(); if (! $tpl) return;
        $row = (array) $tpl; unset($row['id_module']);
        $row = array_merge($row, ['module_key' => 'M_DOC_DESK', 'module_name' => 'Document desk', 'url' => '#/desk', 'sort_order' => (int) $tpl->sort_order, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sidebar_modules')->insert($row);
        echo "DONE document desk menu\n";
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_DOC_DESK')->delete(); }
};
