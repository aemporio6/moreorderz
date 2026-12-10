<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 08:43: a supplier's invoice (PDF / screenshot text) is recognised by the supplier's OWN reference kept on the PO and by a name typed a little differently. */
class InvoiceRecogniseTest extends TestCase
{
    public function test_an_invoice_is_matched_by_the_suppliers_reference_and_a_close_name(): void
    {
        $this->actingAs($this->owner);
        $sup = DB::table('t_src_suppliers')->insertGetId(['fk_id_ent' => 1, 'supplier_name' => 'Zoyace Wenq', 'f_active' => 1]);
        $po = DB::table('t_src_po')->insertGetId(['fk_id_ent' => 1, 'po_number' => 'PO-2026-9001', 'po_date' => '2026-11-03', 'fk_id_supplier' => $sup, 'po_total' => 40802.11, 'status' => 'CONFIRMED', 'f_active' => 1, 'notes' => "Order ref: WAP-UK-ZW20261103003\nfrom the old tool"]);
        $x = $this->postJson('/api/capture', ['text' => "PROFORMA INVOICE\nSeller: Zoyce Wenq\nPI No.: WAP-UK-ZW 2026 1103 003\nSilicone toilet brush 2,298 pcs\nTotal: CNY 40,802.11"])->assertOk()->json('items.0');
        $row = DB::table('mo_intake')->where('id', $x['id'])->first();
        $props = collect(json_decode((string) $row->proposals_json, true)); $facts = json_decode((string) $row->facts_json, true);
        $this->assertNotNull($props->firstWhere('entity_id', $po), 'the PO is proposed: ' . json_encode($props));
        $this->assertSame('WAP-UK-ZW20261103003', $facts['po_by_ref'] ?? null);
        $this->assertSame('Zoyace Wenq', $facts['supplier'] ?? null);      // "Zoyce Wenq" on the paper = our supplier
    }
}
