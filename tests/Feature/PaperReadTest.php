<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\PaperRead;
use App\Services\RecordService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/** Owner 24-12: a supplier's paper is read right or left empty – never a wrong amount. All names and figures are made up. */
class PaperReadTest extends TestCase
{
    private function book(array $rows, string $title = 'Sheet1', array $dates = [], array $more = []): string
    {
        $b = new Spreadsheet(); $s = $b->getActiveSheet(); $s->setTitle($title); $s->fromArray($rows, null, 'A1', true);
        foreach ($dates as $c => $d) { $s->setCellValue($c, \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new \DateTime($d))); $s->getStyle($c)->getNumberFormat()->setFormatCode('m/d/yyyy'); }
        foreach ($more as $t => $r) { $x = $b->createSheet(); $x->setTitle($t); $x->fromArray($r, null, 'A1', true); }
        $f = tempnam(sys_get_temp_dir(), 'pr') . '.xlsx'; (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($b))->save($f); return $f;
    }

    private function invoice(string $no = 'TST-20260101001', float $q = 120): array
    {
        return [['COMMERCIAL INVOICE'], ['SUPPLIER (Seller)', null, null, null, null, 'INVOICE DETAILS'], ['Company', 'Sample Kettle Factory', null, null, null, 'Invoice No.', $no], ['Address', 'Road 1', null, null, null, 'Invoice Date', null], ['BUYER (Bill To) — must match'], ['Company', 'Test Buyer Limited', null, null, null, 'Currency', 'RMB'],
            ['Carton No.', 'ASIN', 'Product Title', 'Colour', 'Cartons', 'Units / Carton', 'Total Units', 'Unit Price', 'Amount'],
            [1, 'B0TEST0001', 'Enamel camping mug - pack of 1', 'White', 2, 60, $q, 8, $q * 8], [2, 'B0TEST0002', 'Enamel camping mug - pack of 2', 'Blue', 1, 36, 36, 15, 540],
            ['GOODS SUBTOTAL', null, null, null, 3, null, $q + 36, null, $q * 8 + 540], ['Stage', 'Date', 'Amount', null, null, 'Goods Subtotal', null, null, $q * 8 + 540],
            ['Deposit (30%)', null, 450, null, null, 'Service Fee %', null, 0.04, round(($q * 8 + 540) * 0.04, 3)], ['Balance (20%)', null, 300, null, null, 'TOTAL INVOICE VALUE (RMB)', null, null, round(($q * 8 + 540) * 1.04, 3)]];
    }

    public function test_an_excel_invoice_proves_its_total_and_the_empty_template_is_not_taken(): void
    {
        $p = PaperRead::of($this->book($this->invoice(), 'x', ['G4' => '2026-05-12'], ['Blank Template' => [['COMMERCIAL INVOICE'], ['No.', 'Product Title', 'Cartons', 'Unit Price', 'Amount'], ['TOTAL', null, 0, null, 0]]]), 'xlsx', '');
        $this->assertSame(['Commercial invoice', 'TST-20260101001', '2026-05-12', 'CNY', 1560.0, 'SURE'], [$p['kind'], $p['no'], $p['date'], $p['cur'], $p['total'], $p['level']], '12 May stays 12 May; goods + fee');
        $this->assertSame([450.0, 300.0, 'Test Buyer Limited', 'Sample Kettle Factory'], [$p['deposit'], $p['balance'], $p['buyer'], $p['seller']]);
        $this->assertCount(2, $p['lines']); $this->assertTrue($p['pack']['ok']); $this->assertEquals([3, 156], [$p['pack']['ctns'], $p['pack']['pcs']]);
    }

    public function test_pieces_weights_and_papers_that_do_not_add_up_are_never_money(): void
    {
        $pi = [['PROFORMA INVOICE'], ['Date:', '2026-03-02', null, null, 'PI No.', "TST-20260302\n001"], ['Item', 'Product Name', 'Quantity (pcs)', 'Unit Price (RMB)', 'Amount (RMB)'], [1, 'Steel kettle', 300, 20, 6000], [2, 'AGENT 4% COST', '/', 0.04, 240], ['Total in amount', null, 300, '/', 6240]];
        $p = PaperRead::of($this->book($pi), 'xlsx', ''); $this->assertSame([6240.0, 'SURE', 'TST-20260302001'], [$p['total'], $p['level'], $p['no']]); $this->assertTrue($p['lines'][1]['fee']);
        $kg = [['COMMERCIAL INVOICE (Freight)'], ['Invoice No.', 'SQ-1'], ['Product Title', 'Cartons', 'Units / Carton', 'Total Units', 'Billing Weight (kg)', 'Amount'], ['Mug', 3, 60, 180, 18.5, 55.5], ['Jug', 2, 60, 120, 18.5, 37], ['TOTAL', 5, null, 300, null, 92.5]];
        $this->assertNull(PaperRead::of($this->book($kg), 'xlsx', '')['total'], 'cartons × kg is a weight');
        $kg[] = ['Freight charges', null, null, null, null, 74]; $kg[] = ['TOTAL AMOUNT DUE (USD)', null, null, null, null, 74];
        $p = PaperRead::of($this->book($kg), 'xlsx', ''); $this->assertSame([74.0, 'LIKELY'], [$p['total'], $p['level']], 'behind the final label and once more');
        $odd = [['ACME LOGISTICS'], ['Destination', 'Shipping Way', 'Goods Details', 'Total Price'], ['UK', 'air', 'sample goods', '$500'], [null, null, 'Other goods 20kgs', '$120.50'], ['Total', null, '$500', null], ['Date:14th ,Sept.2025']];
        $p = PaperRead::of($this->book($odd), 'xlsx', ''); $this->assertNull($p['total'], 'the lines are not the total'); $this->assertSame('2025-09-14', $p['date']);
        unset($odd[3]); $this->assertSame(500.0, PaperRead::of($this->book(array_values($odd)), 'xlsx', '')['total']);
        $pl = [['PACKING LIST'], ['Dimension', 'carton size', 'G.W/CTN', 'CTNS', 'PCS/CTN', '箱号', 'COLOR'], ['S', '40*40*40cm', 12.5, 1, 40, '1-3', 'RED'], ['L', '40*40*40cm', 12.7, 2, 30, '2-3', 'BLUE'], ['TOTAL', null, 37.9, 3, 100]];
        $p = PaperRead::of($this->book($pl), 'xlsx', ''); $this->assertNull($p['total']); $this->assertTrue($p['pack']['ok']); $pl[4][4] = 123; $this->assertFalse(PaperRead::of($this->book($pl), 'xlsx', '')['pack']['ok'], 'the paper does not add up');
        $this->assertNull(PaperRead::of($this->book([['Order', 'SKU', 'Qty', 'Total'], ['1', 'A', 2, 5], ['2', 'B', 1, 3]]), 'xlsx', ''), 'a sales file is not a paper – its own importer takes it');
    }

    public function test_a_pdf_laid_out_in_columns_is_read_as_a_table(): void
    {
        $t = "              Hand Tool Packing List\n                  Total CTN: 12\n Buying: USD  900.00\n PRODUCT       Unit Value     HS CODE      每箱数量     箱数      总数量\n PICTURE                                   QTY/CTN   CARTONS   T.QTY\n  desk lamp    USD 0.500     1234567890        50        6       300\n  desk lamp    USD 0.500     1234567890        40        5       200\n  desk lamp    USD 0.500     1234567890        30        1        30\n                                                        12       530\n";
        $p = PaperRead::of('', 'pdf', $t); $this->assertSame('Packing list', $p['kind']); $this->assertCount(3, $p['lines']); $this->assertEquals([12, 530, true], [$p['pack']['ctns'], $p['pack']['pcs'], $p['pack']['ok']]); $this->assertNull($p['total']);
        $t = "        commercial invoice\n  name      type      BOX     Billing weight    Price/KG    total prices\n  Kettle    Air DDP    5          50.00            6.00         300.00\n                                                  Total:        300.00\n From Shenzhen freight to the door";
        $this->assertSame([300.00, 'SURE'], array_values(array_intersect_key(PaperRead::of('', 'pdf', $t), ['total' => 1, 'level' => 1])));
    }

    /** 26-12: the total stood nine columns right of its label – the goods without the fee were called sure. */
    public function test_the_final_total_is_found_far_right_of_its_label(): void
    {
        $r = $this->invoice(); $r[11] = ['Service Fee %', null, null, null, null, null, null, 0.04, 60]; $r[12] = ['TOTAL INVOICE VALUE (RMB)', null, null, null, null, null, null, null, 1560]; unset($r[10]);
        $p = PaperRead::of($this->book(array_values($r)), 'xlsx', ''); $this->assertSame([1560.0, 'SURE'], [$p['total'], $p['level']]);
    }

    /** Owner 26-12 02:20: the phone says one line about every file. Its reader (assets/brief.js) must give what the tool's reader gives. */
    public function test_the_phone_reads_like_the_tool(): void
    {
        if (! trim((string) shell_exec('command -v node 2>/dev/null'))) $this->markTestSkipped('node is not here'); $js = base_path('tools/android/assets/brief.js');
        $run = function (array $in) use ($js): array { $f = tempnam(sys_get_temp_dir(), 'bj'); file_put_contents($f, json_encode($in, JSON_UNESCAPED_UNICODE));
            $o = shell_exec('node -e ' . escapeshellarg('require(process.argv[1]);const i=JSON.parse(require("fs").readFileSync(process.argv[2]));const s=i.xml?MoBrief.xlsx(n=>i.xml[n]||null):null;const t=i.text||"";const g=s?s[0][1]:null;const p=s?MoBrief.table(g,s[0][0]):(MoBrief.receipt(t)||MoBrief.table(MoBrief.layout(t),""));console.log(JSON.stringify({p,b:MoBrief.brief({name:i.name,text:t,sheets:s})}))') . ' ' . escapeshellarg($js) . ' ' . escapeshellarg($f)); unlink($f); return json_decode((string) $o, true) ?? []; };
        $xml = function (string $f): array { $z = new \ZipArchive; $z->open($f); $o = []; for ($i = 0; $i < $z->numFiles; $i++) { $n = $z->getNameIndex($i); if (preg_match('/\.(xml|rels)$/', $n)) $o[$n] = $z->getFromIndex($i); } return $o; };
        $kg = [['COMMERCIAL INVOICE (Freight)'], ['Invoice No.', 'SQ-1'], ['Product Title', 'Cartons', 'Units / Carton', 'Total Units', 'Billing Weight (kg)', 'Amount'], ['Mug', 3, 60, 180, 18.5, 55.5], ['Jug', 2, 60, 120, 18.5, 37], ['TOTAL', 5, null, 300, null, 92.5]];
        $odd = [['ACME LOGISTICS'], ['Destination', 'Shipping Way', 'Goods Details', 'Total Price'], ['UK', 'air', 'sample goods', '$500'], [null, null, 'Other goods 20kgs', '$120.50'], ['Total', null, '$500', null], ['Date:14th ,Sept.2025']];
        $pl = [['PACKING LIST'], ['Product Name', 'CTNS', 'PCS/CTN', 'COLOR'], ['Steel kettle', 1, 40, 'RED'], ['Steel kettle', 2, 30, 'BLUE'], ['TOTAL', 3, 100]]; $say = [];
        foreach (['ci' => $this->invoice(), 'kg' => $kg, 'odd' => $odd, 'pl' => $pl] as $n => $rows) { $f = $this->book($rows, 'x', $n === 'ci' ? ['G4' => '2026-05-12'] : []); $a = PaperRead::of($f, 'xlsx', ''); $j = $run(['name' => "$n.xlsx", 'xml' => $xml($f)]); $say[$n] = $j['b'];
            foreach (['kind', 'no', 'date', 'cur', 'total', 'level', 'buyer', 'seller'] as $k) $this->assertEquals($a[$k] ?? null, $j['p'][$k] ?? null, "$n $k"); $this->assertCount(count($a['lines']), $j['p']['lines']); $this->assertEquals([$a['pack']['ctns'] ?? null, $a['pack']['pcs'] ?? null, $a['pack']['ok'] ?? null], [$j['p']['pack']['ctns'] ?? null, $j['p']['pack']['pcs'] ?? null, $j['p']['pack']['ok'] ?? null], $n); }
        $this->assertSame('Invoice · Enamel camping mug - pack of 1', $say['ci']['line']); $this->assertStringStartsWith('CNY 1,560.00 · 3 cartons · 156 pcs · Sample Kettle Factory', $say['ci']['facts']); $this->assertSame('Packing list · Steel kettle', $say['pl']['line']); $this->assertSame('3 cartons · 100 pcs', $say['pl']['facts']);
        $this->assertStringNotContainsString('92.5', $say['kg']['facts'], 'cartons × kg is a weight, never money'); $this->assertStringNotContainsString('500', $say['odd']['facts'], 'not proved: left out');
        foreach (["Payment booked\nYou send 5,250.40 CNH\nPayee receives 5,250.40 CNH", "Payment successful\nAmount GBP 1,200.30\nSave US\$10 on every US\$100 spent", "Payment summary\nPay in USD USD 309.00\nBy clicking [Pay now] you confirm", "付款 人 开户 行 : 某 银行\n金额 : CNY3, 150. 20\n可 单 编号 贷 记 业务",
            "        commercial invoice\n  name      type      BOX     Billing weight    Price/KG    total prices\n  Kettle    Air DDP    5          50.00            6.00         300.00\n                                                  Total:        300.00\n From Shenzhen freight to the door"] as $t) { $a = PaperRead::of('', 'pdf', $t); $j = $run(['name' => 'x.pdf', 'text' => $t]); $this->assertEquals([$a['kind'], $a['total'], $a['cur'], $a['level']], [$j['p']['kind'], $j['p']['total'], $j['p']['cur'], $j['p']['level']], mb_substr($t, 0, 30)); $say[] = $j['b']; }
        $this->assertStringContainsString('309.00 – not paid yet', $say[2]['facts']); $this->assertSame('', $run(['name' => 'x.pdf', 'text' => ''])['b']['line']);
    }

    public function test_receipts_are_read_by_their_label(): void
    {
        $r = fn (string $t) => PaperRead::of('', 'jpg', $t);
        $p = $r("Payment booked\nYou'll receive confirmation of your payment in a few seconds (4).\nYou send 5,250.40 CNH\nPayee receives 5,250.40 CNH\nTransaction number 2026061000000000000000000000001"); $this->assertSame([5250.4, 'CNY', 'SURE', '2026-06-10'], [$p['total'], $p['cur'], $p['level'], $p['date']]);
        $p = $r("Payment successful\nwithin 15 minutes\nOrder no. #300000000001000000\nPay time (PST) 11/08/2025 18:00\nAmount GBP 1,200.30\nSave US$10 on every US$100 spent"); $this->assertSame([1200.3, 'GBP', '2025-11-08'], [$p['total'], $p['cur'], $p['date']]);
        $p = $r("Payment summary\nOrder amount USD 300.00\nPayment processing fee USD 9.00\nPay in USD USD 309.00\nBy clicking [Pay now] you confirm"); $this->assertTrue($p['unpaid']); $this->assertSame(309.00, $p['total']);
        $p = $r("Payment details\n£4,105\"\nTotal amount\nBill reference Due date Amount\nTST-UK-20260101001 5 Jan 2026\nHK\$41,000.00\nSubtotal\n£4,102.75\nInternational payment fees £3.00"); $this->assertSame([4105.75, 'GBP', 'TST-UK-20260101001'], [$p['total'], $p['cur'], $p['no']]);
        $p = $r("付款 人 开户 行 : 某 银行\n金额 : CNY3, 150. 20\n可 单 编号 贷 记 业务"); $this->assertSame([3150.2, 'CNY'], [$p['total'], $p['cur']]);
        $p = $r("深圳 市 某某 有 限 公司\n\n-2,048.15\n\n交易 成 功\n订单 金额 2050.00\n支付 时 间 2025-03-05 10:00:00"); $this->assertSame([2048.15, 'CNY', '2025-03-05'], [$p['total'], $p['cur'], $p['date']], 'what was paid, not the order amount');
        $this->assertNull($r("Payment booked\nin a few seconds (4)")['total']);
    }

    public function test_the_desk_opens_with_the_true_figures_and_offers_no_false_payment(): void
    {
        Storage::fake('local'); $this->actingAs($this->owner); Context::set(1, $this->owner->id); $f = fn (string $t, array $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $sup = $f('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_code' => 'S-PR', 'supplier_name' => 'Sample Kettle Factory', 'f_active' => 1]); $cy = $f('t_src_cycles', ['fk_id_ent' => 1, 'cycle_code' => 'CYC-PR', 'product_name' => 'Mug', 'status' => 'OPEN', 'f_active' => 1]);
        $po = fn (string $c, float $t) => $f('t_src_po', ['fk_id_ent' => 1, 'po_code' => $c, 'po_number' => $c, 'po_date' => '2026-05-01', 'fk_id_cycle' => $cy, 'fk_id_supplier' => $sup, 'po_total' => $t, 'status' => 'CONFIRMED', 'f_active' => 1, 'notes' => 'Order ref: TST-20260101001']);
        $right = $po('PO-PR-1', 1560); $po('PO-PR-2', 9999);
        $x = $this->post('/api/intake', ['files' => [UploadedFile::fake()->createWithContent('ci.xlsx', file_get_contents($this->book($this->invoice(), 'x', ['G4' => '2026-05-12'])))]])->assertOk()->json('items.0');
        $this->assertArrayNotHasKey('paper', $x['facts']); $this->assertEmpty(array_filter($x['proposals'], fn ($p) => ($p['form'] ?? '') === 'src_payment'), 'an invoice is not a payment');
        $at = array_values(array_filter($x['proposals'], fn ($p) => $p['action'] === 'attach' && str_contains($p['title'], 'PO-PR-'))); $this->assertSame([92, 72], array_column($at, 'score')); $this->assertStringContainsString('9,999.00', $at[1]['why']);
        $d = $this->getJson('/api/intake/' . $x['id'] . '/desk')->assertOk()->json();
        $this->assertSame(['Commercial invoice', '1560', '2026-05-12', 'TST-20260101001', 'CNY'], [$d['kind'], $d['fields']['total']['value'], $d['fields']['date']['value'], $d['fields']['invoice_no']['value'], $d['fields']['currency']['value']]);
        $this->assertSame($right, $d['po']['id'], 'the same number on two orders: the one with this total'); $this->assertSame([2.0, 60.0], [(float) $d['lines'][0]['ctns'], (float) $d['lines'][0]['per']]);
        $txt = implode(' | ', array_column($d['checks'], 'text')); $this->assertStringContainsString('is proved', $txt); $this->assertStringContainsString('3 cartons · 156 pieces, the same as the TOTAL row', $txt); $this->assertNotContains(false, array_column($d['checks'], 'ok'));
        $s = $this->postJson('/api/intake/' . $x['id'] . '/desk', ['lines' => $d['lines']])->assertOk()->json(); $this->assertEquals(2, $s['lines'][0]['ctns'], 'cartons stay on the line');
        // the Excel itself beside the form: every box and line knows its cell
        $g = $this->getJson('/api/intake/' . $x['id'] . '/grid')->assertOk()->json('sheets.0.rows'); foreach (['total' => 1560, 'invoice_no' => 'TST-20260101001', 'date' => '2026-05-12', 'deposit' => 450, 'buyer' => 'Test Buyer Limited'] as $k => $v) $this->assertEquals($v, $g[$d['grid']['at'][$k][0]][$d['grid']['at'][$k][1]], $k);
        $this->assertStringContainsString('pack of 1', implode(' ', $g[$d['lines'][0]['row']])); $this->assertSame('ASIN', $g[$d['grid']['head']][1]); $this->assertSame($d['lines'][0]['row'], $s['lines'][0]['row']);
        // a paper that waited since before is read again when it is opened
        DB::table('mo_intake')->where('id', $x['id'])->update(['status' => 'NEW', 'facts_json' => json_encode(['amount' => 1, 'kind' => 'Proforma invoice (PI)'])]); $this->assertSame('1560', $this->getJson('/api/intake/' . $x['id'] . '/desk')->json('fields.total.value'));
        $y = $this->post('/api/intake', ['files' => [UploadedFile::fake()->createWithContent('r.pdf', "%PDF-1.4\nr")], 'texts' => ["Payment summary\nPay in USD USD 309.00\n[Pay now]"], 'readers' => ['PDF text']])->json('items.0');
        $this->assertEmpty(array_filter($y['proposals'], fn ($p) => ($p['form'] ?? '') === 'src_payment'));
    }

    /** Seen on real papers 24-12: "Pack of 2" was given the SKU of "Pack of 1", an old number in an example sheet chose the order, dollars were offered as pounds. */
    public function test_the_product_and_the_order_are_right_or_empty(): void
    {
        Storage::fake('local'); $this->actingAs($this->owner); Context::set(1, $this->owner->id); $f = fn (string $t, array $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $p = fn (string $sku, string $n) => $f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => $sku, 'product_name_vendor' => $n, 'stock' => 0, 'f_active' => 1, 'e_product_type' => 'pool']);
        $one = $p('CMUG-WHT-1', 'Enamel Camping Mug with Lid Pack of 1 White'); $two = $p('CMUG-WHT-2', 'Enamel Camping Mug with Lid Pack of 2 White'); $p('CMUG-BLU-1', 'Enamel Camping Mug with Lid Pack of 1 Blue'); $asin = $p('ZZ-LISTED-9', 'Quite another name');
        $branch = (int) DB::table('t_branches')->where('fk_id_ent', 1)->value('id') ?: $f('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'PR shop', 'f_active' => 1]); $f('t_product_listings', ['fk_id_branch' => $branch, 'fk_id_product' => $asin, 'asin' => 'B0TEST0009']);
        $sup = $f('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_code' => 'S-PR2', 'supplier_name' => 'Sample Kettle Factory', 'f_active' => 1]); $cy = $f('t_src_cycles', ['fk_id_ent' => 1, 'cycle_code' => 'CYC-PR2', 'product_name' => 'Mug', 'status' => 'OPEN', 'f_active' => 1]);
        $f('t_src_po', ['fk_id_ent' => 1, 'po_code' => 'PO-PR-9', 'po_number' => 'PO-PR-9', 'po_date' => '2026-05-01', 'fk_id_cycle' => $cy, 'fk_id_supplier' => $sup, 'po_total' => 7777, 'status' => 'CONFIRMED', 'f_active' => 1, 'notes' => 'Order ref: OLD-20250101001']);
        $rows = $this->invoice('TST-20260202002'); $rows[5][6] = 'USD'; $rows[7][2] = 'Camping Mug - Pack of 2 - White'; $rows[7][1] = null; $rows[7][3] = null; $rows[8][1] = 'B0TEST0009';
        $x = $this->post('/api/intake', ['files' => [UploadedFile::fake()->createWithContent('ci2.xlsx', file_get_contents($this->book($rows, 'x', [], ['Instructions' => [['Our order OLD-20250101001 shows how to fill it']]])))]])->assertOk()->json('items.0');
        $d = $this->getJson('/api/intake/' . $x['id'] . '/desk')->assertOk()->json();
        $this->assertNull($d['po'], 'a number in the example sheet is not this paper\'s'); $this->assertStringNotContainsString('PO-PR-9', json_encode($x['proposals'])); $this->assertStringNotContainsString('£', json_encode($d['targets'], JSON_UNESCAPED_UNICODE));
        $this->assertSame([$asin, true], [$d['lines'][1]['product'], $d['lines'][1]['sure']], 'its ASIN is on our listing'); $this->assertNull($d['lines'][0]['product'], 'words alone do not fill it');
        $this->assertSame('CMUG-WHT-2', $d['lines'][0]['maybe'][0]['sku']); $this->assertNotContains('CMUG-WHT-1', array_column($d['lines'][0]['maybe'], 'sku'), 'another pack is another product'); $this->assertNotContains('CMUG-BLU-1', array_column($d['lines'][0]['maybe'], 'sku'));
        if (! DB::table('pc_ventures')->where('fk_id_ent', 1)->whereNotNull('opening_cash_p')->exists()) DB::table('pc_ventures')->insert(RecordService::fillNotNull('pc_ventures', ['fk_id_ent' => 1, 'name' => 'Test pool', 'opening_cash_p' => 0]));
        $q = $this->post('/api/intake', ['files' => [UploadedFile::fake()->createWithContent('info.xlsx', file_get_contents($this->book([['Product Info'], ['Product Name', 'Required QTY', 'Total Carton', 'Units Per Master Carton:'], ['Mug', 2100, 35, 60], ['total', 2100, 35, null]])))]])->json('items.0.id');
        $q = $this->getJson('/api/intake/' . $q . '/desk')->json(); $this->assertSame('Product information', $q['kind']); $this->assertStringNotContainsString('pool cash', json_encode($q['targets']), 'pieces are never money');
        $q = $this->post('/api/intake', ['files' => [UploadedFile::fake()->createWithContent('pl.xlsx', file_get_contents($this->book([['PACKING LIST'], ['Dimension', 'CTNS', 'PCS/CTN', 'COLOR'], ['S', 2, 40, 'RED'], ['TOTAL', 2, 80]])))]])->json('items.0.id'); $this->assertEquals(80, $this->getJson('/api/intake/' . $q . '/desk')->json('lines.0.qty'), '2 cartons of 40');
        // chosen once: it comes by itself on the next paper of this supplier
        $L = $d['lines']; $L[0]['sku'] = 'CMUG-WHT-2'; $this->postJson('/api/intake/' . $x['id'] . '/desk', ['supplier' => $sup, 'lines' => $L])->assertOk();
        $rows[3][6] = 'x'; $rows[2][6] = 'TST-20260303003'; $y = $this->post('/api/intake', ['files' => [UploadedFile::fake()->createWithContent('ci3.xlsx', file_get_contents($this->book($rows, 'x')))]])->json('items.0');
        $d = $this->getJson('/api/intake/' . $y['id'] . '/desk')->json(); $this->assertSame([$two, true], [$d['lines'][0]['product'], $d['lines'][0]['sure']]); $this->assertNotSame($one, $two);
        // the right number but another total: said, never chosen
        $rows[2][6] = 'OLD-20250101001'; $z = $this->post('/api/intake', ['files' => [UploadedFile::fake()->createWithContent('ci4.xlsx', file_get_contents($this->book($rows, 'x')))]])->json('items.0');
        $d = $this->getJson('/api/intake/' . $z['id'] . '/desk')->json(); $this->assertSame('NEW', $z['status']); $this->assertNull($d['po']); $this->assertStringContainsString('also on PO-PR-9', implode(' ', array_column($d['checks'], 'text')));
    }
}
