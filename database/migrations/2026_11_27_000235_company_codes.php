<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 03-12 23:55: a company carries the code of the person it belongs to (116 → 116-C1, 116-C2), so everything under one person is seen at once. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('cat_company_house', 'company_code')) Schema::table('cat_company_house', fn (Blueprint $t) => $t->string('company_code', 24)->nullable()->index());
        foreach (['cat_company_house', 'company'] as $fk) {
            $tpl = DB::table('sys_registry')->where('form_key', $fk)->orderBy('section_no')->orderBy('field_no')->first(); if (! $tpl || DB::table('sys_registry')->where('form_key', $fk)->where('field_name', 'company_code')->exists()) continue;
            DB::table('sys_registry')->insert(['form_key' => $fk, 'form_title' => $tpl->form_title, 'form_kind' => $tpl->form_kind, 'field_name' => 'company_code', 'label' => 'Company code', 'type' => 'text', 'source' => null, 'required' => 0, 'in_quick' => 0,
                'help' => 'Made by itself from the code of the person the company belongs to: 116-C1, 116-C2 … Its bank accounts take it on (116-C1-HSBC1). Change it only when it must be different.',
                'visible_to' => 'all', 'readonly' => 0, 'table_name' => 'cat_company_house', 'column_name' => 'company_code', 'is_master' => 0, 'secret' => 0, 'section' => $tpl->section, 'section_no' => $tpl->section_no, 'field_no' => 0]);
        }
        $tpl = DB::table('sidebar_modules')->where('module_key', 'M_12_2_PEOPLE_COMPANIES_PERSON_RECORD_')->first();
        if ($tpl && ! DB::table('sidebar_modules')->where('module_key', 'M_PERSON_TREE')->exists()) { $row = (array) $tpl; unset($row['id'], $row['id_module']);
            DB::table('sidebar_modules')->insert(array_merge($row, ['module_key' => 'M_PERSON_TREE', 'module_name' => 'Everything under a person', 'url' => '#/person-tree', 'screen_no' => '', 'forms' => '', 'sort_order' => (int) ($row['sort_order'] ?? 0) + 1, 'created_at' => now()])); }
    }

    public function down(): void
    {
        DB::table('sidebar_modules')->where('module_key', 'M_PERSON_TREE')->delete(); DB::table('sys_registry')->where('field_name', 'company_code')->where('table_name', 'cat_company_house')->delete();
        if (Schema::hasColumn('cat_company_house', 'company_code')) Schema::table('cat_company_house', fn (Blueprint $t) => $t->dropColumn('company_code'));
    }
};
