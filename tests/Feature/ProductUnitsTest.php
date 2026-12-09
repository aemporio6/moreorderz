<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\RecordService;
use App\Services\Units;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 14.3: weight with its unit, size L × W × H with its unit – from central lists; grams / millimetres kept by themselves. */
class ProductUnitsTest extends TestCase
{
    public function test_weight_and_size_with_units(): void
    {
        $this->assertSame(2000.0, Units::grams('2', 'kg')); $this->assertSame(453.59, Units::grams(1, 'LB')); $this->assertNull(Units::grams('2', null)); $this->assertSame(254.0, Units::mm('10', 'IN'));
        foreach (['product', 't_product_vendor'] as $fk) foreach (['weight_unit' => 'list:WEIGHT_UNIT', 'dim_unit' => 'list:LENGTH_UNIT'] as $f => $src) $this->assertSame($src, DB::table('sys_registry')->where('form_key', $fk)->where('field_name', $f)->value('source'));
        $this->assertSame(['G', 'KG', 'LB', 'OZ'], DB::table('sys_field_options')->where('list_code', 'WEIGHT_UNIT')->orderBy('sort')->pluck('value')->all());
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $id = (int) RecordService::save('t_product_vendor', ['fk_id_ent' => 1, 'sku_vendor' => 'UNIT-1', 'product_name_vendor' => 'Unit kettle', 'weight' => '1.5', 'weight_unit' => 'KG', 'dim_l' => 30, 'dim_w' => 20, 'dim_h' => 10, 'dim_unit' => 'CM'])['id'];
        $p = DB::table('t_product_vendors')->where('id', $id)->first();
        $this->assertEquals(1500, $p->weight_g); $this->assertEquals([300, 200, 100], [(float) $p->item_l_mm, (float) $p->item_w_mm, (float) $p->item_h_mm]); $this->assertSame('30×20×10cm', $p->dimensions);
        RecordService::save('t_product_vendor', ['weight_unit' => 'G'], $id); $this->assertEquals(1.5, DB::table('t_product_vendors')->where('id', $id)->value('weight_g'));
    }
}
