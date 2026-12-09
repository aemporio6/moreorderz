<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 14.3: a product's weight with its unit and its size as L × W × H with its unit – the units from central lists; grams and millimetres kept too. */
return new class extends Migration
{
    private array $lists = ['WEIGHT_UNIT' => ['Weight unit', ['G' => 'Grams (g)', 'KG' => 'Kilograms (kg)', 'LB' => 'Pounds (lb)', 'OZ' => 'Ounces (oz)']],
        'LENGTH_UNIT' => ['Length unit', ['MM' => 'Millimetres (mm)', 'CM' => 'Centimetres (cm)', 'M' => 'Metres (m)', 'IN' => 'Inches (in)']]];

    public function up(): void
    {
        Schema::table('t_product_vendors', function (Blueprint $t) {
            foreach (['weight_unit' => 4, 'dim_unit' => 4] as $c => $n) if (! Schema::hasColumn('t_product_vendors', $c)) $t->string($c, $n)->nullable();
            foreach (['weight_g', 'dim_l', 'dim_w', 'dim_h'] as $c) if (! Schema::hasColumn('t_product_vendors', $c)) $t->decimal($c, 12, 2)->nullable();
        });
        foreach ($this->lists as $code => [$title, $vals]) {
            if (! DB::table('sys_field_lists')->where('list_code', $code)->exists()) DB::table('sys_field_lists')->insert(['list_code' => $code, 'title' => $title, 'f_fixed' => 1, 'note' => 'Units the tool works out with – fixed.', 'created_at' => now(), 'updated_at' => now()]);
            $i = 0; foreach ($vals as $v => $l) if (! DB::table('sys_field_options')->where('list_code', $code)->where('value', $v)->exists()) DB::table('sys_field_options')->insert(['list_code' => $code, 'value' => $v, 'label' => $l, 'sort' => ++$i * 10, 'f_active' => 1, 'short_code' => $v === 'G' ? 'GRM' : ($v === 'M' ? 'MTR' : str_pad($v, 3, $v === 'IN' ? 'C' : 'X'))]);
        }
        if (DB::table('sys_registry')->exists()) foreach (['t_product_vendor', 'product'] as $f) \App\Console\Commands\MoInstall::loadRegistry($f);      // the new boxes are in database/meta/field_registry.csv
        // what was typed before had no unit: the product form always said kg – keep it so, and its size in mm stays as it was
        DB::table('t_product_vendors')->whereNotNull('weight')->where('weight', '<>', '')->whereNull('weight_unit')->update(['weight_unit' => 'KG']);
        foreach (DB::table('t_product_vendors')->whereNotNull('weight')->where('weight', '<>', '')->get(['id', 'weight', 'weight_unit']) as $p) DB::table('t_product_vendors')->where('id', $p->id)->update(['weight_g' => \App\Services\Units::grams($p->weight, $p->weight_unit)]);
        DB::table('t_product_vendors')->where('item_l_mm', '>', 0)->whereNull('dim_l')->update(['dim_unit' => 'MM', 'dim_l' => DB::raw('item_l_mm'), 'dim_w' => DB::raw('item_w_mm'), 'dim_h' => DB::raw('item_h_mm')]);
        \App\Services\RefCodes::fill();
        \Illuminate\Support\Facades\Cache::flush();
    }

    public function down(): void
    {
        DB::table('sys_registry')->where('table_name', 't_product_vendors')->whereIn('field_name', ['weight_unit', 'dim_l', 'dim_w', 'dim_h', 'dim_unit'])->delete();      // (the file keeps them; load it again after a rollback)
        Schema::table('t_product_vendors', fn (Blueprint $t) => $t->dropColumn(['weight_unit', 'dim_unit', 'weight_g', 'dim_l', 'dim_w', 'dim_h']));
    }
};
