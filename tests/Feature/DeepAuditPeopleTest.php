<?php

namespace Tests\Feature;

use App\Services\PartnerView;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Deep audit 04-12 (Partners, People, Tasks): a partner's page counts the stock lots he owns; a record is named in words, never "table #id". */
class DeepAuditPeopleTest extends TestCase
{
    public function test_lot_owner_stock_shows_on_his_partner_page_and_records_are_named_in_words(): void
    {
        $this->actingAs($this->owner); $f = fn ($t, $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $acc = $f('t_account', ['fk_id_ent' => 1, 'first_name' => 'Lot', 'sur_name' => 'Owner']);
        $p = $f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'AUD-LOT-1', 'product_name_vendor' => 'Audit lot product', 'f_active' => 1]);
        $f('fin_lots', ['company_id' => 1, 'sku' => 'AUD-LOT-1', 'fk_id_product' => $p, 'fk_id_owner' => $acc, 'qty' => 30, 'qty_left' => 30, 'unit_cost_gbp' => 2, 'received_date' => '2026-11-01', 'source' => 'OPENING', 'lot_status' => 'ACTIVE']);
        $f('fin_lots', ['company_id' => 1, 'sku' => 'AUD-LOT-1', 'fk_id_product' => $p, 'qty' => 10, 'qty_left' => 10, 'unit_cost_gbp' => 2, 'received_date' => '2026-11-01', 'source' => 'OPENING', 'lot_status' => 'ACTIVE']);
        $mine = PartnerView::products(1, $acc);
        $this->assertEqualsWithDelta(0.75, $mine[$p] ?? 0, 0.0001, 'his share of the product = his units left ÷ all units left');
        $this->assertSame(1, PartnerView::summary(1, $acc)['products']);
        $s = $f('t_branches', ['fk_id_ent' => 1, 'f_active' => 1, 'iso_branch' => 'AU8', 'shop_name' => 'Words Shop']);
        $this->assertSame('Shop / seller account · AU8 · Words Shop', RecordService::refText('t_branches', $s));
        $this->assertSame('PO no. 3', RecordService::refText('PO', 3));
        $this->assertSame('Lot Owner', $this->getJson("/api/page/party/$acc")->assertOk()->json('title'));
    }
}
