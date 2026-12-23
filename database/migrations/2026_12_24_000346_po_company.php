<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 24-12 02:42: an order belongs to the company its paper is written to (one of our companies), chosen from a dropdown. Orders of before stay as they are. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('t_src_po', 'fk_id_company_house')) Schema::table('t_src_po', fn (Blueprint $t) => $t->integer('fk_id_company_house')->nullable());
        if (! DB::table('sys_registry')->where('form_key', 't_src_po')->where('field_name', 'fk_id_company_house')->exists() && ($last = DB::table('sys_registry')->where('form_key', 't_src_po')->orderByDesc('section_no')->orderByDesc('field_no')->first()))
            DB::table('sys_registry')->insert(['form_key' => 't_src_po', 'form_title' => $last->form_title, 'form_kind' => $last->form_kind, 'section' => $last->section, 'section_no' => (int) $last->section_no, 'field_no' => (int) $last->field_no + 1, 'field_name' => 'fk_id_company_house',
                'label' => 'Our company', 'type' => 'select', 'source' => 'table:cat_company_house', 'required' => 0, 'in_quick' => 0, 'default_rule' => null, 'visible_to' => 'all', 'readonly' => 0, 'help' => 'Which of our companies buys. It stands on the PO as the buyer.', 'options_full' => null,
                'table_name' => 't_src_po', 'column_name' => 'fk_id_company_house', 'is_master' => 0, 'secret' => 0]);
    }

    public function down(): void { DB::table('sys_registry')->where('form_key', 't_src_po')->where('field_name', 'fk_id_company_house')->delete(); if (Schema::hasColumn('t_src_po', 'fk_id_company_house')) Schema::table('t_src_po', fn (Blueprint $t) => $t->dropColumn('fk_id_company_house')); }
};
