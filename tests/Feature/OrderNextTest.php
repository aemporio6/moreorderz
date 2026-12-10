<?php

namespace Tests\Feature;

use App\Services\RecordService;
use App\Services\StockService as Stock;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 15.5: every line on Orders to dispatch says what is NEXT; a line that is not reserved says WHY and has the press that puts it right. */
class OrderNextTest extends TestCase
{
    protected function setUp(): void { parent::setUp(); \App\Services\Choices::set('OWN_SHOP_ROLES', 'OWNER', 1); }

    public function test_a_new_line_is_never_a_dead_end(): void
    {
        $f = fn ($t, $d) => DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $mp = $f('cat_marketplaces', ['fk_id_ent' => 1]);
        $bin = $f('cat_inventory_locations', ['location_name' => 'N-A-01', 'kind' => 'BIN', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1, 'pick_seq' => 1]);
        $shop = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => 'N1', 'iso_branch' => 'N1', 'shop_name' => 'Shop Next', 'f_active' => 1, 'fk_id_main_location' => $bin, 'fulfilment_channel' => 'SELF']);
        $p = $f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'NEXT-01', 'product_name_vendor' => 'Next bowl', 'stock' => 0, 'f_active' => 1, 'e_product_type' => 'pool']);
        Stock::receive(1, [['product' => $p, 'qty' => 5, 'location' => $bin, 'unit_cost' => 2]], 'GRN', 1);
        $va = $this->makeUser('VA'); $today = date('Y-m-d');
        $this->actingAs($va)->postJson('/api/orders', ['branch' => $shop, 'order_no' => 'NX-1', 'd_order' => $today, 'sku' => 'NEXT-01', 'qty' => 2, 'sale_rate' => 9])->assertOk();
        /* a line that came in before its product existed: no product, not reserved */
        $sale = (int) DB::table('t_sales')->where('order_no', 'NX-1')->value('id');
        $stuck = DB::table('t_sales')->where('id', $sale)->first(); $copy = (array) $stuck; unset($copy['id']); $copy['order_no'] = 'NX-2'; $copy['fk_product_id'] = 0; $copy['wh_status'] = null; $copy['sku'] = 'NEXT-01';
        $s2 = (int) DB::table('t_sales')->insertGetId($copy);
        $copy['order_no'] = 'NX-3'; $copy['sku'] = 'NO-SUCH-SKU'; $s3 = (int) DB::table('t_sales')->insertGetId($copy);

        $rows = collect($this->getJson('/api/orders')->assertOk()->json('rows'))->keyBy('order_no');
        $this->assertSame('Put it on a pick list', $rows['NX-1']['next']); $this->assertNull($rows['NX-1']['fix']);
        $this->assertSame('reserve', $rows['NX-2']['fix']); $this->assertStringContainsString('matches no product', $rows['NX-2']['why']);

        $this->postJson("/api/orders/$s2/reserve")->assertOk()->assertJsonPath('wh_status', 'RESERVED');
        $this->assertSame($p, (int) DB::table('t_sales')->where('id', $s2)->value('fk_product_id'), 'linked by its exact SKU');
        $this->assertSame(1, Stock::available($p), '2 + 2 of 5 are reserved');
        $this->postJson("/api/orders/$s3/reserve")->assertStatus(422)->assertJsonPath('message', 'No product has the SKU NO-SUCH-SKU. Add the product (or correct the SKU on the order), then press again.');
        $this->assertSame(0, (int) DB::table('t_sales')->where('id', $s3)->value('fk_product_id'));
        /* 15.10: a name taught once is remembered – the same press now links it */
        DB::table('mo_sku_aliases')->insert(RecordService::fillNotNull('mo_sku_aliases', ['fk_id_ent' => 1, 'fk_id_marketplace' => 0, 'kind' => 'SKU', 'alias_key' => 'no-such-sku', 'fk_id_product' => $p]));
        $this->postJson("/api/orders/$s3/reserve")->assertOk(); $this->assertSame($p, (int) DB::table('t_sales')->where('id', $s3)->value('fk_product_id'));
        $this->actingAs($this->makeUser('WAREHOUSE'))->postJson("/api/orders/$s3/reserve")->assertStatus(403);
    }
}
