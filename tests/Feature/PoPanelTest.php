<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 07:52: one PO on a panel – head, six steps, next step with its buttons, still open, folder, schedule, lines, payments, shipments, receipts, checks. */
class PoPanelTest extends TestCase
{
    public function test_the_po_panel_tells_everything_of_the_order(): void
    {
        $this->actingAs($this->owner);
        $sup = DB::table('t_src_suppliers')->insertGetId(['fk_id_ent' => 1, 'supplier_name' => 'Zz Panel Supplier']);
        $po = DB::table('t_src_po')->insertGetId(['fk_id_ent' => 1, 'po_number' => 'PO-ZZPANEL', 'po_date' => '2026-11-03', 'fk_id_supplier' => $sup, 'po_total' => 1000, 'status' => 'CONFIRMED', 'f_active' => 1]);
        DB::table('t_src_po_lines')->insert(['fk_id_ent' => 1, 'fk_id_po' => $po, 'sku' => 'ZZ-PANEL', 'qty_ordered' => 100, 'unit_price' => 10, 'line_total' => 1000, 'f_active' => 1]);
        DB::table('t_src_payments')->insert(\App\Services\RecordService::fillNotNull('t_src_payments', ['fk_id_ent' => 1, 'fk_id_po' => $po, 'payment_code' => 'PAY-ZZ', 'payment_type' => 'Deposit', 'payment_amount' => 300, 'payment_date' => '2026-11-04', 'status' => 'PAID', 'f_active' => 1]));
        DB::table('t_src_documents')->insert(\App\Services\RecordService::fillNotNull('t_src_documents', ['fk_id_ent' => 1, 'fk_id_po' => $po, 'doc_name' => 'PI WAP-ZZ', 'doc_type' => 'Proforma invoice', 'f_active' => 1, 'created_at' => now()]));
        $d = $this->getJson("/api/po/$po/panel")->assertOk()->json();
        $this->assertSame('PO-ZZPANEL', $d['no']); $this->assertSame('Zz Panel Supplier', $d['head']['supplier']); $this->assertEquals(100, $d['head']['units']);
        $this->assertSame(['Ordered', 'Paid', 'Inspected', 'Shipped', 'Arrived', 'In stock'], array_column($d['steps'], 0));
        $this->assertStringContainsString('30%', $d['steps'][1][2]);
        $this->assertStringContainsString('Book the shipment', $d['next']); $this->assertSame('Create the shipment', $d['actions'][0][0]);
        $this->assertStringContainsString('700.00', implode(' ', array_column($d['open'], 1)));      // still to pay
        $this->assertSame('Invoice / PI', $d['folder'][0]['kind']);
        $this->assertCount(1, $d['payments']); $this->assertCount(1, $d['lines']);
        $this->assertTrue(collect($d['checks'])->firstWhere('label', 'Lines total = PO total')['ok']);
        $va = $this->makeUser('VA'); $this->actingAs($va); $this->getJson("/api/po/$po/panel")->assertStatus(403);
    }
}
