<?php

namespace Tests\Feature;

use App\Services\AmazonReports;
use App\Services\RecordService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Owner 03-12: the three Seller Central reports are known by their headings, put together per SKU, counted first and loaded with one press. */
class AmazonReportsTest extends TestCase
{
    private function files(): array
    {
        $dir = sys_get_temp_dir() . '/amzrep' . random_int(1000, 9999); mkdir($dir);
        $all = "item-name\titem-description\tlisting-id\tseller-sku\tprice\tquantity\topen-date\tproduct-id-type\titem-condition\tasin1\tproduct-id\tfulfillment-channel\tstatus\n"
            . "Brush pack of 1\t\tL1\tAR-CHILD-1\t6.99\t\t14/01/2025 17:40:16 GMT\t4\t11\tB0AR000001\t5060000000028\tAMAZON_EU\tActive\n"
            . "Brush set\t\tL2\tAR-PARENT\t\t\t27/11/2026 10:00:00 GMT\t1\t11\tB0ARPARENT\tB0ARPARENT\tDEFAULT\tIncomplete\n";
        $fba = "sku\tfnsku\tasin\tproduct-name\tcondition\tyour-price\tafn-fulfillable-quantity\tafn-unsellable-quantity\tafn-reserved-quantity\tafn-inbound-working-quantity\tafn-inbound-shipped-quantity\tafn-inbound-receiving-quantity\n"
            . "AR-CHILD-1\tX00AR1\tB0AR000001\tBrush pack of 1\tNew\t6.99\t437\t0\t4\t0\t120\t0\n";
        file_put_contents("$dir/All_Listings_Report_12-03-2026.txt", $all); file_put_contents("$dir/9990001.txt", $fba); file_put_contents("$dir/notes.txt", "just\tsome\tnotes\n1\t2\t3\n");
        $x = new \PhpOffice\PhpSpreadsheet\Spreadsheet(); $x->getActiveSheet()->setTitle('Instructions'); $t = $x->createSheet(); $t->setTitle('Template'); $m = '[marketplace_id=XX][language_tag=en_GB]';
        $cols = ['::listing_status', 'contribution_sku#1.value', 'product_type#1.value', "parentage_level[marketplace_id=XX]#1.value", "child_parent_sku_relationship[marketplace_id=XX]#1.parent_sku", "item_name$m#1.value", "brand$m#1.value",
            "main_product_image_locator[marketplace_id=XX]#1.media_location", "other_product_image_locator_1[marketplace_id=XX]#1.media_location", "bullet_point$m#1.value", "bullet_point$m#2.value", "generic_keyword$m#1.value", "color$m#1.value", "size$m#1.value",
            "number_of_items[marketplace_id=XX]#1.value", "purchasable_offer[marketplace_id=XX][audience=ALL]#1.minimum_seller_allowed_price#1.schedule#1.value_with_tax", "item_package_dimensions[marketplace_id=XX]#1.length.value", "item_package_dimensions[marketplace_id=XX]#1.length.unit",
            "item_package_weight[marketplace_id=XX]#1.value", "item_package_weight[marketplace_id=XX]#1.unit"];
        $t->fromArray([['settings=x'], [null], ['Status', 'SKU'], ['Status', 'SKU'], $cols, ['Active', 'ABC123', 'X', 'Parent', 'ABC123', 'Adidas Blue Sneakers'],
            ['Active', 'AR-CHILD-1', 'CLEANING_BRUSH', 'Child', 'AR-PARENT', 'Brush pack of 1', 'Zed Leaves', 'https://img.example/a.jpg', 'https://img.example/b.jpg', 'One', 'Two', 'brush toilet', 'Grey', 'Pack of 1', '1', '5.39', '21.2', 'Centimetres', '240', 'Grams'],
            ['Active', 'AR-PARENT', 'CLEANING_BRUSH', 'Parent', null, 'Brush set', 'Zed Leaves']], null, 'A1', true);
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($x))->save("$dir/CategoryListingsReport_12-03-2026.xlsm");
        return [$dir, ['All_Listings_Report_12-03-2026.txt', 'CategoryListingsReport_12-03-2026.xlsm', '9990001.txt', 'notes.txt']];
    }

    public function test_the_three_reports_are_known_put_together_counted_and_loaded(): void
    {
        Storage::fake('local'); [$dir, $names] = $this->files();
        $mp = (int) DB::table('cat_marketplaces')->insertGetId(RecordService::fillNotNull('cat_marketplaces', ['marketplace_short' => 'AMAZON UK T']));
        $shop = (int) DB::table('t_branches')->insertGetId(RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'Rep Test Shop', 'f_active' => 1, 'fk_id_marketplace' => $mp, 'iso_branch' => 'RT' . random_int(10, 99)]));
        foreach (['Zed Leaves 14', 'Zed Leaves 21'] as $i => $b) $brand[$i] = (int) DB::table('cat_brands')->insertGetId(RecordService::fillNotNull('cat_brands', ['fk_id_ent' => 1, 'brand_name' => $b, 'f_active' => 1]));
        DB::table('t_product_vendors')->insert(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'ZL-OLD', 'product_name_vendor' => 'x', 'fk_id_brand' => $brand[1], 'f_active' => 1]));
        $gone = (int) DB::table('t_product_listings')->insertGetId(RecordService::fillNotNull('t_product_listings', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'fk_id_marketplace' => $mp, 'asin' => 'B0GONE0002', 'marketplace_sku' => 'GONE', 'status' => 'ACTIVE', 'f_active' => 1]));

        $this->assertSame(['ALL', 'CATEGORY', 'FBA', null], array_map(fn ($n) => AmazonReports::read("$dir/$n", $n)['kind'] ?? null, $names));
        $this->actingAs($this->owner);
        $page = $this->getJson('/api/amazon-reports')->assertOk()->json(); $this->assertContains($shop, array_column($page['shops'], 'id'));
        $h = $this->post('/api/amazon-reports', ['files' => array_map(fn ($n) => new UploadedFile("$dir/$n", $n, null, null, true), $names)], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame([2, '2026-12-03', ['notes.txt'], [['name' => 'Zed Leaves', 'skus' => 2]]], [$h['skus'], $h['date'], $h['unknown'], $h['brands']]); $this->assertSame([2, 2, 1], array_column($h['reports'], 'rows'));
        $dry = $this->postJson('/api/amazon-reports/load', ['token' => $h['token'], 'shop' => $shop])->assertOk()->json();
        $this->assertSame([2, 2, 1, true, $brand[1]], [$dry['products_new'], $dry['listings_new'], $dry['listings_off'], $dry['dry'], $dry['brand_map']['Zed Leaves']], 'of two brands with the name, the one already used most');
        $this->assertSame(0, DB::table('t_product_vendors')->where('SKU_VENDOR', 'AR-CHILD-1')->count(), 'counting writes nothing');
        $this->postJson('/api/amazon-reports/load', ['token' => $h['token'], 'shop' => $shop, 'brands' => ['Zed Leaves' => $brand[0]], 'save' => true])->assertOk()->assertJsonPath('products_new', 2);
        $c = DB::table('t_product_vendors')->where('SKU_VENDOR', 'AR-CHILD-1')->first(); $p = DB::table('t_product_vendors')->where('SKU_VENDOR', 'AR-PARENT')->first();
        $this->assertSame([3, (int) $p->id, $brand[0], '5060000000028', 212, 240], [(int) $c->f_parent, (int) $c->f_id_parent, (int) $c->fk_id_brand, $c->ean, (int) $c->pack_l_mm, (int) $c->pack_weight_g]);
        $l = DB::table('t_product_listings')->where('fk_id_branch', $shop)->where('asin', 'B0AR000001')->first(); $this->assertSame(['X00AR1', 'FBA', 'ACTIVE', '2025-01-14'], [$l->fnsku, $l->fulfilment, $l->status, substr((string) $l->d_listed, 0, 10)]); $this->assertEquals(5.39, (float) $l->min_price);
        $this->assertSame(0, (int) DB::table('t_product_listings')->where('id', $gone)->value('f_active'), 'with the All Listings Report an old listing is closed');
        $this->assertSame(437, (int) DB::table('fin_fba_stock_snapshots')->where('branch_id', $shop)->where('snapshot_date', '2026-12-03')->where('sku', 'AR-CHILD-1')->value('fulfillable'));
        $this->postJson('/api/amazon-reports/load', ['token' => $h['token'], 'shop' => $shop, 'save' => true])->assertStatus(422);      // the kept lines are gone after the load

        // only the FBA report: nothing is closed
        DB::table('t_product_listings')->where('id', $gone)->update(['f_active' => 1, 'status' => 'ACTIVE']);
        $h2 = $this->post('/api/amazon-reports', ['files' => [new UploadedFile("$dir/9990001.txt", '9990001.txt', null, null, true)]], ['Accept' => 'application/json'])->assertOk()->json();
        $this->postJson('/api/amazon-reports/load', ['token' => $h2['token'], 'shop' => $shop, 'save' => true])->assertOk()->assertJsonPath('listings_off', 0); $this->assertSame(1, (int) DB::table('t_product_listings')->where('id', $gone)->value('f_active'));
        DB::table('t_product_listings')->where('id', $l->id)->update(['status' => 'INACTIVE']); $h3 = $this->post('/api/amazon-reports', ['files' => [new UploadedFile("$dir/9990001.txt", '9990001.txt', null, null, true)]], ['Accept' => 'application/json'])->json();
        $this->postJson('/api/amazon-reports/load', ['token' => $h3['token'], 'shop' => $shop, 'save' => true])->assertOk(); $this->assertSame(['INACTIVE', 'FBA'], [DB::table('t_product_listings')->where('id', $l->id)->value('status'), DB::table('t_product_listings')->where('id', $l->id)->value('fulfilment')], 'the FBA report alone does not change a listing\'s status');
        $this->actingAs($this->makeUser('VIEWER'))->getJson('/api/amazon-reports')->assertStatus(403);
        array_map('unlink', glob("$dir/*")); rmdir($dir);
    }
}
