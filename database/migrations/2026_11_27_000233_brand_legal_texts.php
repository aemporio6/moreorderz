<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** MR-0050: the legal texts of a brand (responsible person, compliance marks, a legal line) are kept once on the brand and flow onto labels – never typed on a label. */
return new class extends Migration
{
    private const F = ['responsible_person' => ['Responsible person (name and address)', 'textarea', 'Who answers for the product in the UK / EU – printed on labels as "Responsible person". Empty = the brand\'s company.', 1],
        'compliance_marks' => ['Compliance marks', 'text', 'The marks the products of this brand carry, e.g. UKCA, CE – printed on labels.', 2],
        'legal_line' => ['Legal line on labels', 'text', 'One line printed where a label has "Legal line", e.g. a warning or "Keep out of reach of children".', 3]];

    public function up(): void
    {
        Schema::table('cat_brands', function (Blueprint $t) { foreach (self::F as $c => $d) if (! Schema::hasColumn('cat_brands', $c)) $c === 'responsible_person' ? $t->text($c)->nullable() : $t->string($c, 255)->nullable(); });
        foreach (['cat_brands', 'brand'] as $fk) {      // both forms of the brand
            $tpl = DB::table('sys_registry')->where('form_key', $fk)->orderBy('section_no')->orderBy('field_no')->first(); if (! $tpl) continue;
            $no = (int) DB::table('sys_registry')->where('form_key', $fk)->max('section_no') + 1;
            foreach (self::F as $c => [$label, $type, $help, $i]) if (! DB::table('sys_registry')->where('form_key', $fk)->where('field_name', $c)->exists())
                DB::table('sys_registry')->insert(['form_key' => $fk, 'form_title' => $tpl->form_title, 'form_kind' => $tpl->form_kind, 'field_name' => $c, 'label' => $label, 'help' => $help, 'type' => $type, 'source' => null, 'required' => 0, 'in_quick' => 0,
                    'visible_to' => 'all', 'readonly' => 0, 'table_name' => 'cat_brands', 'column_name' => $c, 'is_master' => 0, 'secret' => 0, 'section' => 'On labels (legal texts)', 'section_no' => $no, 'field_no' => $i]);
        }
    }

    public function down(): void
    {
        DB::table('sys_registry')->whereIn('form_key', ['cat_brands', 'brand'])->whereIn('field_name', array_keys(self::F))->delete();
        Schema::table('cat_brands', function (Blueprint $t) { foreach (array_keys(self::F) as $c) if (Schema::hasColumn('cat_brands', $c)) $t->dropColumn($c); });
    }
};
