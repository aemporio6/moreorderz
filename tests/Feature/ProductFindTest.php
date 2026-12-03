<?php

namespace Tests\Feature;

use App\Services\ProductsList;
use App\Services\RecordService;
use App\Services\Registry;
use App\Services\SearchIndex;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 03-12: a product is found by its ASIN, FNSKU or marketplace SKU wherever a product is chosen, and the dropdown shows the ASIN. */
class ProductFindTest extends TestCase
{
    public function test_dropdown_search_and_lists_find_a_product_by_what_the_marketplace_calls_it(): void
    {
        $this->actingAs($this->owner);
        $p = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'PF-OUR-1', 'product_name_vendor' => 'Find me brush', 'ean' => '5060000000035', 'f_active' => 1, 'row_state' => 'ACTIVE']));
        DB::table('t_product_vendors')->insert(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'PF-OTHER', 'product_name_vendor' => 'Another thing', 'f_active' => 1, 'row_state' => 'ACTIVE']));
        DB::table('t_product_listings')->insert(RecordService::fillNotNull('t_product_listings', ['fk_id_ent' => 1, 'fk_id_product' => $p, 'fk_id_branch' => 1, 'fk_id_marketplace' => 1, 'asin' => 'B0PFIND001', 'fnsku' => 'X00PF0001', 'marketplace_sku' => 'MKT - Find - 1pcs', 'status' => 'ACTIVE', 'f_active' => 1]));
        $f = ['source' => 'table:t_product_vendors', 'options_full' => null];
        foreach (['B0PFIND001', 'B0PFIND', 'X00PF0001', 'MKT - Find', '5060000000035', 'PF-OUR'] as $q) { $o = Registry::options($f, 1, $q, 20); $this->assertSame([(string) $p], array_column($o, 0), "found by $q"); }
        $this->assertStringContainsString('PF-OUR-1 · Find me brush · B0PFIND001', Registry::options($f, 1, 'PF-OUR', 5)[0][1], 'the ASIN shows beside the SKU');
        $this->assertSame([], Registry::options($f, 1, 'B0NOTHERE', 5));
        $this->assertSame(['PF-OUR-1'], array_column(\App\Services\SalesImport::skuSearch('B0PFIND001'), 'sku'));
        $this->assertContains($p, array_map(fn ($r) => (int) $r['id'], \App\Services\StockService::onHand(1, 'X00PF0001')));
        SearchIndex::put((string) RecordService::formOfTable('t_product_vendors'), 't_product_vendors', $p, 1);
        foreach (['B0PFIND001', 'X00PF0001'] as $q) $this->assertNotEmpty(array_filter(SearchIndex::find($q, 1), fn ($r) => str_contains($r['title'], 'PF-OUR-1') || str_contains($r['url'], "/$p")), "the search finds it by $q");
    }
}
