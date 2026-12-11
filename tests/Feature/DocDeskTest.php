<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\RecordService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Owner 11-12 12:50 (like Apron): the paper and its filled form on one screen, lines matched to products, checks, "where does it go", learnt per supplier. */
class DocDeskTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    private function take(string $name, string $text): array
    {
        return $this->post('/api/intake', ['files' => [UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n" . md5($text))], 'texts' => [$text], 'readers' => ['PDF text']])->assertOk()->json('items.0');
    }

    public function test_an_invoice_opens_filled_with_lines_checks_and_places(): void
    {
        Storage::fake('local'); $this->actingAs($this->owner); Context::set(1, $this->owner->id); \App\Services\Choices::set('CONF_SURE', '101', 1);
        $sup = $this->f('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_code' => 'S-DD', 'supplier_name' => 'Ningbo Bright Housewares', 'f_active' => 1]);
        $cy = $this->f('t_src_cycles', ['fk_id_ent' => 1, 'cycle_code' => 'CYC-DD', 'product_name' => 'Kettle', 'status' => 'OPEN', 'f_active' => 1]);
        $po = $this->f('t_src_po', ['fk_id_ent' => 1, 'po_code' => 'PO-DD-77', 'po_number' => 'PO-DD-77', 'po_date' => '2026-11-01', 'fk_id_cycle' => $cy, 'fk_id_supplier' => $sup, 'po_total' => 2600, 'status' => 'CONFIRMED', 'f_active' => 1]);
        $p1 = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'KET-DD-01', 'product_name_vendor' => 'Steel kettle', 'stock' => 0, 'f_active' => 1, 'e_product_type' => 'pool']);
        $p2 = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'MUG-DD-02', 'product_name_vendor' => 'Enamel camping mug blue', 'stock' => 0, 'f_active' => 1, 'e_product_type' => 'pool']);
        $text = "COMMERCIAL INVOICE\nSeller: Ningbo Bright Housewares\nInvoice No: NB-2026-1188\nDate: 20 Nov 2026\nOrder no PO-DD-77\n"
            . "1  KET-DD-01 Steel kettle 1.7L   1000   2.10   2100.00\n2  Enamel camping mug, blue colour   500   1.00   500.00\n"
            . "Total USD 2,650.00\nDeposit: 795.00\nBalance: 1855.00\nPayment terms: 30% deposit, 70% before shipment";
        $r = $this->take('inv.pdf', $text);
        $d = $this->getJson('/api/intake/' . $r['id'] . '/desk')->assertOk()->json();
        $this->assertSame('Commercial invoice', $d['kind']); $this->assertSame($sup, $d['supplier']['id']); $this->assertSame('PO-DD-77', $d['po']['no']);
        $this->assertSame('NB-2026-1188', $d['fields']['invoice_no']['value']); $this->assertSame('2026-11-20', $d['fields']['date']['value']); $this->assertSame('USD', $d['fields']['currency']['value']);
        $this->assertEquals(2650, $d['fields']['total']['value']); $this->assertEquals(795, $d['fields']['deposit']['value']);
        $this->assertCount(2, $d['lines']); $this->assertSame([$p1, $p2], array_column($d['lines'], 'product'), 'by its SKU, then by its words'); $this->assertSame('KET-DD-01', $d['lines'][0]['sku']);
        $this->assertEquals([1000, 2.1, 2100], [$d['lines'][0]['qty'], $d['lines'][0]['rate'], $d['lines'][0]['amount']]);
        $txt = implode(' | ', array_column($d['checks'], 'text'));
        $this->assertStringContainsString('add up to 2,600.00 but the total says 2,650.00', $txt); $this->assertStringContainsString('Deposit + balance = total', $txt); $this->assertStringContainsString('PO PO-DD-77 total is 2,600.00', $txt);
        $this->assertSame('attach', $d['targets'][0]['action']); $this->assertSame($po, $d['targets'][0]['entity_id']);
        // the person corrects a box and a line's SKU: kept on the paper
        $s = $this->postJson('/api/intake/' . $r['id'] . '/desk', ['fields' => ['terms' => '30/70'], 'lines' => [['desc' => 'Kettle', 'sku' => 'MUG-DD-02', 'qty' => 1, 'rate' => 2, 'amount' => 2]]])->assertOk()->json();
        $this->assertTrue($s['checked']); $this->assertSame('30/70', $s['fields']['terms']['value']); $this->assertSame($p2, $s['lines'][0]['product']);
        // learnt per supplier: a label we do not know is shown once, the next paper of that supplier comes filled
        $r2 = $this->take('inv2.pdf', "COMMERCIAL INVOICE\nSeller: Ningbo Bright Housewares\nOur ref:  NB-2026-1301\nDate: 2026-12-01\nTotal USD 100.00");
        $this->assertNull($this->getJson('/api/intake/' . $r2['id'] . '/desk')->json('fields.invoice_no.value'), '"Our ref" is not a usual label');
        $s2 = $this->postJson('/api/intake/' . $r2['id'] . '/desk', ['fields' => ['invoice_no' => 'NB-2026-1301']])->assertOk()->json(); $this->assertStringContainsString('learnt for this supplier', $s2['message']);
        $r3 = $this->take('inv3.pdf', "COMMERCIAL INVOICE\nSeller: Ningbo Bright Housewares\nOur ref:  NB-2026-1400\nTotal USD 300.00");
        $d3 = $this->getJson('/api/intake/' . $r3['id'] . '/desk')->assertOk()->json();
        $this->assertSame('NB-2026-1400', $d3['fields']['invoice_no']['value']); $this->assertSame('SURE', $d3['fields']['invoice_no']['level']);
        // placing it = the inbox's "Do it"; the same invoice number again is flagged
        $this->postJson('/api/intake/' . $r['id'], ['action' => 'attach', 'entity' => 't_src_po', 'entity_id' => $po, 'category' => 'Commercial invoice'])->assertOk();
        DB::table('sys_documents')->update(['ref_no' => 'NB-2026-1400']);
        $this->assertStringContainsString('may be the same invoice twice', implode(' ', array_column($this->getJson('/api/intake/' . $r3['id'] . '/desk')->json('checks'), 'text')));
    }

    public function test_a_bank_letter_is_bank_details_and_offers_the_supplier_bank_account(): void
    {
        Storage::fake('local'); $this->actingAs($this->owner); Context::set(1, $this->owner->id); \App\Services\Choices::set('CONF_SURE', '101', 1);
        $sup = $this->f('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_code' => 'S-TW', 'supplier_name' => 'Topline Forwarding', 'f_active' => 1]);
        $text = "We hereby confirm that the account below is a valid number maintained with Demo Bank, N.A., by Pay Limited.\nSWIFT/BIC   DEMOHKHH\nAccount number   12345678901\nAccount name\nShenzhen Topline International Forwarding Co., Ltd.\nBank Name   Demo Bank N.A., Hong Kong Branch";
        $r = $this->take('DOC-1.pdf', $text);
        $this->assertSame('Bank account details', $r['facts']['kind']);
        $this->assertNull(collect($r['proposals'])->first(fn ($p) => str_contains($p['title'], 'N.A.')), 'never a supplier named after a sentence');
        $d = $this->getJson('/api/intake/' . $r['id'] . '/desk')->assertOk()->json();
        $this->assertSame($sup, $d['supplier']['id']); $this->assertSame('DEMOHKHH', $d['fields']['swift']['value']); $this->assertSame('12345678901', $d['fields']['account_no']['value']);
        $this->assertSame('Shenzhen Topline International Forwarding Co., Ltd.', $d['fields']['beneficiary']['value']);
        $t = $d['targets'][0]; $this->assertSame(['form', 'supplier_bank'], [$t['action'], $t['form']]); $this->assertSame($sup, $t['preset']['fk_id_src_supplier']); $this->assertSame('12345678901', $t['preset']['account_no']);
        $this->assertStringContainsString('No bank account of Topline Forwarding yet', implode(' ', array_column($d['checks'], 'text')));
        // the same letter sent again from the phone: no second copy
        $again = $this->take('DOC-1.pdf', $text); $this->assertSame($r['id'], $again['id']); $this->assertSame(1, DB::table('mo_intake')->count());
        // copies that came before this rule: the clean-up keeps one and removes the extra copies (owner 11-12 13:17)
        $row = (array) DB::table('mo_intake')->first(); unset($row['id']); DB::table('mo_intake')->insert($row); DB::table('mo_intake')->insert($row);
        $this->assertSame(3, DB::table('mo_intake')->count());
        ob_start(); (include base_path('database/migrations/2026_12_11_000305_intake_same_file.php'))->up(); ob_end_clean();
        $this->assertSame(1, DB::table('mo_intake')->count());
    }

    public function test_every_box_is_a_dropdown_and_a_missing_seller_is_made_from_the_paper(): void
    {
        Storage::fake('local'); $this->actingAs($this->owner); Context::set(1, $this->owner->id); \App\Services\Choices::set('CONF_SURE', '101', 1);
        $sup = $this->f('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_code' => 'S-PK', 'supplier_name' => 'Other Supplier', 'f_active' => 1]);
        if (! DB::table('cat_currency')->where('currency_code', 'CNY')->exists()) $this->f('cat_currency', ['currency_code' => 'CNY', 'currency_name' => 'Chinese yuan']);
        $po = $this->f('t_src_po', ['fk_id_ent' => 1, 'po_code' => 'PO-PK-1', 'po_number' => 'PO-PK-1', 'po_date' => '2026-11-01', 'fk_id_supplier' => $sup, 'po_total' => 10, 'status' => 'CONFIRMED', 'f_active' => 1]);
        $ref = (int) DB::table('cat_references')->where('ref_code', 'SUPPLIER_TYPE')->value('id'); $fw = $ref ? (int) DB::table('reference_items')->insertGetId(RecordService::fillNotNull('reference_items', ['fk_reference_id' => $ref, 'reference_name' => 'Forwarder / logistics', 'f_active' => 1])) : 0;
        $r = $this->take('freight.pdf', "INVOICE\nInvoice No: FW-88\nShenzhen Brightway Logistics Co., Ltd.\nE-mail: sales@brightway-demo.test\nTel: +86 755 1234 5678\nAddress: Room 8, Demo Road, Shenzhen, China\nTotal RMB 3,200.00\nAccount number 6200112233\nAccount name: Shenzhen Brightway Logistics Co., Ltd.");
        $d = $this->getJson('/api/intake/' . $r['id'] . '/desk')->assertOk()->json();
        foreach (['companies', 'currencies', 'banks', 'pos', 'products'] as $k) $this->assertArrayHasKey($k, $d['opts']);
        $this->assertNotNull($d['picks']['currency'], 'CNY chosen in the currency list'); $this->assertNull($d['supplier']);
        $new = collect($d['targets'])->first(fn ($t) => ($t['form'] ?? '') === 'supplier'); $this->assertNotNull($new);
        $this->assertSame('Shenzhen Brightway Logistics Co., Ltd.', $new['preset']['name']); $this->assertSame('sales@brightway-demo.test', $new['preset']['email']); $this->assertStringContainsString('+86', $new['preset']['phone']); $this->assertTrue($new['then_bank']); if ($fw) $this->assertMatchesRegularExpression('/forward|logistic/i', (string) DB::table('reference_items')->where('id', (int) $new['preset']['kind'])->value('reference_name'), 'a logistics name is a forwarder');
        // the person picks the PO from the dropdown: it is kept and the paper goes on that PO first
        $s = $this->postJson('/api/intake/' . $r['id'] . '/desk', ['picks' => ['po' => $po]])->assertOk()->json();
        $this->assertSame($po, $s['picks']['po']); $this->assertSame(['attach', $po], [$s['targets'][0]['action'], $s['targets'][0]['entity_id']]);
    }
}
