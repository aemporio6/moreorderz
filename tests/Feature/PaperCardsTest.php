<?php

namespace Tests\Feature;

use App\Services\RecordService;
use App\Services\ScreenFilters;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 09:06: shipments, supplier payments and cycles show the same row card – what it is, what is next, chips – and filter groups. */
class PaperCardsTest extends TestCase
{
    public function test_shipment_payment_and_cycle_rows_say_what_is_next(): void
    {
        $this->actingAs($this->owner);
        $sup = DB::table('t_src_suppliers')->insertGetId(['fk_id_ent' => 1, 'supplier_name' => 'Zz Card Supplier']);
        $cy = DB::table('t_src_cycles')->insertGetId(RecordService::fillNotNull('t_src_cycles', ['fk_id_ent' => 1, 'cycle_code' => 'SC-ZZCARD', 'product_name' => 'Zz brush', 'status' => 'Open', 'f_active' => 1, 'sourcing_date' => date('Y-m-d')]));
        $po = DB::table('t_src_po')->insertGetId(['fk_id_ent' => 1, 'po_number' => 'PO-ZZCARD', 'po_date' => date('Y-m-d'), 'fk_id_supplier' => $sup, 'fk_id_cycle' => $cy, 'po_total' => 1000, 'status' => 'CONFIRMED', 'f_active' => 1]);
        DB::table('t_src_po_lines')->insert(['fk_id_ent' => 1, 'fk_id_po' => $po, 'sku' => 'ZZ-CARD-SKU', 'qty_ordered' => 50, 'unit_price' => 20, 'line_total' => 1000, 'f_active' => 1]);
        $sh = DB::table('t_src_shipments')->insertGetId(['fk_id_ent' => 1, 'shipment_code' => 'SH-ZZCARD', 'fk_id_po' => $po, 'fk_id_supplier' => $sup, 'shipping_mode' => 'SEA', 'planned_cartons' => 12, 'eta' => date('Y-m-d', strtotime('-3 days')), 'f_active' => 1]);
        $pay = DB::table('t_src_payments')->insertGetId(RecordService::fillNotNull('t_src_payments', ['fk_id_ent' => 1, 'fk_id_po' => $po, 'fk_id_supplier' => $sup, 'payment_code' => 'PAY-ZZCARD', 'paid_via' => 'HISTORICAL', 'payment_type' => 'Deposit', 'payment_amount' => 300, 'payment_date' => date('Y-m-d'), 'status' => 'PAID', 'f_active' => 1]));
        $s = collect(RecordService::list('t_src_shipments', ['q' => 'SH-ZZCARD'])['rows'])->firstWhere('id', $sh);
        $this->assertSame('SH-ZZCARD', $s['po_card']['no']); $this->assertSame(12, $s['po_card']['cartons']); $this->assertStringContainsString('ZZ-CARD-SKU', $s['po_card']['goods']);
        $this->assertStringContainsString('Choose the forwarder', $s['po_card']['next']); $this->assertContains('Late', $s['po_chips']);
        $p = collect(RecordService::list('t_src_payments', ['q' => 'PAY-ZZCARD'])['rows'])->firstWhere('id', $pay);
        $this->assertStringContainsString('Deposit for PO-ZZCARD', $p['po_card']['goods']); $this->assertStringContainsString('700.00', $p['po_card']['next']); $this->assertSame(30, $p['po_money']['pct']);
        $c = collect(RecordService::list('t_src_cycles', ['q' => 'SC-ZZCARD'])['rows'])->firstWhere('id', $cy);
        $this->assertSame('SC-ZZCARD', $c['po_card']['no']); $this->assertStringContainsString('Zz brush', $c['po_card']['goods']); $this->assertNotSame('', $c['po_card']['next']); $this->assertStringContainsString('Zz Card Supplier', $c['po_card']['meta']);
        $g = array_unique(array_merge(...array_column(ScreenFilters::forList('t_src_shipments'), 'groups')));
        $this->assertContains('Who and how', $g);
    }
}
