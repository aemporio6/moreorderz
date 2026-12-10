<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 15.3: a shipment, a supplier payment and a sourcing cycle open on the same side panel the PO has – steps, NEXT with its buttons, what is open with the press that fixes it. Reads only. */
class PaperPanelTest extends TestCase
{
    public function test_each_buying_paper_has_its_panel(): void
    {
        $this->actingAs($this->owner);
        $sup = DB::table('t_src_suppliers')->insertGetId(['fk_id_ent' => 1, 'supplier_name' => 'Zz Paper Supplier']);
        $cy = DB::table('t_src_cycles')->insertGetId(RecordService::fillNotNull('t_src_cycles', ['fk_id_ent' => 1, 'cycle_code' => 'CYC-ZZPP', 'product_name' => 'Zz Lamp', 'target_qty' => 200, 'status' => 'OPEN', 'f_active' => 1, 'created_at' => now()]));
        $po = DB::table('t_src_po')->insertGetId(['fk_id_ent' => 1, 'po_number' => 'PO-ZZPP', 'po_date' => '2026-11-03', 'fk_id_supplier' => $sup, 'fk_id_cycle' => $cy, 'po_total' => 1000, 'status' => 'CONFIRMED', 'f_active' => 1]);
        DB::table('t_src_po_lines')->insert(['fk_id_ent' => 1, 'fk_id_po' => $po, 'sku' => 'ZZ-LAMP', 'qty_ordered' => 200, 'unit_price' => 5, 'line_total' => 1000, 'f_active' => 1]);
        $ship = DB::table('t_src_shipments')->insertGetId(RecordService::fillNotNull('t_src_shipments', ['fk_id_ent' => 1, 'shipment_code' => 'SHP-ZZPP', 'fk_id_po' => $po, 'fk_id_supplier' => $sup, 'planned_qty' => 200, 'planned_cartons' => 10, 'etd' => '2026-11-10', 'eta' => '2026-11-20', 'status' => 'IN_TRANSIT', 'f_active' => 1, 'created_at' => now()]));
        DB::table('fin_bank_transactions')->insert(RecordService::fillNotNull('fin_bank_transactions', ['company_id' => 1, 'txn_date' => '2026-11-06', 'amount' => -1, 'description' => 'Zz statement line', 'match_status' => 'UNMATCHED']));      /* the bank statement of November is in */
        $pay = DB::table('t_src_payments')->insertGetId(RecordService::fillNotNull('t_src_payments', ['fk_id_ent' => 1, 'fk_id_po' => $po, 'fk_id_supplier' => $sup, 'payment_code' => 'PAY-ZZPP', 'payment_type' => 'Deposit', 'payment_amount' => 300, 'payment_date' => '2026-11-04', 'status' => 'PAID', 'f_active' => 1, 'created_at' => now()]));
        $before = [DB::table('t_src_shipments')->where('id', $ship)->first(), DB::table('t_src_payments')->where('id', $pay)->first(), DB::table('t_src_cycles')->where('id', $cy)->first()];

        $s = $this->getJson("/api/paper/t_src_shipments/$ship/panel")->assertOk()->json();
        $this->assertSame('SHP-ZZPP', $s['no']); $this->assertSame(['Booked', 'Left', 'Arrived', 'Received', 'In stock'], array_column($s['steps'], 0));
        $this->assertTrue($s['steps'][1][1]); $this->assertFalse($s['steps'][2][1]); $this->assertStringContainsString('late', $s['steps'][2][2]);
        $open = implode(' | ', array_column($s['open'], 1));
        $this->assertStringContainsString('No forwarder', $open); $this->assertStringContainsString('has not arrived', $open);
        $this->assertSame("#/edit/t_src_shipments/$ship?focus=fk_id_forwarder", collect($s['open'])->firstWhere(0, 'fw')[2][1], 'the press that fixes it opens the box itself');
        $this->assertSame('PO-ZZPP', $s['sections'][0]['rows'][0]['no']); $this->assertSame(['t_src_po', $po], $s['sections'][0]['rows'][0]['_panel']);
        $this->assertNotEmpty($s['next']); $this->assertNotEmpty($s['actions']);

        $p = $this->getJson("/api/paper/t_src_payments/$pay/panel")->assertOk()->json();
        $this->assertSame('PAY-ZZPP', $p['no']); $this->assertSame(['Entered', 'Approved', 'Paid', 'On the bank'], array_column($p['steps'], 0)); $this->assertTrue($p['steps'][2][1]);
        $this->assertStringContainsString('700.00 still to pay', $p['sections'][0]['note']);
        $this->assertSame('Match it on the bank', $p['actions'][0][0], 'paid through the bank but not matched to a bank line yet');
        $this->assertContains("#/panel/t_src_po/$po", array_column($p['actions'], 1));
        $this->assertStringContainsString('no bank / transfer reference', implode(' | ', array_column($p['open'], 1)));

        $c = $this->getJson("/api/paper/t_src_cycles/$cy/panel")->assertOk()->json();
        $this->assertSame('CYC-ZZPP', $c['no']); $this->assertCount(12, $c['steps']);
        $titles = array_column($c['sections'], 'title'); $this->assertSame(['Products', 'Purchase orders', 'Shipments', 'Payments'], $titles);
        $this->assertSame('PO-ZZPP', $c['sections'][1]['rows'][0]['no']); $this->assertSame('SHP-ZZPP', $c['sections'][2]['rows'][0]['code']);
        $this->assertStringContainsString('No Drive folder', implode(' | ', array_column($c['open'], 1)));
        $this->assertSame('Open the whole cycle', end($c['actions'])[0]);

        /* 15.4 a receipt: counted, not posted → "Post it"; the shipment now points to its receipt */
        $grn = DB::table('t_src_grn')->insertGetId(RecordService::fillNotNull('t_src_grn', ['fk_id_ent' => 1, 'grn_code' => 'GRN-ZZPP', 'fk_id_cycle' => $cy, 'fk_id_shipment' => $ship, 'grn_date' => '2026-11-21', 'expected_units' => 200, 'units_received' => 190, 'damaged_units' => 4, 'missing_units' => 10, 'posting_status' => 'DRAFT', 'f_active' => 1, 'created_at' => now()]));
        $g = $this->getJson("/api/paper/t_src_grn/$grn/panel")->assertOk()->json();
        $this->assertSame('GRN-ZZPP', $g['no']); $this->assertSame(['Arrived', 'Counted', 'In stock', 'Cost set', 'Claim'], array_column($g['steps'], 0)); $this->assertFalse($g['steps'][2][1]);
        $this->assertStringContainsString('Post it', $g['next']); $this->assertStringContainsString('not posted', implode(' | ', array_column($g['open'], 1))); $this->assertStringContainsString('nothing claimed', implode(' | ', array_column($g['open'], 1)));
        $this->assertTrue(collect($g['checks'])->firstWhere('label', 'Expected = received + missing (units)')['ok']);
        $s2 = $this->getJson("/api/paper/t_src_shipments/$ship/panel")->json(); $this->assertSame("#/panel/t_src_grn/$grn", $s2['actions'][0][1]);
        $l = $this->getJson('/api/list/t_src_grn')->assertOk()->json(); $this->assertSame('pocard', $l['columns'][0]['type']); $this->assertStringContainsString('Post it', collect($l['rows'])->firstWhere('id', $grn)['po_card']['next']);
        /* a transfer between warehouses: sent, due last week, not received → chase it */
        $tr = DB::table('t_src_transfers')->insertGetId(RecordService::fillNotNull('t_src_transfers', ['fk_id_ent' => 1, 'transfer_code' => 'TRF-ZZPP', 'sku' => 'ZZ-LAMP', 'qty_requested' => 50, 'qty_confirmed' => 50, 'qty_dispatched' => 50, 'qty_received' => 0, 'qty_missing' => 0, 'qty_damaged' => 0, 'transfer_date' => date('Y-m-d', strtotime('-20 days')), 'expected_arrival' => date('Y-m-d', strtotime('-7 days')), 'status' => 'DISPATCHED', 'f_active' => 1, 'created_at' => now()]));
        $x = $this->getJson("/api/paper/t_src_transfers/$tr/panel")->assertOk()->json(); $this->assertSame(['Asked', 'Confirmed', 'Sent', 'Received'], array_column($x['steps'], 0)); $this->assertStringStartsWith('Chase it', $x['next']); $this->assertTrue($x['late']);
        $this->assertSame("#/edit/t_src_transfers/$tr?focus=qty_received", $x['actions'][0][1]); $this->assertContains('Late', $x['chips']);
        /* 15.10: the forwarder chosen for a supplier is remembered and offered on his next shipment */
        $fw = DB::table('t_src_forwarders')->insertGetId(RecordService::fillNotNull('t_src_forwarders', ['fk_id_ent' => 1, 'forwarder_name' => 'Zz Fast Freight', 'f_active' => 1]));
        \App\Services\Learn::note(1, 'ship.forwarder', 'supplier:' . $sup, (string) $fw);
        $this->assertStringContainsString('usually Zz Fast Freight', collect($this->getJson("/api/paper/t_src_shipments/$ship/panel")->json('open'))->firstWhere(0, 'fw')[1]);
        /* a paper list goes into a file with its row card as plain words (it failed with an error before) */
        $csv = $this->get('/api/export/t_src_shipments')->assertOk()->getContent(); $this->assertStringContainsString('SHP-ZZPP', $csv); $this->assertStringContainsString('Next: ', $csv);
        $this->get('/api/export/t_src_po')->assertOk();
        /* product research and a change of owner have their card and panel too */
        $rs = DB::table('src_research')->insertGetId(RecordService::fillNotNull('src_research', ['fk_id_ent' => 1, 'research_code' => 'RS-ZZPP', 'title' => 'Zz folding lamp', 'status' => 'IDEA', 'target_sell_price' => 20, 'est_unit_cost' => 0, 'est_monthly_units' => 100, 'created_at' => now()]));
        $rr = $this->getJson("/api/paper/src_research/$rs/panel")->assertOk()->json(); $this->assertSame('Fill in the unit cost', $rr['next']); $this->assertSame("#/edit/src_research/$rs?focus=est_unit_cost", $rr['actions'][0][1]);
        $this->assertSame('pocard', $this->getJson('/api/list/src_research')->assertOk()->json('columns.0.type'));
        $ot = DB::table('t_src_ownership_transfers')->insertGetId(RecordService::fillNotNull('t_src_ownership_transfers', ['fk_id_ent' => 1, 'ot_code' => 'OT-ZZPP', 'sku' => 'ZZ-LAMP', 'transfer_qty' => 5, 'transfer_date' => '2026-11-20', 'fk_id_owner_to' => null, 'f_active' => 1, 'created_at' => now()]));
        $oo = $this->getJson("/api/paper/t_src_ownership_transfers/$ot/panel")->assertOk()->json(); $this->assertSame('Fill in who gets it', $oo['next']); $this->assertTrue($oo['late']);
        /* an old (historical) order is not chased step by step, and cash is never matched on the bank */
        DB::table('t_src_cycles')->where('id', $cy)->update(['cycle_type' => 'HISTORICAL']); DB::table('t_src_payments')->where('id', $pay)->update(['payment_method' => 'Cash']);
        $h = $this->getJson("/api/paper/t_src_cycles/$cy/panel")->json(); $this->assertStringNotContainsString('Step without a record', implode(' | ', array_column($h['open'], 1))); $this->assertSame("#/panel/t_src_po/$po", $h['actions'][0][1]); $this->assertFalse($h['late']);
        $pc = $this->getJson("/api/paper/t_src_payments/$pay/panel")->json(); $this->assertStringNotContainsString('bank line', (string) $pc['next']); $this->assertTrue($pc['steps'][3][1]);
        DB::table('t_src_payments')->where('id', $pay)->update(['payment_method' => $before[1]->payment_method, 'payment_date' => '2024-03-04']);      /* an old payment: no statement of that month – it is not chased */
        $po2 = $this->getJson("/api/paper/t_src_payments/$pay/panel")->json(); $this->assertStringNotContainsString('bank line', (string) $po2['next']); $this->assertNotContains('#/bank', array_column($po2['actions'], 1)); $this->assertStringContainsString('not loaded', $po2['steps'][3][2]);
        DB::table('t_src_payments')->where('id', $pay)->update(['payment_date' => $before[1]->payment_date]);
        DB::table('t_src_cycles')->where('id', $cy)->update(['cycle_type' => $before[2]->cycle_type]); DB::table('t_src_payments')->where('id', $pay)->update(['payment_method' => $before[1]->payment_method]);
        $this->assertEquals($before, [DB::table('t_src_shipments')->where('id', $ship)->first(), DB::table('t_src_payments')->where('id', $pay)->first(), DB::table('t_src_cycles')->where('id', $cy)->first()], 'a panel only reads');
        $this->getJson("/api/paper/t_src_po/$po/panel")->assertStatus(404);
        $va = $this->makeUser('VA'); $this->actingAs($va); $this->getJson("/api/paper/t_src_shipments/$ship/panel")->assertStatus(403);
    }
}
