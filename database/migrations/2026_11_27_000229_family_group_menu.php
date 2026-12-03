<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner 03-12: Inventory › Group variations – products of one family standing alone go under one parent. */
return new class extends Migration
{
    public function up(): void
    {
        $tpl = DB::table('sidebar_modules')->where('module_key', 'M_INV_SHOP_CHECK')->first() ?: DB::table('sidebar_modules')->where('module_key', 'M_INV_FBA_CHECK')->first();
        if ($tpl && ! DB::table('sidebar_modules')->where('module_key', 'M_INV_FAMILIES')->exists()) {
            $row = (array) $tpl; unset($row['id'], $row['id_module']); $row['created_at'] = now();
            $row = array_merge($row, ['module_key' => 'M_INV_FAMILIES', 'module_name' => 'Group variations']);
            foreach (['route', 'url', 'module_url', 'href'] as $c) if (array_key_exists($c, $row)) $row[$c] = '#/product-families';
            if (array_key_exists('sort_order', $row)) $row['sort_order'] = (int) $row['sort_order'] + 1;
            DB::table('sidebar_modules')->insert($row);
        }
        $tpl = DB::table('sidebar_modules')->where('url', '#/listings-import')->first() ?: $tpl;      // the Seller Central reports screen, beside the listings import
        if ($tpl && ! DB::table('sidebar_modules')->where('module_key', 'M_AMZ_REPORTS')->exists()) {
            $row = (array) $tpl; unset($row['id'], $row['id_module']); $row['created_at'] = now();
            $row = array_merge($row, ['module_key' => 'M_AMZ_REPORTS', 'module_name' => 'Amazon reports']);
            foreach (['route', 'url', 'module_url', 'href'] as $c) if (array_key_exists($c, $row)) $row[$c] = '#/amazon-reports';
            if (array_key_exists('sort_order', $row)) $row['sort_order'] = (int) $row['sort_order'] + 1;
            DB::table('sidebar_modules')->insert($row);
        }
    }

    public function down(): void { DB::table('sidebar_modules')->whereIn('module_key', ['M_INV_FAMILIES', 'M_AMZ_REPORTS'])->delete(); }
};
