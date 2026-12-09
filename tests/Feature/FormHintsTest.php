<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\FormHints;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 14.5: the form says on the box what looks wrong, with the fix as one click. */
class FormHintsTest extends TestCase
{
    public function test_hints_with_one_click_fixes(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $by = fn ($h) => collect($h)->keyBy('field')->all();
        $h = $by(FormHints::check('product', ['weight' => '2000', 'weight_unit' => 'KG']));
        $this->assertSame(['weight_unit' => 'G'], $h['weight']['fix']);
        $h = $by(FormHints::check('product', ['dim_l' => '2', 'dim_w' => '3', 'dim_h' => '1', 'dim_unit' => 'MM'])); $this->assertSame(['dim_unit' => 'CM'], $h['dim_l']['fix']);
        DB::table('t_product_vendors')->insert(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'HINT-1', 'product_name_vendor' => 'Kettle', 'f_active' => 1]));
        $h = FormHints::check('t_product_vendor', ['sku_vendor' => 'hint 1']); $fixes = array_column($h, 'fix');
        $this->assertContains(['sku_vendor' => 'HINT-1'], $fixes); $this->assertContains(['sku_vendor' => 'HINT-1-2'], $fixes);
        $h = $by(FormHints::check('product', ['cost' => '4', 'price' => '3'])); $this->assertSame('warn', $h['price']['level']);
        $h = $by(FormHints::check('product', ['cost' => '4', 'price' => ''])); $this->assertSame(['price' => '9.99'], $h['price']['fix']);
        $this->assertTrue(FormHints::gtinOk('5012345678900')); $this->assertFalse(FormHints::gtinOk('5012345678901'));
        $this->assertNotEmpty($this->postJson('/api/form-hints/product', ['values' => ['weight' => '0.5', 'weight_unit' => 'G']])->assertOk()->json('hints'));
        $this->assertStringContainsString('askHints()', (string) file_get_contents(public_path('app/app.js')));
    }

    /** Owner 09-12 23:46: every form gets hints by the kind of box – e-mail, phone, link, dates, percentages, amounts, post codes, names. */
    public function test_every_form_gets_hints_by_the_kind_of_box(): void
    {
        $this->actingAs($this->owner); $sf = \App\Services\RecordService::formOfTable('t_src_suppliers');
        $h = fn (array $v) => collect($this->postJson("/api/form-hints/$sf", ['values' => $v])->assertOk()->json('hints'))->keyBy('field');
        $x = $h(['email' => 'Ali@GMIAL.com', 'phone_whatsapp' => '07700 900123', 'website' => 'example.com', 'supplier_name' => 'Best  Bamboo   Ltd', 'moq' => '-50']);
        $this->assertSame(['email' => 'ali@gmail.com'], $x['email']['fix']);
        $this->assertSame(['phone_whatsapp' => '+447700900123'], $x['phone_whatsapp']['fix']);
        $this->assertSame(['website' => 'https://example.com'], $x['website']['fix']);
        $this->assertSame(['supplier_name' => 'Best Bamboo Ltd'], $x['supplier_name']['fix']);
        $this->assertSame(['moq' => '50'], $x['moq']['fix']);
        $y = $h(['email' => 'not-an-address', 'phone_whatsapp' => '03001234567', 'd_last_audit' => '1899-01-01']);
        $this->assertNull($y['email']['fix']); $this->assertSame('warn', $y['email']['level']);
        $this->assertSame(['phone_whatsapp' => '+923001234567'], $y['phone_whatsapp']['fix']);
        $this->assertStringContainsString('1899', $y['d_last_audit']['text']);
        $this->assertCount(0, $h(['email' => 'ali@gmail.com', 'phone_whatsapp' => '+447700900123', 'website' => 'https://example.com', 'supplier_name' => 'Best Bamboo Ltd', 'moq' => '50']), 'right values: no hint');
    }
}
