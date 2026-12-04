<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 04-12 21:28: what comes from the screen is matched to its order – a tracking number → that order's shipment, an order number → that order. */
class CaptureOrderTest extends TestCase
{
    public function test_a_tracking_or_order_number_proposes_that_sale_order(): void
    {
        $this->actingAs($this->owner);
        $shop = (int) DB::table('t_branches')->insertGetId(RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_no' => '94', 'shop_name' => 'Cap shop', 'iso_branch' => 'CS94', 'f_active' => 1, 'fk_id_marketplace' => 1]));
        $so = (int) DB::table('t_sales')->insertGetId(RecordService::fillNotNull('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'fk_id_marketplace' => 1, 'order_no' => '26-14411-90876', 'sku' => 'TB-BLK', 'sale_source' => 'active', 'status' => 'Confirmed', 'd_order' => date('Y-m-d'), 'qty' => 1, 'total_amount' => 9, 'tracking_no' => '1Z999AA10123456784']));
        $x = $this->postJson('/api/capture', ['text' => "Royal Mail says: parcel 1Z999AA10123456784 delivered to the buyer"])->assertOk()->json('items.0');
        $props = collect($x['proposals'] ?? DB::table('mo_intake')->where('id', $x['id'])->value('proposals_json') ? json_decode((string) DB::table('mo_intake')->where('id', $x['id'])->value('proposals_json'), true) : []);
        $p = $props->firstWhere('entity_id', $so);
        $this->assertNotNull($p, 'the order with this tracking number is proposed: ' . json_encode($props));
        $this->assertStringContainsString('26-14411-90876', $p['title']); $this->assertStringContainsString('tracking number', $p['why']); $this->assertSame('Shipping proof', $p['category']);
        $y = $this->postJson('/api/capture', ['text' => "Buyer asks about order 26-14411-90876 – brush arrived broken"])->assertOk()->json('items.0');
        $q = collect(json_decode((string) DB::table('mo_intake')->where('id', $y['id'])->value('proposals_json'), true))->firstWhere('entity_id', $so);
        $this->assertSame('the order number is in it', $q['why'] ?? null);
        $done = $this->postJson("/api/capture/{$y['id']}/place", ['action' => 'attach', 'entity' => $q['entity'], 'entity_id' => $so])->assertOk()->json();
        $this->assertTrue(DB::table('sys_document_links')->where(['entity' => $q['entity'], 'entity_id' => $so])->exists(), 'put on the order');
    }

    public function test_the_amount_and_the_goods_words_point_to_the_po_and_the_product(): void
    {
        $this->actingAs($this->owner);
        $sup = (int) DB::table('t_src_suppliers')->insertGetId(RecordService::fillNotNull('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_name' => 'Hub Wares', 'f_active' => 1]));
        $po = (int) DB::table('t_src_po')->insertGetId(RecordService::fillNotNull('t_src_po', ['fk_id_ent' => 1, 'po_number' => 'PO-AMT-9', 'fk_id_supplier' => $sup, 'status' => 'CONFIRMED', 'po_date' => date('Y-m-d'), 'po_total' => 3187.40, 'f_active' => 1]));
        $pv = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'TB-ROUND-9', 'product_name_vendor' => 'Bamboo toilet brush round', 'f_active' => 1]));
        $x = $this->postJson('/api/capture', ['text' => "Bank transfer done, total 3,187.40 USD – thanks"])->assertOk()->json('items.0');
        $props = collect(json_decode((string) DB::table('mo_intake')->where('id', $x['id'])->value('proposals_json'), true));
        $this->assertNotNull($props->first(fn ($p) => ($p['entity_id'] ?? 0) === $po), 'the amount is this PO\'s total: ' . json_encode($props));
        $y = $this->postJson('/api/capture', ['text' => "Customer photo: the bamboo toilet brush arrived broken"])->assertOk()->json('items.0');
        $q = collect(json_decode((string) DB::table('mo_intake')->where('id', $y['id'])->value('proposals_json'), true))->first(fn ($p) => ($p['entity_id'] ?? 0) === $pv);
        $this->assertNotNull($q, 'the goods named in words find the product');
        $this->assertStringContainsString('toilet', $q['why']);
    }
}
