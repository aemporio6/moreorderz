<?php

namespace Tests\Feature;

use App\Services\ListingReady;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 03-12: what each product still needs before it can be listed – filled on the screen; a sister of the same size shares parcel weight and size. */
class ListingReadyTest extends TestCase
{
    public function test_needs_inline_fill_and_family_fill(): void
    {
        $brand = (int) DB::table('cat_brands')->insertGetId(RecordService::fillNotNull('cat_brands', ['fk_id_ent' => 1, 'brand_name' => 'Ready Brand', 'f_active' => 1, 'f_own' => 1]));
        $p = function (string $sku, array $x = []) use ($brand) { $id = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => $sku, 'product_name_vendor' => "Thing $sku", 'fk_id_brand' => $brand, 'f_active' => 1, 'f_parent' => 1]));
            DB::table('t_product_vendors')->where('id', $id)->update($x + ['ean' => null, 'upc' => null, 'sale_price' => 0, 'pack_weight_g' => null, 'pack_l_mm' => null, 'pack_w_mm' => null, 'pack_h_mm' => null, 'product_img' => null, 'product_description' => null, 'f_id_parent' => 0]); return $id; };
        $par = $p('LR-PARENT', ['f_parent' => 2]); $full = $p('LR-GREY-2', ['f_parent' => 3, 'f_id_parent' => $par, 'ean' => '5060000000059', 'sale_price' => 9.99, 'pack_weight_g' => 480, 'pack_l_mm' => 212, 'pack_w_mm' => 111, 'pack_h_mm' => 47, 'product_img' => 'https://img.example/g.jpg', 'product_description' => 'Good', 'stock' => 5]);
        $sis = $p('LR-BLACK-2', ['f_parent' => 3, 'f_id_parent' => $par]); $other = $p('LR-BLACK-4', ['f_parent' => 3, 'f_id_parent' => $par]);
        $fld = (int) DB::table('cat_marketplace_fields')->insertGetId(RecordService::fillNotNull('cat_marketplace_fields', ['fk_id_marketplace' => 1, 'field_name' => 'size', 'field_label' => 'Size', 'field_type' => 'text', 'f_active' => 1]));
        foreach ([$full => 'Pack of 2', $sis => 'Pack of 2', $other => 'Pack of 4'] as $id => $v) DB::table('t_product_marketplace_values')->insert(['fk_id_product' => $id, 'fk_id_marketplace' => 1, 'fk_id_field' => $fld, 'field_value' => $v, 'updated_at' => now()]);

        $this->actingAs($this->owner); $d = $this->getJson("/api/listing-ready?brand=$brand")->assertOk()->json(); $rows = collect($d['rows'])->keyBy('sku');
        $this->assertSame([3, 1, 1], [$d['all'], $d['ready'], $d['family']], 'the parent is not a listing; one sister can be filled'); $this->assertSame('LR-GREY-2', $d['rows'][0]['sku'], 'what has stock comes first');
        $this->assertSame([], $rows['LR-GREY-2']['need']); $this->assertSame(['ean', 'price', 'weight', 'size', 'text'], $rows['LR-BLACK-2']['need'], 'its picture comes from its sister');
        $this->assertSame(2, $this->getJson("/api/listing-ready?brand=$brand&need=weight")->json('count'));
        /* owner 09-12 23:46: more filters from the back end */
        $fk = array_column($d['filters'], 'label', 'key'); $this->assertSame(['Stock', 'Single / variation', 'Missing'], array_values(array_intersect_key($fk, array_flip(['stock', 'kind', 'missing']))));
        $kind = collect($d['filters'])->firstWhere('key', 'kind')['options']; $child = collect($kind)->firstWhere(0, 'child');
        $this->assertNotNull($child); $this->assertSame($child[2], $this->getJson("/api/listing-ready?brand=$brand&kind=child")->json('count'));
        $this->postJson("/api/listing-ready/$sis", ['ean' => '12'])->assertStatus(422); $this->postJson("/api/listing-ready/$sis", ['ean' => '5060000000059'])->assertStatus(422);
        $r = $this->postJson("/api/listing-ready/$sis", ['ean' => '5060000000066', 'price' => '8.5'])->assertOk()->json(); $this->assertSame([2, ['weight', 'size', 'text']], [$r['saved'], $r['row']['need']]);
        $dry = $this->postJson('/api/listing-ready/family', ['brand' => $brand])->assertOk()->json(); $this->assertSame([true, 'LR-BLACK-2', 'LR-GREY-2'], [$dry['dry'], $dry['rows'][0]['sku'], $dry['rows'][0]['from']]); $this->assertNull(DB::table('t_product_vendors')->where('id', $sis)->value('pack_weight_g'));
        $this->postJson('/api/listing-ready/family', ['brand' => $brand, 'save' => true])->assertOk();
        $this->assertSame([480, 212, 111, 47], array_values(array_map('intval', (array) DB::table('t_product_vendors')->where('id', $sis)->first(['pack_weight_g', 'pack_l_mm', 'pack_w_mm', 'pack_h_mm'])))); $this->assertNull(DB::table('t_product_vendors')->where('id', $other)->value('pack_weight_g'), 'another size is not the same parcel');
        // the text is written on the screen and the listing file reads it
        $this->assertSame(['', '', '', '', ''], $this->getJson("/api/listing-ready/$sis/text")->assertOk()->json('bullets'));
        $t = $this->postJson("/api/listing-ready/$sis/text", ['description' => 'Soft bristles.', 'bullets' => ['Cleans under the rim', '', 'Dries fast']])->assertOk()->json(); $this->assertNotContains('text', $t['row']['need']);
        $this->assertSame(['Cleans under the rim', '', 'Dries fast', '', ''], $this->getJson("/api/listing-ready/$sis/text")->json('bullets'));
        $shop = (int) DB::table('t_branches')->insertGetId(RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'LR Shop', 'f_active' => 1, 'fk_id_marketplace' => 1, 'iso_branch' => 'R' . random_int(100, 999)]));
        $lf = \App\Services\ListingFile::rows(1, $shop, [$sis])['rows'][0]; $this->assertSame([['Cleans under the rim', 'Dries fast'], 'Soft bristles.'], [$lf['bullets'], $lf['description']]);
        $this->postJson("/api/listing-ready/$sis/text", ['description' => '', 'bullets' => []])->assertOk(); $this->assertContains('text', collect($this->getJson("/api/listing-ready?brand=$brand")->json('rows'))->firstWhere('id', $sis)['need']);
        $this->assertSame('', \App\Services\PrintService::brandFoot(1, [$brand]), 'nothing typed on the brand: nothing printed');
        DB::table('cat_brands')->where('id', $brand)->update(['website' => 'https://www.ready.example', 'legal_line' => 'Keep dry']); $this->assertStringContainsString('>Keep dry<', \App\Services\PrintService::brandFoot(1, [$brand])); $this->assertStringNotContainsString('ready.example', \App\Services\PrintService::brandFoot(1, [$brand]), 'the website only when the setting says so');
        $this->assertSame('', \App\Services\PrintService::brandFoot(1, [$brand, 99]), 'a mixed parcel carries no brand words');
        $this->actingAs($this->makeUser('VIEWER'))->postJson("/api/listing-ready/$sis", ['price' => '1'])->assertStatus(403);
    }
}
