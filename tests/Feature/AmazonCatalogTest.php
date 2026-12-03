<?php

namespace Tests\Feature;

use App\Services\AmazonCatalog;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 03-12: Amazon listings come in from the Seller Central reports – products, parent / child, pictures, one listing per ASIN, FBA stock. */
class AmazonCatalogTest extends TestCase
{
    public function test_amazon_listings_load_in_order_and_twice_is_the_same(): void
    {
        $mp = (int) DB::table('cat_marketplaces')->insertGetId(RecordService::fillNotNull('cat_marketplaces', ['marketplace_short' => 'AMZT']));
        $shop = (int) DB::table('t_branches')->insertGetId(RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'Amz Test Shop', 'fk_id_marketplace' => $mp, 'iso_branch' => 'AT' . random_int(10, 99)]));
        $brand = (int) DB::table('cat_brands')->insertGetId(RecordService::fillNotNull('cat_brands', ['fk_id_ent' => 1, 'brand_name' => 'Test Leaves', 'f_active' => 1]));
        $old = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'AC-CHILD-1', 'product_name_vendor' => 'Old name kept', 'f_active' => 1]));
        $gone = (int) DB::table('t_product_listings')->insertGetId(RecordService::fillNotNull('t_product_listings', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'fk_id_marketplace' => $mp, 'asin' => 'B0GONE0001', 'marketplace_sku' => 'GONE', 'status' => 'ACTIVE', 'f_active' => 1]));
        $skus = [
            ['sku' => 'AC-CHILD-1', 'asin' => 'B0AC000001', 'title' => 'Brush pack of 1', 'price' => '6.99', 'status' => 'Active', 'channel' => 'AMAZON_EU', 'open' => '2025-01-14', 'ean' => '5060000000011', 'cond' => 'New', 'fnsku' => 'X00AC1', 'brand' => 'test leaves',
                'parent_sku' => 'AC-PARENT', 'imgs' => ['https://img.example/a.jpg', 'https://img.example/b.jpg'], 'bullets' => ['One', 'Two'], 'kw' => 'brush toilet', 'colour' => 'Grey', 'n' => '1', 'fba' => ['fulfillable' => '437', 'reserved' => '4', 'inbound_shipped' => '120']],
            ['sku' => 'AC-PARENT', 'asin' => 'B0ACPARENT', 'title' => 'Brush set', 'status' => 'Incomplete', 'channel' => 'DEFAULT', 'cond' => 'New', 'brand' => 'Test Leaves', 'parentage' => 'Parent'],
            ['sku' => 'amzn.gr.AC-CHILD-1-xx-LN', 'asin' => 'B0AC000001', 'title' => 'Brush pack of 1', 'price' => '5.11', 'status' => 'Active', 'channel' => 'AMAZON_EU', 'cond' => 'Used', 'fba' => ['fulfillable' => '1']],
        ];
        $dry = AmazonCatalog::load(1, $shop, $skus, ['brand_name' => ['Test Leaves' => $brand]], true);
        $this->assertSame([1, 1, 2, 1], [$dry['products_new'], $dry['products_found'], $dry['listings_new'], $dry['listings_off']]); $this->assertSame(0, DB::table('t_product_listings')->where('fk_id_branch', $shop)->where('asin', 'B0AC000001')->count(), 'a dry run writes nothing');
        foreach ([1, 2] as $time) $r = AmazonCatalog::load(1, $shop, $skus, ['brand_name' => ['Test Leaves' => $brand], 'date' => '2026-12-03'], false);
        $this->assertSame([0, 2, 0, 2], [$r['products_new'], $r['products_found'], $r['listings_new'], $r['listings_updated']], 'the second run finds everything');
        $parent = DB::table('t_product_vendors')->where('SKU_VENDOR', 'AC-PARENT')->first(); $child = DB::table('t_product_vendors')->where('id', $old)->first();
        $this->assertSame([2, $brand], [(int) $parent->f_parent, (int) $parent->fk_id_brand]);
        $this->assertSame(['Old name kept', 3, (int) $parent->id, $brand, '5060000000011', 'https://img.example/a.jpg'], [$child->product_name_vendor, (int) $child->f_parent, (int) $child->f_id_parent, (int) $child->fk_id_brand, $child->ean, $child->product_img]);
        $this->assertSame(['https://img.example/a.jpg', 'https://img.example/b.jpg'], DB::table('t_product_vendors_images')->where('fk_id_product_vendors', $old)->where('fk_id_marketplace', $mp)->orderBy('sort_no')->pluck('image_url')->all());
        $l = DB::table('t_product_listings')->where('fk_id_branch', $shop)->where('asin', 'B0AC000001')->get(); $this->assertCount(1, $l, 'one listing per ASIN');
        $this->assertSame(['AC-CHILD-1', 'X00AC1', 'ACTIVE', 'FBA', $old, 'https://www.amazon.co.uk/dp/B0AC000001'], [$l[0]->marketplace_sku, $l[0]->fnsku, $l[0]->status, $l[0]->fulfilment, (int) $l[0]->fk_id_product, $l[0]->listing_url]); $this->assertEquals(6.99, (float) $l[0]->price);
        $this->assertSame([0, 'CLOSED'], [(int) DB::table('t_product_listings')->where('id', $gone)->value('f_active'), DB::table('t_product_listings')->where('id', $gone)->value('status')]);
        $this->assertSame(2, DB::table('fin_fba_stock_snapshots')->where('branch_id', $shop)->where('snapshot_date', '2026-12-03')->count()); $this->assertSame(437, (int) DB::table('fin_fba_stock_snapshots')->where('branch_id', $shop)->where('sku', 'AC-CHILD-1')->value('fulfillable'));
        $f = DB::table('cat_marketplace_fields')->where('fk_id_marketplace', $mp)->pluck('id', 'field_name');
        $this->assertSame('One', DB::table('t_product_marketplace_values')->where('fk_id_product', $old)->where('fk_id_field', $f['bullet_1'])->value('field_value'));
        $this->assertSame('amzn.gr.AC-CHILD-1-xx-LN', DB::table('t_product_marketplace_values')->where('fk_id_product', $old)->where('fk_id_field', $f['other_skus'])->value('field_value'));
    }
}
