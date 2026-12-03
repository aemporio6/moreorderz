<?php

namespace Tests\Feature;

use App\Services\ListingFile;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 03-12: eBay / TikTok listings are made from the tool's inventory – the listing file of not-listed products, with what is still missing. */
class ListingFileTest extends TestCase
{
    public function test_the_listing_file_is_made_from_what_the_tool_knows(): void
    {
        $mk = fn (string $short) => (int) DB::table('cat_marketplaces')->insertGetId(RecordService::fillNotNull('cat_marketplaces', ['marketplace_short' => $short, 'f_active' => 1]));
        $eb = $mk('EBAY LF'); $tt = $mk('TIKTOK LF'); $am = $mk('AMAZON LF');
        $shop = fn (int $mp, string $n) => (int) DB::table('t_branches')->insertGetId(RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_name' => $n, 'shop_no' => (string) random_int(700, 999), 'fk_id_marketplace' => $mp, 'f_active' => 1, 'iso_branch' => 'L' . random_int(100, 999)]));
        $se = $shop($eb, 'LF eBay'); $st = $shop($tt, 'LF TikTok');
        $brand = (int) DB::table('cat_brands')->insertGetId(RecordService::fillNotNull('cat_brands', ['fk_id_ent' => 1, 'brand_name' => 'LF Brand', 'f_active' => 1]));
        $long = 'Silicone Toilet Brush with Holder Set Pack of 2 - Flat Flexible Head Under-Rim Clean Where Others Miss, Non-Stick';
        $full = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'LF-FULL', 'product_name_vendor' => 'Short name', 'ean' => '5060000000042', 'fk_id_brand' => $brand, 'stock' => 12, 'sale_price' => 9.5, 'pack_weight_g' => 1240, 'pack_l_mm' => 212, 'pack_w_mm' => 111, 'pack_h_mm' => 47, 'f_active' => 1]));
        $bare = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'LF-BARE', 'product_name_vendor' => 'Bare thing', 'stock' => 0, 'f_active' => 1]));
        DB::table('t_product_vendors')->where('id', $bare)->update(['ean' => null, 'upc' => null, 'sale_price' => 0, 'pack_weight_g' => null, 'pack_l_mm' => null, 'unit_gross_weight' => null, 'product_img' => null, 'product_description' => null]);
        DB::table('t_product_marketplace_prices')->insert(RecordService::fillNotNull('t_product_marketplace_prices', ['fk_id_product' => $full, 'fk_id_marketplace' => $eb, 'sale_price' => 11.99]));
        foreach (['https://img.example/1.jpg', 'https://img.example/2.jpg'] as $i => $u) DB::table('t_product_vendors_images')->insert(RecordService::fillNotNull('t_product_vendors_images', ['fk_id_product_vendors' => $full, 'fk_id_marketplace' => $am, 'image_url' => $u, 'f_main' => $i ? 0 : 1, 'sort_no' => $i + 1]));
        foreach (['bullet_1' => 'Cleans under the rim', 'bullet_2' => 'Dries fast', 'colour' => 'Grey', 'size' => 'Pack of 2'] as $k => $v) { $f = (int) DB::table('cat_marketplace_fields')->insertGetId(RecordService::fillNotNull('cat_marketplace_fields', ['fk_id_marketplace' => $am, 'field_name' => $k, 'field_label' => $k, 'field_type' => 'text', 'f_active' => 1]));
            DB::table('t_product_marketplace_values')->insert(['fk_id_product' => $full, 'fk_id_marketplace' => $am, 'fk_id_field' => $f, 'field_value' => $v, 'updated_at' => now()]); }
        DB::table('t_product_listings')->insert(RecordService::fillNotNull('t_product_listings', ['fk_id_ent' => 1, 'fk_id_product' => $full, 'fk_id_branch' => 990001, 'fk_id_marketplace' => $am, 'asin' => 'B0LFFULL01', 'listing_title' => $long, 'status' => 'ACTIVE', 'f_active' => 1]));

        $this->actingAs($this->owner);
        $d = ListingFile::rows(1, $se, [$full, $bare]); $r = collect($d['rows'])->keyBy('sku'); $this->assertTrue($d['ebay']);
        $this->assertLessThanOrEqual(80, mb_strlen($r['LF-FULL']['title'])); $this->assertStringStartsWith('Silicone Toilet Brush with Holder Set Pack of 2', $r['LF-FULL']['title']);
        $this->assertSame([11.99, 12, 2, 1240, 21.2, 'Grey', 'LF Brand', ['title cut to 80 letters for eBay – check it']], [$r['LF-FULL']['price'], $r['LF-FULL']['qty'], count($r['LF-FULL']['pictures']), $r['LF-FULL']['weight_g'], $r['LF-FULL']['l_cm'], $r['LF-FULL']['colour'], $r['LF-FULL']['brand'], $r['LF-FULL']['need']]);
        foreach (['no picture', 'no price for this marketplace', 'no stock', 'no EAN'] as $n) $this->assertContains($n, $r['LF-BARE']['need']);
        $csv = $this->get("/api/not-listed/file?shop=$se&ids=$full,$bare")->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $this->assertStringContainsString('"*Action(SiteID=UK|Country=GB|Currency=GBP|Version=1193|CC=UTF-8)","CustomLabel","*Category","*Title"', $csv);
        $this->assertStringContainsString('"Add","LF-FULL","","Silicone Toilet Brush', $csv); $this->assertStringContainsString('"https://img.example/1.jpg|https://img.example/2.jpg","<ul><li>Cleans under the rim</li><li>Dries fast</li></ul>","FixedPrice","GTC","11.99","12","United Kingdom","1","240","21.2","11.1","4.7"', $csv);
        $t = ListingFile::rows(1, $st, [$full]); $this->assertFalse($t['ebay']); $this->assertSame([$long, 9.5], [$t['rows'][0]['title'], $t['rows'][0]['price']], 'another marketplace: the whole title, the product\'s own price');
        $this->assertStringContainsString('"SKU","Title","Brand","EAN","Price","Quantity"', $this->get("/api/not-listed/file?shop=$st&ids=$full")->assertOk()->getContent());
        $p = $this->getJson("/api/not-listed/preview?shop=$se&ids=$full,$bare")->assertOk()->json(); $this->assertSame([2, 0, 'https://img.example/1.jpg'], [count($p['rows']), $p['ready'], collect($p['rows'])->firstWhere('sku', 'LF-FULL')['picture']]);
        $this->assertSame(0, DB::table('t_product_listings')->where('fk_id_branch', $se)->count(), 'the file writes no listing');
        $this->actingAs($this->makeUser('VIEWER'))->getJson("/api/not-listed/preview?shop=$se&ids=$full")->assertStatus(403);
    }
}
