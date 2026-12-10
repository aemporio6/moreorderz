<?php

namespace Tests\Feature;

use App\Services\BuyingService as Buy;
use App\Services\Context;
use App\Services\Fx;
use App\Services\Ledger;
use App\Services\RecordService;
use App\Services\StockService as Stock;
use App\Services\TaskEngine;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BuyingTest extends TestCase
{
    private int $wh; private int $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->wh = DB::table('cat_inventory_locations')->insertGetId(RecordService::fillNotNull('cat_inventory_locations', ['location_name' => 'Main', 'kind' => 'WAREHOUSE', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1]));
        $this->bank = DB::table('fin_bank_accounts')->insertGetId(['company_id' => 1, 'bank_name' => 'Test Bank', 'account_label' => 'Main GBP', 'currency' => 'GBP', 'is_active' => 1]);
        Fx::set('USD', '2026-08-01', 0.80);          // 1 USD = 0.80 GBP
        Fx::set('USD', '2026-08-20', 0.78);
    }

    private function research(array $x = []): int
    {
        $id = DB::table('src_research')->insertGetId(RecordService::fillNotNull('src_research', $x + ['fk_id_ent' => 1, 'research_code' => 'RES-TST-2608-' . uniqid(), 'title' => 'Silicone dog bowl', 'status' => 'SHORTLIST',
            'target_sell_price' => 20, 'est_unit_cost' => 4, 'est_freight_per_unit' => 1.5, 'est_fee_pct' => 13, 'est_ad_pct' => 5, 'currency' => 'GBP', 'est_monthly_units' => 1000, 'created_by' => $this->owner->id, 'created_at' => now()]));
        foreach ([['Shenzhen Petware', 5.00, 500], ['Ningbo Bowls', 5.40, 300]] as [$n, $price, $moq]) {
            DB::table('src_research_suppliers')->insert(['fk_id_research' => $id, 'supplier_name_text' => $n, 'unit_price' => $price, 'currency' => 'USD', 'moq' => $moq, 'lead_days' => 25]);
        }
        return $id;
    }

    public function test_margin_estimate_matches_the_rule_example(): void
    {
        $this->assertSame(54.5, Buy::margin(20.00, 4.00, 1.50, 13, 5));
        $this->assertNull(Buy::margin(0, 4, 1, 13, 5));
        $this->assertSame(54.5, Buy::refreshMargin($this->research()));
    }

    public function test_go_makes_product_cycle_and_one_rfq_per_candidate_once_only(): void
    {
        $id = $this->research();
        $this->actingAs($this->owner);
        $r = Buy::go($id);
        $this->assertSame('DRAFT-', substr(DB::table('t_product_vendors')->where('id', $r['product'])->value('SKU_VENDOR'), 0, 6));
        $this->assertSame($id, (int) DB::table('t_src_cycles')->where('id', $r['cycle'])->value('fk_id_research'));
        $this->assertCount(2, $r['rfqs']);
        $this->assertSame(2, DB::table('t_src_suppliers')->count(), 'new supplier names became suppliers');
        $this->assertSame('GO', DB::table('src_research')->where('id', $id)->value('status'));
        try { Buy::go($id); $this->fail('second GO'); } catch (\RuntimeException $e) { $this->assertStringContainsString('already started a cycle', $e->getMessage()); }
        $this->expectExceptionMessage('status cannot change');
        Buy::researchStatus($id, 'PARKED', 'changed my mind');
    }

    public function test_go_needs_a_reason_when_margin_is_low_and_a_senior_role(): void
    {
        $low = $this->research(['target_sell_price' => 8]);          // margin (8-4-1.5-1.44)/8 = 13.25 %
        $this->actingAs($this->owner);
        try { Buy::go($low); $this->fail('low margin GO without reason'); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('under the minimum (25 %)', $e->getMessage()); }
        $this->assertSame(0, DB::table('t_src_cycles')->count(), 'nothing half-made');
        Buy::go($low, ['reason' => 'Bundle item, drives other sales']);
        $va = $this->makeUser('VA'); $this->actingAs($va); Context::set(1, $va->id);
        $this->expectExceptionMessage('GO needs a Manager, Partner or Owner');
        Buy::go($this->research());
    }

    /** R-B_SOURCING-70 the rule example: research GO with an estimate, the product sells in September → the research shows the estimate and the real September margin side by side. */
    public function test_r70_research_shows_the_real_margin_next_to_the_estimate(): void
    {
        $id = $this->research(); $f = fn ($t, $d) => DB::table($t)->insertGetId(\App\Services\RecordService::fillNotNull($t, $d));
        $pid = $f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'RES-70', 'product_name_vendor' => 'Lamp', 'f_active' => 1]);
        DB::table('src_research')->where('id', $id)->update(['fk_id_product' => $pid, 'est_margin_pct' => 54.5, 'status' => 'GO']);
        $sale = $f('t_sales', ['fk_id_ent' => 1, 'fk_product_id' => $pid, 'order_no' => 'R70', 'd_order' => '2026-09-10', 'sku' => 'RES-70', 'qty' => 2, 'sale_rate' => 10, 'total_amount' => 20, 'total_amount_gbp' => 20, 'status' => 'Confirmed', 'sale_source' => 'active']);
        $lot = $f('fin_lots', ['company_id' => 1, 'sku' => 'RES-70', 'source' => 'GRN', 'received_date' => '2026-08-20', 'qty' => 10, 'qty_left' => 8, 'unit_cost_gbp' => 4.5, 'fk_id_product' => $pid, 'lot_code' => 'L-R70']);
        DB::table('fin_lot_consumption')->insert(\App\Services\RecordService::fillNotNull('fin_lot_consumption', ['fk_id_sale' => $sale, 'lot_id' => $lot, 'qty' => 2, 'unit_cost_gbp' => 4.5]));
        $o = $this->actingAs($this->owner)->getJson("/api/research/$id")->assertOk()->json('outcome');
        $this->assertSame([54.5, 4.5], [$o['estimate'], $o['landed_unit']]); $this->assertSame(['2026-09', 2, 20, 55, 0.5], [$o['months'][0]['month'], $o['months'][0]['units'], $o['months'][0]['sales'], $o['months'][0]['real'], $o['months'][0]['diff']]);
    }

    public function test_no_go_needs_a_reason_and_stale_research_gets_a_task_that_closes_on_a_move(): void
    {
        $id = $this->research();
        DB::table('src_research')->where('id', $id)->update(['created_at' => now()->subDays(20)]);
        $this->assertSame(1, Buy::staleResearch(1)['opened']);
        $this->assertTrue(TaskEngine::isOpen('RES_STALE', [$id]));
        try { Buy::researchStatus($id, 'NO_GO'); $this->fail('no reason'); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('reason', $e->getMessage()); }
        Buy::researchStatus($id, 'PARKED', 'Season is over');
        $this->assertFalse(TaskEngine::isOpen('RES_STALE', [$id]));
    }

    /** The whole road: idea → GO → quote → PO → deposit → shipment → goods on the shelf → balance paid → landed cost. Money checked at every stop. */
    public function test_idea_to_stock_on_the_shelf_with_the_ledger_balanced_all_the_way(): void
    {
        $this->actingAs($this->owner);
        $go = Buy::go($this->research());
        Buy::acceptRfq($go['rfqs'][0]);
        $po = Buy::createPo(['rfq' => $go['rfqs'][0], 'qty' => 1000, 'date' => '2026-08-01']);
        $this->assertSame(5000.00, (float) DB::table('t_src_po')->where('id', $po)->value('po_total'));          // 1,000 × 5.00 USD
        try { Buy::pay(['term' => 0, 'amount' => 1, 'bank' => $this->bank]); $this->fail(); } catch (\RuntimeException $e) { $this->assertStringContainsString('term not found', $e->getMessage()); }

        $c = Buy::confirmPo($po);
        $this->assertSame(0.80, $c['fx_rate']);
        $terms = DB::table('t_src_payment_terms')->where('fk_id_po', $po)->orderBy('term_no')->get();
        $this->assertSame([1500.0, 3500.0], [(float) $terms[0]->planned_amount, (float) $terms[1]->planned_amount]);    // 30 / 70
        $this->assertTrue(TaskEngine::isOpen('SRC_PAY_DUE', \App\Services\CycleAlerts::key('SRC_PAY_DUE', (int) $terms[0]->id)), 'deposit is due at once');
        try { Buy::confirmPo($po); $this->fail('confirmed twice'); } catch (\RuntimeException $e) { $this->assertStringContainsString('only a draft', $e->getMessage()); }

        // deposit 1,500 USD on 1 Aug at 0.80 = 1,200.00 GBP
        try { Buy::pay(['term' => $terms[0]->id, 'amount' => 1600, 'date' => '2026-08-01', 'bank' => $this->bank]); $this->fail('overpaid'); } catch (\RuntimeException $e) { $this->assertStringContainsString('more than the 1,500.00 still open', $e->getMessage()); }
        Buy::pay(['term' => $terms[0]->id, 'amount' => 1500, 'date' => '2026-08-01', 'bank' => $this->bank]);
        $sup = (int) DB::table('t_src_po')->where('id', $po)->value('fk_id_supplier');
        $this->assertSame(1200.00, Ledger::balance(1, '1300', 'PARTY', $sup));
        $this->assertSame(-1200.00, Ledger::balance(1, '1000', 'BANK', $this->bank));
        $this->assertFalse(TaskEngine::isOpen('SRC_PAY_DUE', \App\Services\CycleAlerts::key('SRC_PAY_DUE', (int) $terms[0]->id)), 'paid term closes its task');

        $ship = Buy::createShipment(['po' => $po, 'eta' => '2026-08-18']);
        $cs = Buy::cycle((int) DB::table('t_src_po')->where('id', $po)->value('fk_id_cycle'))['shipments'][0];
        $this->assertSame(['—', '—'], [$cs->customs, $cs->grn], 'R-B_SOURCING-29 chips on the cycle: no customs yet, not shipped');
        try { Buy::createShipment(['po' => $po, 'eta' => '2026-08-19']); $this->fail('shipped twice'); } catch (\RuntimeException $e) { $this->assertStringContainsString('already on a shipment', $e->getMessage()); }
        $line = (int) DB::table('t_src_po_lines')->where('fk_id_po', $po)->value('id');

        // 990 arrive, 10 of them damaged, 10 missing
        // the line carries its own place (the putaway suggestion); it wins over the place of the GRN head
        $other = DB::table('cat_inventory_locations')->insertGetId(\App\Services\RecordService::fillNotNull('cat_inventory_locations', ['location_name' => 'OTHER-BIN', 'kind' => 'BIN', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1]));
        try { Buy::createGrn(['shipment' => $ship, 'location' => $other, 'date' => '2026-08-20', 'lines' => [['po_line' => $line, 'received' => 990, 'damaged' => 10, 'location' => 999999]]]); $this->fail('bad place'); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('not an active location', $e->getMessage()); }
        $grn = Buy::createGrn(['shipment' => $ship, 'location' => $other, 'date' => '2026-08-20', 'lines' => [['po_line' => $line, 'received' => 990, 'damaged' => 10, 'location' => $this->wh]]]);
        $this->assertSame(0, Stock::balance($go['product']), 'a draft GRN moves no stock');
        $res = Buy::postGrn($grn);
        $this->assertSame(3960.00, $res['value']);                      // 990 × 5.00 × 0.80 (the PO rate, provisional)
        $this->assertSame(980, Stock::balance($go['product'], $this->wh));
        $this->assertSame(980, Stock::available($go['product']));
        $this->assertSame(990, Stock::balance($go['product']));
        $this->assertSame(1200.00, $res['advance_used']);
        $this->assertSame(0.00, Ledger::balance(1, '1300', 'PARTY', $sup), 'the deposit is used against the goods');
        $this->assertSame(-2760.00, Ledger::balance(1, '2000', 'PARTY', $sup), 'still owed for the goods: 3,960 − 1,200');
        $this->assertTrue(TaskEngine::isOpen('SRC_GRN_SHORT', \App\Services\CycleAlerts::key('SRC_GRN_SHORT', (int) $grn)));
        $this->assertSame(1, (int) DB::table('t_product_vendors')->where('id', $go['product'])->value('f_active'), 'the draft product is live once it has stock');
        $this->assertSame('RECEIVED', DB::table('t_src_po')->where('id', $po)->value('status'), '990 received + 10 missing = 1,000 ordered: every unit is accounted for; the 10 missing live on in the claim task');
        $this->assertEquals([20, '10 missing – supplier claim. 10 damaged – supplier / forwarder claim.'], [(float) DB::table('t_src_grn')->where('id', $grn)->value('claim_units'), DB::table('t_src_grn')->where('id', $grn)->value('claim_reason')], 'R-F_SETUP-20: the claim is drafted with the qty filled');
        try { Buy::postGrn($grn); $this->fail('posted twice'); } catch (\RuntimeException $e) { $this->assertStringContainsString('already posted', $e->getMessage()); }
        $this->assertSame(990, Stock::balance($go['product']), 'stock is never received twice');

        // balance 3,500 USD on 20 Aug at 0.78 = 2,730.00 GBP
        Buy::pay(['term' => $terms[1]->id, 'amount' => 3500, 'date' => '2026-08-20', 'bank' => $this->bank]);
        $this->assertSame(1, (int) DB::table('t_src_po')->where('id', $po)->value('f_paid_in_full'));
        $this->assertSame(-3930.00, Ledger::balance(1, '1000', 'BANK', $this->bank));

        // landed cost (R-B_SOURCING-44, ABSORB): value 1,000 × 5.00 × 0.80 = 4,000 + freight 495 (by quantity) + duty 198 (by value) = 4,693, carried by the 980 accepted units → 4.7888;
        // the 10 damaged units move to a lot of their own at no cost; the 10 missing units' value (40.00) is owed to the supplier (2000), the costs come off 1210
        $sup0 = Ledger::balance(1, '2000', 'PARTY', $sup);
        $lc = Buy::landedCost($po, ['freight' => 495, 'duty' => 198, 'final' => true]);
        $this->assertSame(4.7888, $lc['unit_cost']);
        $this->assertSame(733.02, $lc['to_stock']);      // 980 × 0.7888 − 10 damaged × 4.00
        $this->assertSame(-40.00, round(Ledger::balance(1, '2000', 'PARTY', $sup) - $sup0, 2));
        $lot = DB::table('fin_lots')->where('po_id', $po)->where('source', 'GRN')->first();
        $this->assertSame(['FINAL', 4.7888, 980], [$lot->landed_status, (float) $lot->unit_cost_gbp, (int) $lot->qty]);
        $this->assertStringContainsString('= 4,693.00 ÷ 980 accepted (carry 20 damaged / missing) = 4.7888', $lot->cost_formula);
        $this->assertSame([10, 0.0], [(int) DB::table('fin_lots')->where('po_id', $po)->where('source', 'DAMAGED')->value('qty'), (float) DB::table('fin_lots')->where('po_id', $po)->where('source', 'DAMAGED')->value('unit_cost_gbp')]);
        $this->assertFalse(TaskEngine::isOpen('SRC_LOT_NO_COST', \App\Services\CycleAlerts::key('SRC_LOT_NO_COST', (int) $lot->id)));
        $this->assertSame(4693.02, Stock::value(1));                    // 980 × 4.7888
        $this->assertSame(Stock::value(1), Ledger::balance(1, '1200'), 'stock value = stock account, to the penny');
        $this->assertTrue(Ledger::trialBalance(1)['balanced']);
        // R-B_SOURCING-60 (v1.7): a run after FINAL is a later version – FINAL by itself here (received, Balanced, rates present); the books stay equal
        $v2 = Buy::landedCost($po, ['freight' => 1]); $this->assertSame(['FINAL', true, 2], [$v2['status'], $v2['applied'], $v2['version']]);
        $this->assertSame(Stock::value(1), Ledger::balance(1, '1200'), 'still to the penny after v2'); $this->assertTrue(Ledger::trialBalance(1)['balanced']);

        $w = Buy::cycle($go['cycle']);
        $this->assertSame(['done', 'done', 'done', 'done', 'done', 'done'], array_column($w['steps'], 'state'));
        $this->assertTrue(TaskEngine::isOpen('SRC_GRN_SHORT', \App\Services\CycleAlerts::key('SRC_GRN_SHORT', (int) $grn)), 'the claim for the 10 missing and 10 damaged units is still open');
        $this->assertSame('Silicone dog bowl', $w['research']->title);
        $d = Buy::dashboard(1);
        $this->assertSame([0, 0, 0], [$d['po_draft'], $d['in_transit'], $d['grn_to_post']]);
    }

    public function test_landed_cost_after_some_units_are_sold_corrects_the_cost_of_sale(): void
    {
        $this->actingAs($this->owner);
        $go = Buy::go($this->research());
        Buy::acceptRfq($go['rfqs'][0]);
        $po = Buy::createPo(['rfq' => $go['rfqs'][0], 'qty' => 100, 'date' => '2026-08-01']);
        Buy::confirmPo($po);
        $ship = Buy::createShipment(['po' => $po, 'eta' => '2026-08-18']);
        Buy::postGrn(Buy::createGrn(['shipment' => $ship, 'location' => $this->wh, 'date' => '2026-08-20']));
        Stock::consumeForSale(1, 801, $go['product'], 40, $this->wh, null, ['date' => '2026-08-25']);          // 40 sold at provisional 4.00
        $this->assertSame(160.00, Ledger::balance(1, '5000'));
        $lc = Buy::landedCost($po, ['freight' => 50, 'final' => true]);                                         // +0.50 per unit
        $this->assertSame([30.00, 20.00], [$lc['to_stock'], $lc['to_cost_of_sale']]);
        $this->assertSame(180.00, Ledger::balance(1, '5000'), 'cost of the 40 sold units is corrected: 40 × 4.50');
        $this->assertSame(4.5, (float) DB::table('fin_lot_consumption')->where('fk_id_sale', 801)->value('unit_cost_gbp'));
        $this->assertSame(Stock::value(1), Ledger::balance(1, '1200'));
        $this->assertSame(270.00, Stock::value(1));
    }

    public function test_missing_exchange_rate_stops_the_po_with_a_clear_message(): void
    {
        $this->actingAs($this->owner);
        $p = DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'X1', 'product_name_vendor' => 'X', 'stock' => 0, 'f_active' => 1]));
        $s = DB::table('t_src_suppliers')->insertGetId(['fk_id_ent' => 1, 'supplier_name' => 'Euro Supplier', 'f_active' => 1, 'created_at' => now()]);
        $po = Buy::createPo(['supplier' => $s, 'currency' => 'EUR', 'date' => '2026-08-01', 'lines' => [['product' => $p, 'qty' => 10, 'unit_price' => 2]]]);
        $this->expectExceptionMessage('No exchange rate for EUR on or before 2026-08-01');
        Buy::confirmPo($po);
    }

    /** R-H-21 / R-H-60: receiving a wrong item and a mixed carton – the wrong SKU gets its own line (expected 0, flagged, SRC_QTY_MISMATCH); the PO line is counted as usual. */
    public function test_receiving_wrong_item_and_mixed_carton(): void
    {
        $this->actingAs($this->owner);
        $go = Buy::go($this->research());
        Buy::acceptRfq($go['rfqs'][0]);
        $po = Buy::createPo(['rfq' => $go['rfqs'][0], 'qty' => 100, 'date' => '2026-08-01']);
        Buy::confirmPo($po);
        $ship = Buy::createShipment(['po' => $po, 'eta' => '2026-08-18']);
        $line = (int) DB::table('t_src_po_lines')->where('fk_id_po', $po)->value('id');
        $wrong = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'WRONG-1', 'product_name_vendor' => 'Not ordered', 'stock' => 0, 'f_active' => 1, 'e_product_type' => 'pool']));
        try { Buy::createGrn(['shipment' => $ship, 'location' => $this->wh, 'lines' => [['product' => $wrong, 'received' => 0]]]); $this->fail('no qty'); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('enter how many arrived', $e->getMessage()); }
        $this->getJson('/api/receive/product?code=WRONG-1')->assertOk()->assertJsonPath('product.id', $wrong);
        $this->getJson('/api/receive/product?code=NOPE')->assertStatus(404)->assertJsonPath('message', 'No product has the code NOPE – search it by name and print its label (unlabelled carton).');
        $this->assertContains($ship, array_column($this->getJson('/api/receive/open')->assertOk()->json('rows'), 'id'), 'the phone lists the shipment to receive');
        $grn = $this->postJson('/api/grn', ['shipment' => $ship, 'location' => $this->wh, 'date' => '2026-08-20', 'lines' => [['po_line' => $line, 'received' => 100], ['product' => $wrong, 'received' => 3]]])->assertOk()->json('id');      /* one mixed carton through the phone API */
        $rows = DB::table('t_src_grn_lines')->where('fk_id_grn', $grn)->orderBy('id')->get();
        $this->assertSame([[100.0, 100.0, null], [0.0, 3.0, 'Wrong item – not on the PO']], $rows->map(fn ($r) => [(float) $r->expected_qty, (float) $r->received_qty, $r->notes])->all());
        $this->assertTrue(TaskEngine::isOpen('SRC_QTY_MISMATCH', ['GRN' . $grn]));
        $this->assertSame(103, (int) DB::table('t_src_grn')->where('id', $grn)->value('units_received'));
        Buy::postGrn($grn);
        $this->assertSame([100, 3], [Stock::balance($go['product']), Stock::balance($wrong)], 'both are on the books; the wrong item has no PO price yet (SRC_LOT_NO_COST)');
        $this->assertSame('RECEIVED', DB::table('t_src_po')->where('id', $po)->value('status'), 'the PO is complete – the wrong item does not count against it');
    }

    /** R-B_SOURCING-27 rule example: template "30/70" (30 % at PO, 70 % 7 days before ship), PO total 5,000, ship date 30/11 → 1,500.00 due PO date, 3,500.00 due 23/11; line change re-plans unpaid terms. */
    public function test_payment_schedule_from_a_template(): void
    {
        $this->actingAs($this->owner);
        $tpl = DB::table('cat_payment_terms')->insertGetId(['fk_id_ent' => 1, 'term_short' => '30/70', 'term_descr' => '30 % at PO, 70 % 7 days before ship', 'f_active' => 1, 'created_at' => now()]);
        DB::table('cat_payment_term_lines')->insert([['fk_id_payment_term' => $tpl, 'term_no' => 1, 'milestone' => 'DEPOSIT', 'pct' => 30, 'due_rule' => 'ON_PO_CONFIRM', 'due_days' => 0], ['fk_id_payment_term' => $tpl, 'term_no' => 2, 'milestone' => 'BALANCE', 'pct' => 70, 'due_rule' => 'BEFORE_SHIPMENT', 'due_days' => 7]]);
        $go = Buy::go($this->research()); Buy::acceptRfq($go['rfqs'][0]);
        $po = Buy::createPo(['rfq' => $go['rfqs'][0], 'qty' => 100, 'date' => '2026-08-01']);
        DB::table('t_src_po_lines')->where('fk_id_po', $po)->update(['unit_price' => 50, 'line_total' => 5000]);
        DB::table('t_src_po')->where('id', $po)->update(['po_total' => 5000, 'fk_id_payment_term' => $tpl, 'required_ship_date' => '2026-11-30']);
        Buy::confirmPo($po);
        $terms = DB::table('t_src_payment_terms')->where('fk_id_po', $po)->orderBy('term_no')->get();
        $this->assertSame([[1500.0, '2026-08-01', 'ON_PO_CONFIRM'], [3500.0, '2026-11-23', 'BEFORE_SHIPMENT']], $terms->map(fn ($t) => [(float) $t->planned_amount, $t->due_date, $t->due_rule])->all());
        DB::table('t_src_payment_terms')->where('id', $terms[0]->id)->update(['paid_amount' => 1500, 'remaining_amount' => 0, 'status' => 'PAID']);
        DB::table('t_src_po_lines')->where('fk_id_po', $po)->update(['line_total' => 5100]);
        \App\Services\PoLines::total($po);
        $this->assertSame([1500.0, 3600.0], DB::table('t_src_payment_terms')->where('fk_id_po', $po)->orderBy('term_no')->pluck('planned_amount')->map(fn ($x) => (float) $x)->all(), 'the paid term keeps its amount; the last unpaid term takes the rest – the schedule adds up');
        $this->assertSame(0.0, Buy::recomputeTerms($po));
    }
    /** R-FIN-61 the Finance schedule is a view of the PO terms: base at the PO rate, remaining = amount − paid, task flag, owed per supplier. */
    public function test_finance_supplier_schedule_is_a_view_of_the_terms(): void
    {
        $this->actingAs($this->owner);
        $go = Buy::go($this->research()); Buy::acceptRfq($go['rfqs'][0]);
        $po = Buy::createPo(['rfq' => $go['rfqs'][0], 'qty' => 1000, 'date' => '2026-08-01']);
        Buy::confirmPo($po);
        $before = DB::table('t_src_payment_terms')->count();
        $v = $this->getJson('/api/supplier-schedule')->assertOk()->json();
        $mine = array_values(array_filter($v['rows'], fn ($r) => $r['po'] === $po));
        $this->assertSame([[1200.0, 0.0, 1200.0, true], [2800.0, 0.0, 2800.0, true]], array_map(fn ($r) => [(float) $r['amount'], (float) $r['paid'], (float) $r['remaining'], $r['task_open']], $mine), '1,500 / 3,500 USD at 0.80');
        $this->assertSame([1500.0, true], [(float) $mine[0]['remaining_cur'], str_starts_with((string) $mine[0]['next'], 'Pay it')], '15.6: an open line says what is next and carries what is left in its own currency for the Pay it form');
        $t = DB::table('t_src_payment_terms')->where('fk_id_po', $po)->orderBy('term_no')->first();
        Buy::pay(['term' => $t->id, 'amount' => 500, 'date' => '2026-08-01', 'bank' => $this->bank]);
        $r = collect(\App\Services\SupplierSchedule::view(1, ['status' => 'ALL'])['rows'])->firstWhere('id', (int) $t->id);
        $this->assertSame([1200.0, 400.0, 800.0], [(float) $r['amount'], (float) $r['paid'], (float) $r['remaining']], 'part paid: the line stays with its remaining');
        $owe = collect(\App\Services\SupplierSchedule::view(1)['owe'])->firstWhere('supplier_id', (int) DB::table('t_src_po')->where('id', $po)->value('fk_id_supplier'));
        $this->assertSame(3600.0, (float) $owe['owed']);
        $this->assertSame($before, DB::table('t_src_payment_terms')->count(), 'a view – nothing copied');
        // live 10-12: an old PO whose currency has no rate that far back never breaks the whole schedule
        DB::table('t_src_po')->where('id', $po)->update(['exchange_rate' => null, 'po_date' => '1999-01-01']);
        $old = collect($this->getJson('/api/supplier-schedule?status=ALL')->assertOk()->json('rows'))->firstWhere('po', $po);
        $this->assertNotNull($old); $this->assertStringContainsString('rate', (string) $old['rate_note']);
    }
}
