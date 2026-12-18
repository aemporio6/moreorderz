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
        // a SKU sheet: any columns, several sheets, names written once per product – found / new / written twice; the found ones go into the shop chosen
        $txt = "## Sheet name: One\n,Sku,,Carrier,Price\n,$k-WH-1,,royal mail,2.05\n,$k-AMZ-1,,,3\n,$k-NEW-A,,,1\n\n## Sheet name: Two\nBatch Number,Supplier/3rd Party,QTY,SKUs,Photo,Product Name,Unit price\nB7,Maker,5,$k-NEW-A,,Fresh thing,0.61\n,,,$k-NEW-B,,,0.7\n,,,".strtolower("$k-wh-2").",,Other,1\n\n## Sheet name: Notes\nProduct,Raw Price\nBelt,0.5\n";
        $file = fn () => \Illuminate\Http\UploadedFile::fake()->createWithContent('skus.txt', $txt);
        $sh = $this->post('/api/sku-centre/sheet', ['file' => $file(), 'shop' => $s2], ['Accept' => 'application/json'])->assertOk()->json(); $rw = collect($sh['rows'])->keyBy('sku');
        $this->assertSame([6, 5, 3, 2, 1], [$sh['tiles']['Lines in the file'], $sh['tiles']['Different SKUs'], $sh['tiles']['Found in the tool'], $sh['tiles']['New – no product yet'], $sh['tiles']['Written more than once']]); $this->assertSame(['Notes'], $sh['skipped_sheets']);
        $this->assertSame(['FOUND', $p1, 'warehouse SKU', true], [$rw["$k-WH-1"]['state'], $rw["$k-WH-1"]['product'], $rw["$k-WH-1"]['where'], $rw["$k-WH-1"]['to_add']]); $this->assertFalse($rw["$k-AMZ-1"]['to_add'], 'that shop has it already');
        $this->assertEquals(['NEW', 2, 'Fresh thing', 1, 'B7', 'One, Two'], [$rw["$k-NEW-A"]['state'], $rw["$k-NEW-A"]['times'], $rw["$k-NEW-A"]['name'], $rw["$k-NEW-A"]['price'], $rw["$k-NEW-A"]['batch'], $rw["$k-NEW-A"]['sheets']]); $this->assertSame('Fresh thing', $rw["$k-NEW-B"]['name'], 'the name of the product is written on its first line only');
        $n0 = DB::table('t_product_listings')->count(); $this->post('/api/sku-centre/sheet', ['file' => $file(), 'apply' => 1], ['Accept' => 'application/json'])->assertStatus(422); $ap = $this->post('/api/sku-centre/sheet', ['file' => $file(), 'shop' => $s2, 'apply' => 1], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame([2, $n0 + 2], [$ap["added"], DB::table('t_product_listings')->count()]); $this->assertSame('DRAFT', DB::table('t_product_listings')->where('fk_id_branch', $s2)->where('marketplace_sku', "$k-WH-1")->value('status'));      // p2 already has its system-made SKU there, yet the sheet's own SKU... 
        $this->assertSame(0, $this->post('/api/sku-centre/sheet', ['file' => $file(), 'shop' => $s2, 'apply' => 1], ['Accept' => 'application/json'])->json('added'), 'nothing twice');
        // an old listing of another product with the same SKU does not make it "two products"; the new SKUs become products under the supplier of the sheet's own products
        $tw = $f('t_product_vendors', ['fk_id_ent' => 1, 'fk_id_vendor' => $v, 'product_name_vendor' => "$k old twin", 'SKU_VENDOR' => "$k-OLD", 'stock' => 0, 'f_active' => 0]); $f('t_product_listings', ['fk_id_ent' => 1, 'fk_id_product' => $tw, 'fk_id_branch' => $s1, 'fk_id_marketplace' => $eb, 'marketplace_sku' => "$k-WH-1", 'status' => 'CLOSED', 'f_active' => 0]);
        $sh = $this->post('/api/sku-centre/sheet', ['file' => $file()], ['Accept' => 'application/json'])->assertOk()->json(); $rw = collect($sh['rows'])->keyBy('sku'); $this->assertSame(['FOUND', $p1, 0], [$rw["$k-WH-1"]['state'], $rw["$k-WH-1"]['product'], $sh['tiles']['One SKU, two products']]); $this->assertSame("Maker $k", $rw["$k-NEW-A"]['would_vendor']);
        $typo = fn () => \Illuminate\Http\UploadedFile::fake()->createWithContent('t.csv', "Sku,Name\n$k-WH-11,Typed wrongly\n$k-FRESH-BLU,Short\n$k-FRESH-BLUE,Long\n$k-FRESH-5,Pack 5\n$k-FRESH-50,Pack 50\n"); $ty = collect($this->post('/api/sku-centre/sheet', ['file' => $typo()], ['Accept' => 'application/json'])->assertOk()->json('rows'))->keyBy('sku');
        $this->assertSame([null, strtolower("$k-FRESH-BLUE"), null, null, null], [$ty["$k-WH-11"]['like'], $ty["$k-FRESH-BLU"]['like'], $ty["$k-FRESH-BLUE"]['like'], $ty["$k-FRESH-5"]['like'], $ty["$k-FRESH-50"]['like']], 'one letter away = doubtful; a pack size (…-5 / …-50) is not a typing mistake');
        $this->assertSame(4, $this->post('/api/sku-centre/sheet', ['file' => $typo(), 'apply' => 1, 'make' => 1], ['Accept' => 'application/json'])->json('made'), 'the doubtful one is left'); $this->assertSame(1, $this->post('/api/sku-centre/sheet', ['file' => $typo(), 'apply' => 1, 'make' => 1, 'all' => 1], ['Accept' => 'application/json'])->json('made'));
        // the owner decides a doubtful one: "same product" keeps it as another name (found next time), "real" makes its own product
        $this->postJson('/api/sku-centre/sheet/decide', ['sku' => "$k-FRESH-BLX", 'as' => 'SAME', 'like' => "$k-WH-1"])->assertOk(); $this->assertSame([$p1, 'another name of a product (decided before)'], (fn ($x) => [$x['product'], $x['where']])(collect($this->post('/api/sku-centre/sheet', ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('a.csv', "Sku\n$k-FRESH-BLX\n")], ['Accept' => 'application/json'])->json('rows'))->first()));
        $this->postJson('/api/sku-centre/sheet/decide', ['sku' => "$k-REAL-1", 'as' => 'REAL', 'name' => 'Own thing', 'price' => 2.5, 'vendor' => $v])->assertOk(); $this->assertSame('Own thing', DB::table('t_product_vendors')->where('SKU_VENDOR', "$k-REAL-1")->value('product_name_vendor')); $this->postJson('/api/sku-centre/sheet/decide', ['sku' => "$k-REAL-1", 'as' => 'REAL'])->assertStatus(422);
        // SKU codes: an unexplained code is listed with its use; once explained as a supplier the buy readers know it
        $code = 'Q' . chr(65 + random_int(0, 25)) . chr(65 + random_int(0, 25)); foreach ([1, 2, 3] as $n) $f('t_product_vendors', ['fk_id_ent' => 1, 'fk_id_vendor' => $v, 'product_name_vendor' => "$k code $n", 'SKU_VENDOR' => "$code-$k-$n", 'stock' => 0, 'f_active' => 1]);
        $cd = collect($this->getJson('/api/sku-centre/codes')->assertOk()->json('rows'))->keyBy('code'); $this->assertSame(['OPEN', 3], [$cd[$code]['state'], $cd[$code]['used']]);
        $this->postJson('/api/sku-centre/codes', ['code' => $code, 'kind' => 'SUPPLIER'])->assertStatus(422); $this->postJson('/api/sku-centre/codes', ['code' => strtolower($code), 'kind' => 'SUPPLIER', 'vendor' => $v, 'label' => 'Maker'])->assertOk();
        $this->assertSame($v, (int) \App\Services\PurchaseAudit::vendorsByIso()[$code]->id); $this->assertSame('SET', collect($this->getJson('/api/sku-centre/codes')->json('rows'))->firstWhere('code', $code)['state']);
        $mk = $this->post('/api/sku-centre/sheet', ['file' => $file(), 'apply' => 1, 'make' => 1], ['Accept' => 'application/json'])->assertOk()->json(); $this->assertSame(2, $mk['made']); $np = DB::table('t_product_vendors')->where('SKU_VENDOR', "$k-NEW-B")->first();
        $this->assertEquals(['Fresh thing', $v, 1, 0, 0.7], [$np->product_name_vendor, $np->fk_id_vendor, $np->f_active, $np->stock, $np->raw_price]); $this->assertSame(0, $this->post('/api/sku-centre/sheet', ['file' => $file(), 'apply' => 1, 'make' => 1], ['Accept' => 'application/json'])->json('made'), 'nothing twice');
        // every product / listing form refuses a SKU that is another product's, and says whose
        $lid = (int) DB::table('t_product_listings')->where('fk_id_product', $p1)->where('marketplace_sku', "$k-AMZ-1")->value('id');
        try { \App\Services\RecordService::save('listing', ['msku' => "$k-WH-2"], $lid); $this->fail('a listing took another product\'s SKU'); } catch (\Illuminate\Validation\ValidationException $e) { $this->assertStringContainsString('warehouse SKU of', json_encode($e->errors())); }
        try { \App\Services\RecordService::save('product', ['sku_vendor' => "$k-E-0007"], $p2); $this->fail('a product took another product\'s listing SKU'); } catch (\Illuminate\Validation\ValidationException $e) { $this->assertStringContainsString('is already', json_encode($e->errors())); }
        \App\Services\RecordService::save('listing', ['msku' => "$k-AMZ-1"], $lid);      // its own SKU again is fine
        $t = $this->postJson("/api/sku-centre/$p1/add", ['shops' => [$s1], 'sku' => 'x'])->json('lines.0.state'); $this->assertSame('ALREADY', $t);
    }
}
