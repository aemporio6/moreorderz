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

        $this->assertEquals($before, [DB::table('t_src_shipments')->where('id', $ship)->first(), DB::table('t_src_payments')->where('id', $pay)->first(), DB::table('t_src_cycles')->where('id', $cy)->first()], 'a panel only reads');
        $this->getJson("/api/paper/t_src_po/$po/panel")->assertStatus(404);
        $va = $this->makeUser('VA'); $this->actingAs($va); $this->getJson("/api/paper/t_src_shipments/$ship/panel")->assertStatus(403);
    }
}
