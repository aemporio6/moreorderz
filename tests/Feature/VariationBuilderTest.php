<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 14.4: variations in one go – what varies and its values from central lists, every combination a child with its SKU from the codes, weight worked out. */
class VariationBuilderTest extends TestCase
{
    public function test_every_combination_becomes_a_child(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $p = DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'VB', 'product_name_vendor' => 'Brush', 'f_active' => 1, 'f_parent' => 2, 'f_group_name' => 'Brush', 'weight' => '0.2', 'weight_unit' => 'KG']));
        $ax = collect($this->getJson('/api/variation-axes')->assertOk()->json('axes'))->keyBy('axis');
        foreach (['COLOUR', 'SIZE', 'PACK', 'WEIGHT', 'MATERIAL'] as $k) $this->assertTrue($ax->has($k), $k);
        $black = collect($ax['COLOUR']['values'])->first(); $this->assertNotSame('', $black['code']);
        $r = $this->postJson("/api/variations/$p/preview", ['picks' => ['COLOUR' => [$black['value']], 'PACK' => ['1', '2']]])->assertOk()->json();
        $this->assertSame(2, $r['count']); $two = $r['cards'][1];
        $this->assertSame('VB-' . $black['code'] . '-P02', $two['sku']); $this->assertEquals(0.4, $two['weight']); $this->assertSame('KG', $two['weight_unit']); $this->assertStringContainsString('Pack of 2', $two['variant']);
        // + Add a value: kept in the central list with its own code
        $n = $this->postJson('/api/variation-axes/PACK/value', ['label' => 'Pack of 7'])->assertOk()->json(); $this->assertNotSame('', $n['code']);
        $this->assertTrue(DB::table('sys_field_options')->where('list_code', 'VARIANT_PACK')->where('label', 'Pack of 7')->exists());
        // saved through the one save path of the grid
        $s = $this->postJson("/api/variations/$p", ['cards' => array_map(fn ($c) => $c + ['sale_price' => 0], $r['cards'])])->assertOk()->json(); $this->assertSame(2, $s['created'], json_encode($s));
        $child = DB::table('t_product_vendors')->where('SKU_VENDOR', $two['sku'])->first(); $this->assertSame($p, (int) $child->f_id_parent); $this->assertEquals(400, $child->weight_g); $this->assertStringContainsString('Pack of 2', $child->variant);
        // a weight value gives its own weight
        $w = $this->postJson("/api/variations/$p/preview", ['picks' => ['WEIGHT' => ['500 g']]])->json('cards.0'); $this->assertEquals([500, 'G'], [$w['weight'], $w['weight_unit']]);
        // a child made by hand earlier is found by its meaning, not made twice
        DB::table('t_product_vendors')->insert(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'VB - ' . $black['label'] . ' - 3pcs', 'product_name_vendor' => 'Pack of 3 - ' . $black['label'], 'f_active' => 1, 'f_parent' => 3, 'f_id_parent' => $p]));
        $hand = $this->postJson("/api/variations/$p/preview", ['picks' => ['COLOUR' => [$black['value']], 'PACK' => ['3']]])->json('cards.0'); $this->assertSame('child', $hand['exists']); $this->assertSame('VB - ' . $black['label'] . ' - 3pcs', $hand['sku']);
        $this->assertSame('P100', DB::table('sys_field_options')->where('list_code', 'VARIANT_PACK')->where('value', '100')->value('short_code'));
        // the builder never wipes a hand-made child's own price or name
        $hid = (int) DB::table('t_product_vendors')->where('f_id_parent', $p)->where('SKU_VENDOR', 'like', '%3pcs')->value('id'); DB::table('t_product_vendors')->where('id', $hid)->update(['sale_price' => 7.5]);
        $this->postJson("/api/variations/$p", ['cards' => [$hand + ['keep' => 1, 'sale_price' => '']]])->assertOk();
        $this->assertEquals(7.5, DB::table('t_product_vendors')->where('id', $hid)->value('sale_price')); $this->assertStringEndsWith('3pcs', DB::table('t_product_vendors')->where('id', $hid)->value('SKU_VENDOR')); $this->assertStringContainsString('Pack of 3', DB::table('t_product_vendors')->where('id', $hid)->value('product_name_vendor'));
        // the product's own "What varies" is the builder's start
        DB::table('t_product_vendors')->where('id', $p)->update(['var_axes' => 'COLOUR,PACK']); $this->assertSame(['COLOUR', 'PACK'], $this->getJson("/api/variation-axes?product=$p")->json('preset'));
        $again = $this->postJson("/api/variations/$p/preview", ['picks' => ['COLOUR' => [$black['value']], 'PACK' => ['2']]])->json('cards.0'); $this->assertSame('child', $again['exists']);
    }
}
