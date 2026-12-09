<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Phase 14.4: the kinds of variation and their values as central lists (+ Add on the builder), each value with its system code for the child SKU. */
return new class extends Migration
{
    private array $lists = [
        'VARIANT_AXIS' => ['Variation kinds', ['COLOUR' => 'Colour', 'SIZE' => 'Size', 'PACK' => 'Pack', 'WEIGHT' => 'Weight', 'MATERIAL' => 'Material', 'STYLE' => 'Style', 'FLAVOUR' => 'Flavour', 'SCENT' => 'Scent', 'CAPACITY' => 'Capacity']],
        'VARIANT_PACK' => ['Variation: pack', ['1' => 'Single', '2' => 'Pack of 2', '3' => 'Pack of 3', '4' => 'Pack of 4', '5' => 'Pack of 5', '6' => 'Pack of 6', '8' => 'Pack of 8', '10' => 'Pack of 10', '12' => 'Pack of 12', '20' => 'Pack of 20', '24' => 'Pack of 24', '50' => 'Pack of 50', '100' => 'Pack of 100']],
        'VARIANT_WEIGHT' => ['Variation: weight', ['100 g' => '100 g', '250 g' => '250 g', '500 g' => '500 g', '750 g' => '750 g', '1 kg' => '1 kg', '2 kg' => '2 kg', '5 kg' => '5 kg', '10 kg' => '10 kg']],
        'VARIANT_MATERIAL' => ['Variation: material', ['Plastic' => 'Plastic', 'Silicone' => 'Silicone', 'Metal' => 'Metal', 'Stainless steel' => 'Stainless steel', 'Wood' => 'Wood', 'Bamboo' => 'Bamboo', 'Glass' => 'Glass', 'Ceramic' => 'Ceramic', 'Cotton' => 'Cotton', 'Polyester' => 'Polyester', 'Leather' => 'Leather', 'Paper' => 'Paper']],
        'VARIANT_STYLE' => ['Variation: style', ['Standard' => 'Standard', 'Classic' => 'Classic', 'Modern' => 'Modern', 'Slim' => 'Slim', 'Round' => 'Round', 'Square' => 'Square', 'Wall mounted' => 'Wall mounted', 'Freestanding' => 'Freestanding']],
        'VARIANT_FLAVOUR' => ['Variation: flavour', ['Original' => 'Original', 'Vanilla' => 'Vanilla', 'Chocolate' => 'Chocolate', 'Strawberry' => 'Strawberry', 'Mint' => 'Mint', 'Lemon' => 'Lemon']],
        'VARIANT_SCENT' => ['Variation: scent', ['Unscented' => 'Unscented', 'Lavender' => 'Lavender', 'Rose' => 'Rose', 'Citrus' => 'Citrus', 'Ocean' => 'Ocean', 'Vanilla' => 'Vanilla']],
        'VARIANT_CAPACITY' => ['Variation: capacity', ['250 ml' => '250 ml', '500 ml' => '500 ml', '750 ml' => '750 ml', '1 L' => '1 L', '1.5 L' => '1.5 L', '2 L' => '2 L', '5 L' => '5 L', '16 GB' => '16 GB', '32 GB' => '32 GB', '64 GB' => '64 GB', '128 GB' => '128 GB']],
    ];

    public function up(): void
    {
        foreach ($this->lists as $code => [$title, $vals]) {
            if (! DB::table('sys_field_lists')->where('list_code', $code)->exists()) DB::table('sys_field_lists')->insert(['list_code' => $code, 'title' => $title, 'f_fixed' => 0, 'note' => 'Phase 14.4 variation builder – + Add on the builder.', 'created_at' => now(), 'updated_at' => now()]);
            $i = 0; foreach ($vals as $v => $l) { $i++; if (! DB::table('sys_field_options')->where('list_code', $code)->where('value', (string) $v)->exists()) DB::table('sys_field_options')->insert(['list_code' => $code, 'value' => (string) $v, 'label' => $l, 'sort' => $i * 10, 'f_active' => 1]); }
        }
        if (DB::table('sys_field_options')->where('list_code', 'VARIANT_PACK')->whereNull('short_code')->exists()) foreach (DB::table('sys_field_options')->where('list_code', 'VARIANT_PACK')->get() as $o) DB::table('sys_field_options')->where('id', $o->id)->update(['short_code' => (int) $o->value === 1 ? 'P01' : 'P' . str_pad((string) min(99, (int) $o->value), 2, '0', STR_PAD_LEFT)]);      // TB-BLK-P02: a pack's code says its size
        \App\Services\RefCodes::fill();
    }

    public function down(): void
    {
        foreach (array_keys($this->lists) as $code) { DB::table('sys_field_options')->where('list_code', $code)->delete(); DB::table('sys_field_lists')->where('list_code', $code)->delete(); }
    }
};
