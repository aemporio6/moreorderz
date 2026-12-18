<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 18-12: the SKU centre – one product, the SKU of every place under it, batches; the filter chooses the place; a SKU is added once, made by the system when not typed; no double entry. */
class SkuCentreTest extends TestCase
{
    public function test_one_product_shows_the_sku_of_the_chosen_place_and_a_sku_is_added_without_double_entry(): void
    {
        $this->actingAs($this->owner); $this->getJson('/api/sku-centre')->assertStatus(422); config(['app.practice' => true]);
        $f = fn (string $t, array $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); $k = 'SKC' . random_int(1000, 9999);
        $eb = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => $k . 'E', 'f_active' => 1]); $am = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => $k . 'A', 'f_active' => 1]);
        $s1 = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $eb, 'shop_no' => '7' . random_int(10, 99) . 'A', 'shop_name' => 'E shop', 'iso_branch' => 'K1', 'f_active' => 1]); $s2 = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $am, 'shop_no' => '8' . random_int(10, 99) . 'A', 'shop_name' => 'A shop', 'iso_branch' => 'K2', 'f_active' => 1]);
        $v = $f('t_vendors', ['fk_id_ent' => 1, 'vendor_name' => 'Maker ' . $k, 'iso_vendor' => substr($k, -4), 'f_active' => 1]);
        $p1 = $f('t_product_vendors', ['fk_id_ent' => 1, 'fk_id_vendor' => $v, 'product_name_vendor' => "$k Silicone toilet brush grey", 'SKU_VENDOR' => "$k-WH-1", 'ean' => '5060740000011', 'stock' => 4, 'f_active' => 1]);
        $p2 = $f('t_product_vendors', ['fk_id_ent' => 1, 'fk_id_vendor' => $v, 'product_name_vendor' => "$k Dog bowl steel", 'SKU_VENDOR' => "$k-WH-2", 'stock' => 0, 'f_active' => 1]);
        foreach ([[$p1, $s1, $eb, "$k-E-0007", '1234567890', ''], [$p1, $s2, $am, "$k-AMZ-1", '', 'B0TESTASIN']] as [$p, $s, $m, $sku, $item, $asin]) $f('t_product_listings', ['fk_id_ent' => 1, 'fk_id_product' => $p, 'fk_id_branch' => $s, 'fk_id_marketplace' => $m, 'marketplace_sku' => $sku, 'item_id' => $item ?: null, 'asin' => $asin ?: null, 'status' => 'ACTIVE', 'f_active' => 1]);
        foreach (["$k-E-0005", "$k-E-0006"] as $x) $f('t_product_listings', ['fk_id_ent' => 1, 'fk_id_product' => $p1, 'fk_id_branch' => $s1, 'fk_id_marketplace' => $eb, 'marketplace_sku' => $x, 'status' => 'CLOSED', 'f_active' => 0]);
        $f('fin_lots', ['company_id' => 1, 'sku' => "$k-WH-1", 'fk_id_product' => $p1, 'batch_no' => "B-$k", 'received_date' => '2026-06-17', 'qty' => 10, 'qty_left' => 4, 'unit_cost_gbp' => 1.5, 'source' => 'GRN']);
        $get = fn (array $q) => $this->getJson('/api/sku-centre?' . http_build_query(['q' => $k] + $q))->assertOk()->json(); $row = fn (array $d, int $id) => collect($d['rows'])->firstWhere('id', $id);
        $all = $get([]); $this->assertSame(2, $all['total']); $this->assertContains("$k-WH-1", $row($all, $p1)['here']); $this->assertEquals(["B-$k", 4, 1.5], [$row($all, $p1)["batches"][0]["batch"], $row($all, $p1)["batches"][0]["left"], $row($all, $p1)["batches"][0]["cost"]]);
        $am1 = $get(['marketplace' => $am]); $this->assertSame(["$k-AMZ-1"], $row($am1, $p1)['here']); $this->assertSame([], $row($am1, $p2)['here']); $this->assertSame('MARKETPLACE', $am1['place']);      // the product stays, the SKU follows the place
        $sh = $get(['shop' => $s1]); $this->assertContains("$k-E-0007", $row($sh, $p1)['here']); $wh = $get(['place' => 'WAREHOUSE']); $this->assertSame(["$k-WH-2"], $row($wh, $p2)['here']);
        $this->assertSame([$p2], array_column($get(['shop' => $s1, 'has' => 'no'])['rows'], 'id')); $this->assertSame([$p1], array_column($get(['stock' => 'yes'])['rows'], 'id')); $this->assertSame([$p1], array_column($get(['batch' => "B-$k"])['rows'], 'id'));
        $this->assertSame([$p1], array_column($this->getJson('/api/sku-centre?q=B0TESTASIN')->json('rows'), 'id'));
        // no double entry: the same SKU, the same barcode, nearly the same name are found before anything is saved
        $c = $this->postJson('/api/sku-centre/check', ['sku' => strtolower("$k-AMZ-1"), 'ean' => '5060740000011', 'name' => "$k Silicone toilet brush gray"])->assertOk()->json('found'); $this->assertSame(['Barcode', 'Name', 'SKU'], collect($c)->pluck('what')->unique()->sort()->values()->all());
        $this->postJson("/api/sku-centre/$p2/add", ['shops' => [$s1], 'sku' => "$k-E-0007"])->assertStatus(422);      // that SKU is another product's
        // a SKU added in one place; not typed → the system makes it like the shop's other SKUs and marks it
        $sg = $this->getJson("/api/sku-centre/$p2/suggest/$s1")->assertOk()->json(); $this->assertSame(["$k-E-0008", "$k-E-####"], [$sg['sku'], $sg['pattern']]);
        $a = $this->postJson("/api/sku-centre/$p2/add", ['shops' => [$s1, $s2]])->assertOk()->json('lines'); $this->assertSame(['MADE', "$k-E-0008"], [$a[0]['state'], $a[0]['sku']]); $this->assertSame("$k-WH-2-" . DB::table('t_branches')->where('id', $s2)->value('shop_no'), $a[1]['sku']);
        $this->assertSame(1, (int) DB::table('t_product_listings')->where('fk_id_product', $p2)->where('fk_id_branch', $s1)->value('f_sku_by_system')); $this->assertTrue(collect($row($get(['shop' => $s1]), $p2)['listings'])->firstWhere('shop', $s1)['by_system']);
        $this->assertSame('ALREADY', $this->postJson("/api/sku-centre/$p2/add", ['shops' => [$s1]])->json('lines.0.state')); $this->assertSame(1, DB::table('t_product_listings')->where('fk_id_product', $p2)->where('fk_id_branch', $s1)->count());
        // many at once: the system makes the missing ones for a shop; and it finds what is wrong by itself
        $p3 = $f('t_product_vendors', ['fk_id_ent' => 1, 'fk_id_vendor' => $v, 'product_name_vendor' => "$k Cat toy", 'SKU_VENDOR' => "$k-E-0007", 'ean' => '5060740000011', 'stock' => 3, 'f_active' => 1]);      // a warehouse SKU that is another product's listing SKU, and its barcode
        $fl = $this->postJson('/api/sku-centre/fill', ['shop' => $s1, 'products' => [$p2, $p3]])->assertOk()->json(); $this->assertSame([1, 'ALREADY', "$k-E-0009"], [$fl['made'], $fl['lines'][0]['state'], $fl['lines'][1]['sku']]); $this->postJson('/api/sku-centre/fill', ['products' => [$p3]])->assertStatus(422);
        $pr = collect($this->getJson('/api/sku-centre/problems')->assertOk()->json('problems'))->keyBy('code'); $this->assertContains(strtolower("$k-E-0007"), array_column($pr['SAME_SKU']['items'], 'key')); $this->assertContains('5060740000011', array_column($pr['SAME_BARCODE']['items'], 'key'));
        $p4 = $f('t_product_vendors', ['fk_id_ent' => 1, 'fk_id_vendor' => $v, 'product_name_vendor' => "$k Shelf sitter", 'SKU_VENDOR' => '', 'stock' => 9, 'f_active' => 1]); $pr = collect($this->getJson('/api/sku-centre/problems')->json('problems'))->keyBy('code');
        $this->assertContains($p4, collect($pr['NO_CENTRAL']['items'])->pluck('products.0.id')->all()); $this->assertContains($p4, collect($pr['STOCK_NOT_LISTED']['items'])->pluck('products.0.id')->all());
        $t = $this->postJson("/api/sku-centre/$p1/add", ['shops' => [$s1], 'sku' => 'x'])->json('lines.0.state'); $this->assertSame('ALREADY', $t);
    }
}
