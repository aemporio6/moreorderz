<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner 03-12: Products & Selling › Listing readiness – what each product still needs before it can be listed. */
return new class extends Migration
{
    public function up(): void
    {
        $tpl = DB::table('sidebar_modules')->where('module_key', 'M_MY_BRANDS')->first();
        if ($tpl && ! DB::table('sidebar_modules')->where('module_key', 'M_LISTING_READY')->exists()) { $row = (array) $tpl; unset($row['id'], $row['id_module']);
            DB::table('sidebar_modules')->insert(array_merge($row, ['module_key' => 'M_LISTING_READY', 'module_name' => 'Listing readiness', 'url' => '#/listing-ready', 'sort_order' => (int) ($row['sort_order'] ?? 0) + 1, 'created_at' => now()])); }
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_LISTING_READY')->delete(); }
};
