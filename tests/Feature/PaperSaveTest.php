<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\Fx;
use App\Services\PaperRead;
use App\Services\RecordService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/** Owner 24-12: one Save for a paper – order, shipment, cartons and the paper together, one Undo. All names and figures are made up. */
class PaperSaveTest extends TestCase
{
    private int $sup; private int $a; private int $b;

    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    private function up(array $rows): int
    {
        $b = new Spreadsheet(); $b->getActiveSheet()->fromArray($rows, null, 'A1', true); $f = tempnam(sys_get_temp_dir(), 'ps') . '.xlsx'; (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($b))->save($f);
        return (int) $this->post('/api/intake', ['files' => [UploadedFile::fake()->createWithContent('paper' . random_int(1, 99999) . '.xlsx', file_get_contents($f))]])->assertOk()->json('items.0.id');
    }

    private function begin(): void
    {
        Storage::fake('local'); $this->actingAs($this->owner); Context::set(1, $this->owner->id); Fx::set('CNY', '2026-01-01', 0.11); \App\Services\BuyingService::currencyId('CNY');
        $this->sup = $this->f('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_code' => 'S-PS', 'supplier_name' => 'Sample Kettle Factory', 'f_active' => 1]);
        $p = fn (string $s, string $n) => $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => $s, 'product_name_vendor' => $n, 'stock' => 0, 'f_active' => 1, 'e_product_type' => 'pool']); $this->a = $p('PSMUG-WHT-1', 'Enamel mug one'); $this->b = $p('PSMUG-BLU-2', 'Enamel mug two');
    }

    /** goods 960 + 540, fee 4 % under them: 1,560 */
    private function invoice(string $no = 'TST-PS-1', float $bal = 1110, string $kind = 'COMMERCIAL INVOICE'): array
    {
        return [[$kind], ['SUPPLIER (Seller)', null, null, null, null, 'INVOICE DETAILS'], ['Company', 'Sample Kettle Factory', null, null, null, 'Invoice No.', $no], [null, null, null, null, null, 'Invoice Date', '2026-05-12'], [null, null, null, null, null, 'Currency', 'RMB'],
            ['Carton No.', 'Seller SKU', 'Product Title', 'Colour', 'Cartons', 'Units / Carton', 'Total Units', 'Unit Price', 'Amount', 'Carton size', 'G.W/CTN'], [1, 'PSMUG-WHT-1', 'Enamel mug', 'White', 2, 60, 120, 8, 960, '40*30*20cm', 9.5], [2, 'PSMUG-BLU-2', 'Enamel mug', 'Blue', 1, 36, 36, 15, 540, '400*300*250', 8],
            ['GOODS SUBTOTAL', null, null, null, 3, null, 156, null, 1500], ['Deposit', null, 450, null, null, 'Service Fee %', null, 0.04, 60], ['Balance', null, $bal, null, null, 'TOTAL INVOICE VALUE (RMB)', null, null, 1560]];
    }

    /** What is alive in every table that counts – to compare before and after an Undo. */
    private function alive(): array
    {
        $o = []; $skip = ['sys_audit_log', 'sys_undo', 'sys_events', 'mo_intake', 'sys_documents', 'sys_numbering', 'sys_search_index', 'task_history', 'cache', 'sessions', 'jobs', 'sys_sequences', 'cat_doc_types', 'sys_learned_choices'];      // numbers used and habits learnt stay; the supplier habit is compared below
        foreach (DB::table('information_schema.tables')->where('table_schema', DB::getDatabaseName())->where('table_type', 'BASE TABLE')->pluck('table_name') as $t) { if (in_array($t, $skip, true)) continue;
            $act = \App\Services\Registry::hasColumn($t, 'f_active'); $q = DB::table($t); if ($act) $q->where('f_active', 1); if ($t === 'tasks') $q->whereNotIn('status', ['CANCELLED']); $o[$t] = $q->count(); }
        $o['products'] = DB::table('t_product_vendors')->orderBy('id')->get(['id', 'units_per_carton', 'carton_l', 'carton_w', 'carton_h', 'carton_gross_weight', 'carton_cbm', 'fk_id_default_supplier'])->toJson(); $o['pos'] = DB::table('t_src_po')->where('f_active', 1)->orderBy('id')->get(['id', 'status', 'po_total'])->toJson();
        $o['learn'] = DB::table('sys_learned_choices')->where('context', 'po.supplier')->orderBy('id')->get(['input_key', 'times'])->toJson(); return $o;
    }

    public function test_one_save_makes_order_shipment_and_cartons_to_the_penny_and_one_undo_takes_all_back(): void
    {
        $this->begin(); $id = $this->up($this->invoice()); $u = "/api/intake/$id/all"; $before = $this->alive();
        $p = $this->getJson($u)->assertOk()->json(); $st = array_column($p['steps'], null, 'key'); $this->assertSame($before, $this->alive(), 'looking makes nothing');
        $this->assertSame([true, true, true, false], [$st['order']['can'], $st['order']['on'], $st['ship']['can'], $st['ship']['on']], json_encode($st)); $this->assertStringContainsString('1,560.00 = £171.60', $st['order']['say'][1]); $this->assertStringContainsString('fee under the goods, 60.00', $st['order']['say'][1]);
        $this->assertStringContainsString('3 cartons · 27 kg · 0.078 m³', implode(' ', $st['ship']['say'])); $this->assertCount(2, $st['cartons']['rows']);
        $this->postJson($u, ['sign' => 'x', 'order' => true])->assertStatus(422); $this->assertSame($before, $this->alive());
        $r = $this->postJson($u, ['sign' => $p['sign'], 'order' => true, 'ship' => true, 'cartons' => [$this->a, $this->b]])->assertOk()->json(); $po = DB::table('t_src_po')->where('id', $r['po'])->first();
        $this->assertEquals([1560.0, '2026-05-12', $this->sup, 0.11, 'SHIPPED'], [(float) $po->po_total, $po->po_date, $po->fk_id_supplier, (float) $po->exchange_rate, $po->status]);
        $this->assertEquals([['PRODUCT', 960], ['PRODUCT', 540], ['FEE', 60]], DB::table('t_src_po_lines')->where('fk_id_po', $po->id)->orderBy('id')->get()->map(fn ($l) => [$l->line_type, (float) $l->line_total])->all());
        $this->assertEquals([450, 1110], DB::table('t_src_payment_terms')->where('fk_id_po', $po->id)->orderBy('term_no')->pluck('planned_amount')->map(fn ($x) => (float) $x)->all()); $this->assertSame(0, DB::table('t_src_payments')->where('fk_id_po', $po->id)->count(), 'nothing is paid');
        $s = DB::table('t_src_shipments')->where('fk_id_po', $po->id)->first(); $this->assertEquals([156, 3, 27, 0.078], [(float) $s->planned_qty, (float) $s->planned_cartons, (float) $s->total_gross_weight, (float) $s->total_cbm]);
        $x = DB::table('t_product_vendors')->where('id', $this->b)->first(); $this->assertEquals([36, 40, 30, 25, 8], [(float) $x->units_per_carton, (float) $x->carton_l, (float) $x->carton_w, (float) $x->carton_h, (float) $x->carton_gross_weight], 'mm are turned into cm');
        $this->assertSame('DONE', DB::table('mo_intake')->where('id', $id)->value('status')); $this->assertSame(2, DB::table('sys_document_links')->where('fk_id_document', $r['document'])->count(), 'on the order and on the shipment');
        $this->postJson($u, ['sign' => $p['sign'], 'order' => true])->assertStatus(422); $this->assertSame(1, DB::table('t_src_po')->where('fk_id_supplier', $this->sup)->count(), 'pressed twice = once');
        $this->postJson('/api/undo/' . $r['undo']['id'])->assertOk(); $this->assertSame($before, $this->alive(), 'one Undo and everything is as before'); $this->assertSame('NEW', DB::table('mo_intake')->where('id', $id)->value('status'));
        // and it can be saved again afterwards
        $p = $this->getJson($u)->json(); $this->assertTrue($p['steps'][0]['can'], json_encode($p)); $r = $this->postJson($u, ['sign' => $p['sign'], 'order' => true])->assertOk()->json();
        $this->f('t_src_payments', ['fk_id_ent' => 1, 'fk_id_po' => $r['po'], 'fk_id_cycle' => $r['made']['cycle'], 'payment_amount' => 1, 'f_active' => 1]);
        $this->assertStringContainsString('a payment', $this->postJson('/api/undo/' . $r['undo']['id'])->assertStatus(422)->json('message'));
    }

    public function test_nothing_is_made_from_a_guess_and_the_same_order_is_never_made_twice(): void
    {
        $this->begin(); $order = fn (int $id, string $q = '') => array_column($this->getJson("/api/intake/$id/all$q")->assertOk()->json('steps'), null, 'key')['order'];
        $rows = $this->invoice('TST-PS-2'); $rows[6][1] = 'UNKNOWN'; $o = $order($this->up($rows)); $this->assertFalse($o['can']); $this->assertStringContainsString('1 line(s) have no product', $o['why']);
        $rows = $this->invoice('TST-PS-31'); $rows[7][4] = 0; $rows[7][6] = 0; $rows[7][8] = 0; $rows[8] = ['GOODS SUBTOTAL', null, null, null, 2, null, 120, null, 960]; $rows[9][8] = 38.4; $rows[10][8] = 998.4; $rows[4] = ['BUYER (Bill To)']; array_splice($rows, 5, 0, [['Company', 'Another Buyer Limited']]); $id = $this->up($rows); $st = array_column($this->getJson("/api/intake/$id/all")->json('steps'), null, 'key'); $this->assertCount(1, $st['cartons']['rows']); $this->assertSame([], $st['cartons']['say'], 'an empty line says nothing'); $this->assertNull($st['order']['company']['value']); $this->assertStringContainsString('Another Buyer Limited”, which is not in our list', $st['order']['company']['why']);
        $co = $this->f('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Another Buyer Ltd', 'registration_no' => '1', 'f_active' => 1]); $p = $this->getJson("/api/intake/$id/all")->json(); $this->assertSame($co, $p['steps'][0]['company']['value'], 'Ltd = Limited'); $this->assertCount(1, array_filter($p['steps'][0]['company']['options'], fn ($o) => $o['id'] === $co));
        $this->postJson("/api/intake/$id/all", ['sign' => $p['sign'], 'order' => true, 'company' => 999999])->assertStatus(422); $r = $this->postJson("/api/intake/$id/all", ['sign' => $p['sign'], 'order' => true, 'company' => $co])->assertOk()->json(); $this->assertEquals($co, DB::table('t_src_po')->where('id', $r['po'])->value('fk_id_company_house')); $this->postJson('/api/undo/' . $r['undo']['id'])->assertOk();
        $rows = $this->invoice('TST-PS-3'); $rows[2][1] = 'Nobody We Know'; $this->assertStringContainsString('Pick the supplier', $order($this->up($rows))['why']);
        $id = $this->up($this->invoice('TST-PS-4')); $L = $this->getJson("/api/intake/$id/desk")->json('lines'); $L[0]['qty'] = 100; $L[0]['amount'] = 800; $this->postJson("/api/intake/$id/desk", ['lines' => $L])->assertOk(); $this->assertStringContainsString('the total says 1,560.00', $order($id)['why']);
        $L[0]['qty'] = 120; $L[0]['amount'] = 960; $L[0]['sure'] = false; $this->postJson("/api/intake/$id/desk", ['lines' => $L])->assertOk(); $this->assertStringContainsString('only a guess', $order($id)['why'], 'a guess stays a guess until a person says right');
        $L[0]['sure'] = true; $this->postJson("/api/intake/$id/desk", ['lines' => $L])->assertOk(); $p = $this->getJson("/api/intake/$id/all")->json(); $this->postJson("/api/intake/$id/all", ['sign' => $p['sign'], 'order' => true])->assertOk();
        $rows = $this->invoice('TST-PS-4'); $rows[0][1] = 'again'; $id = $this->up($rows); $facts = $this->getJson("/api/intake/$id/desk")->json(); if ($facts['po']) $this->assertSame(1, DB::table('t_src_po')->where('fk_id_supplier', $this->sup)->count()); else $this->assertStringContainsString('already order', $order($id, '?other=1')['why']);
        $rows = $this->invoice('TST-PS-5'); $id = $this->up($rows); $this->assertFalse($order($id)['can'], 'the same total is asked first'); $this->assertStringContainsString('same total', $order($id)['ask']); $this->assertTrue($order($id, '?other=1')['can']);
        $id = $this->up($this->invoice('TST-PS-8')); $M = $this->getJson("/api/intake/$id/desk")->json('lines'); $M[] = ['desc' => 'Label refund', 'qty' => 0, 'rate' => 0, 'amount' => -5, 'fee' => true]; $this->postJson("/api/intake/$id/desk", ['lines' => $M])->assertOk(); $this->assertStringContainsString('Money taken off', $order($id, '?other=1')['why']);
        $rows = $this->invoice('TST-PS-6', 600); $id = $this->up($rows); $this->assertStringContainsString('second payment 510.00, balance 600.00', implode(' ', $order($id, '?other=1')['say']));
        $p = $this->getJson("/api/intake/$id/all?other=1")->json(); $r = $this->postJson("/api/intake/$id/all", ['sign' => $p['sign'], 'other' => 1, 'order' => true])->assertOk()->json(); $this->assertEquals([450, 510, 600], DB::table('t_src_payment_terms')->where('fk_id_po', $r['po'])->orderBy('term_no')->pluck('planned_amount')->map(fn ($x) => (float) $x)->all());
        $id = $this->up($this->invoice('TST-PS-9', 1400)); $this->assertStringContainsString('do not fit', implode(' ', $order($id, '?other=1')['say']), 'more than the total: no plan');
    }

    public function test_a_packing_list_ships_the_chosen_order_and_other_carton_figures_need_their_own_tick(): void
    {
        $this->begin(); DB::table('t_product_vendors')->where('id', $this->a)->update(['units_per_carton' => 50]);
        $id = $this->up($this->invoice('TST-PS-7')); $p = $this->getJson("/api/intake/$id/all")->json(); $rows = array_column($p['steps'], null, 'key')['cartons']['rows']; $this->assertSame([false, true], array_column($rows, 'on')); $this->assertStringContainsString('50 → 60', $rows[0]['text']);
        $po = $this->postJson("/api/intake/$id/all", ['sign' => $p['sign'], 'order' => true])->assertOk()->json('po');
        $pl = [['PACKING LIST'], ['Dimension', 'carton size', 'G.W/CTN', 'CTNS', 'PCS/CTN', 'COLOR'], ['S', '40*30*20cm', 9.5, 2, 60, 'RED'], ['L', '40*30*20cm', 9, 1, 36, 'BLUE'], ['TOTAL', null, 28, 3, 156]]; $id = $this->up($pl);
        $ship = fn (int $id) => array_column($this->getJson("/api/intake/$id/all")->json('steps'), null, 'key')['ship']; $this->assertFalse($ship($id)['can'], 'no order chosen');
        $this->postJson("/api/intake/$id/desk", ['picks' => ['po' => $po]])->assertOk(); $this->assertTrue($ship($id)['on'], json_encode($ship($id))); $before = $this->alive(); $p = $this->getJson("/api/intake/$id/all")->json();
        $r = $this->postJson("/api/intake/$id/all", ['sign' => $p['sign'], 'ship' => true])->assertOk()->json(); $this->assertEquals([156, 3], array_values((array) DB::table('t_src_shipments')->where('id', $r['made']['ship'])->first(['planned_qty', 'planned_cartons'])));
        $this->postJson('/api/undo/' . $r['undo']['id'])->assertOk(); $this->assertSame($before, $this->alive(), 'the order is CONFIRMED again, the shipment gone');
        $pl[3][4] = 40; $pl[4][4] = 160; $pl[4][2] = 28.1; $id = $this->up($pl); $this->postJson("/api/intake/$id/desk", ['picks' => ['po' => $po]])->assertOk(); $this->assertStringContainsString('160 pieces are not the 156', $ship($id)['why']);
    }

    /** Owner 24-12 03:05: what is not read is filled by hand in the same place, with everything the tool offers – and nothing typed is lost. */
    public function test_what_the_paper_does_not_say_is_filled_by_hand_and_nothing_typed_is_lost(): void
    {
        $this->begin(); $id = (int) $this->post('/api/intake', ['files' => [UploadedFile::fake()->createWithContent('photo.txt', 'cannot be read')]])->json('items.0.id'); $u = "/api/intake/$id"; $learnt = DB::table('sys_learned_choices')->count();
        $line = fn (int $p, float $q, float $r, array $m = []) => $m + ['desc' => 'typed', 'product' => $p, 'qty' => $q, 'rate' => $r, 'amount' => $q * $r, 'sure' => true];
        $body = ['kind' => 'Commercial invoice', 'supplier' => $this->sup, 'fields' => ['invoice_no' => 'HAND-1', 'date' => '2020-02-03', 'currency' => 'CNY', 'total' => '1055'], 'extra' => [['Container Number', 'ABCU1234567'], ['HS code', '9603'], ['', '']],
            'lines' => [$line($this->a, 100, 5), $line($this->b, 50, 10), ['desc' => 'Inspection', 'qty' => 0, 'rate' => 0, 'amount' => 80, 'fee' => true], ['desc' => 'Refund', 'qty' => 0, 'rate' => 0, 'amount' => -25, 'fee' => true]]];
        $this->postJson("$u/desk", $body + ['draft' => 1])->assertOk()->assertExactJson(['ok' => true]); $this->assertSame($learnt, DB::table('sys_learned_choices')->count(), 'half-typed words are not learnt');
        $d = $this->getJson("$u/desk")->json(); $this->assertSame([['Container Number', 'ABCU1234567'], ['HS code', '9603']], $d['extra'], 'closed without saving: all of it is still there'); $this->assertSame(['HAND-1', 4, 'Commercial invoice'], [$d['fields']['invoice_no']['value'], count($d['lines']), $d['kind']]);
        $this->postJson("$u/desk", ['draft' => 1, 'win' => ['shipx' => ['etd' => '2020-02-10']]])->assertOk(); $this->assertCount(2, $this->getJson("$u/desk")->json('extra'));
        // no rate for that old day: typed here
        $p = $this->getJson("$u/all")->json(); $o = $p['steps'][0]; $this->assertSame('2020-02-10', $p['win']['shipx']['etd']); $this->assertTrue($o['rate']['need']); $this->assertFalse($o['can']);
        $p = $this->getJson("$u/all?rate=0.12")->json(); $st = array_column($p['steps'], null, 'key'); $this->assertTrue($st['order']['can'], json_encode($st['order'])); $this->assertStringContainsString('25.00 taken off comes out of “Inspection', $st['order']['say'][1]);
        $this->assertSame('ABCU1234567', array_column($st['ship']['boxes'], 'value', 'k')['container_number'], 'a box made by hand goes to its own place in the shipment'); $this->assertSame([null, null], array_column($st['cartons']['rows'], 'v')); $before = $this->alive();
        $go = fn (array $x) => $this->postJson("$u/all", $x + ['sign' => $p['sign'], 'rate' => 0.12, 'order' => true, 'ship' => true]);
        $S = fn (float $b) => [['name' => 'First', 'amount' => 300, 'due' => '2020-02-04'], ['name' => 'Before loading', 'amount' => 355, 'due' => ''], ['name' => 'Last', 'amount' => $b, 'due' => '2020-05-01']]; $C = [['product' => $this->a, 'units_per_carton' => 20, 'carton_l' => 50, 'carton_w' => '40.5', 'carton_h' => 30, 'carton_gross_weight' => '']];
        $this->assertStringContainsString('1,054.00, the order is 1,055.00', $go(['stages' => $S(399)])->assertStatus(422)->json('message')); $go(['stages' => $S(400), 'shipx' => ['etd' => '2020-13-01']])->assertStatus(422); $go(['stages' => $S(400), 'shipx' => ['etd' => '2020-03-01', 'eta' => '2020-02-01']])->assertStatus(422); $go(['cartons' => [['product' => $this->a, 'units_per_carton' => '2.5']]])->assertStatus(422);
        $this->assertSame($before, $this->alive(), 'a wrong figure = nothing at all is made');
        $r = $go(['stages' => $S(400), 'shipx' => ['etd' => '2020-02-10', 'container_number' => 'ABCU1234567', 'total_cbm' => '1.5', 'status' => 'X'], 'orderx' => ['expected_ready' => '2020-02-09', 'notes' => 'fragile'], 'cartons' => $C])->assertOk()->json();
        $po = DB::table('t_src_po')->where('id', $r['po'])->first(); $this->assertEquals([1055, 0.12, '2020-02-09'], [(float) $po->po_total, (float) $po->exchange_rate, $po->expected_production_date]); foreach (['HS code: 9603', 'fragile', 'HAND-1'] as $x) $this->assertStringContainsString($x, $po->notes);
        $this->assertEquals([['First', 300, '2020-02-04'], ['Before loading', 355, null], ['Last', 400, '2020-05-01']], DB::table('t_src_payment_terms')->where('fk_id_po', $po->id)->orderBy('term_no')->get()->map(fn ($t) => [$t->milestone, (float) $t->planned_amount, $t->due_date])->all());
        $s = DB::table('t_src_shipments')->where('id', $r['made']['ship'])->first(); $this->assertEquals(['2020-02-10', 'ABCU1234567', 1.5, 'IN_TRANSIT'], [$s->etd, $s->container_number, (float) $s->total_cbm, $s->status], 'only the offered boxes');
        $x = DB::table('t_product_vendors')->where('id', $this->a)->first(); $this->assertEquals([20, 50, 40.5, 30, 0], [(float) $x->units_per_carton, (float) $x->carton_l, (float) $x->carton_w, (float) $x->carton_h, (float) $x->carton_gross_weight]); $this->assertStringContainsString('HS code: 9603', DB::table('sys_documents')->where('id', $r['document'])->value('notes'));
        $this->postJson('/api/undo/' . $r['undo']['id'])->assertOk(); $this->assertSame($before, $this->alive()); $this->assertCount(4, $this->getJson("$u/desk")->json('lines'), 'after the Undo the typed work is still on the paper');
    }

    public function test_a_paper_brought_from_an_order_waits_for_its_window_with_that_order_chosen(): void
    {
        $this->begin(); $po = $this->f('t_src_po', ['fk_id_ent' => 1, 'po_code' => 'PO-CTX', 'po_number' => 'PO-CTX', 'po_date' => '2026-05-01', 'fk_id_supplier' => $this->sup, 'po_total' => 9, 'status' => 'CONFIRMED', 'f_active' => 1]);
        $b = new Spreadsheet(); $b->getActiveSheet()->fromArray($this->invoice('TST-CTX'), null, 'A1', true); $f = tempnam(sys_get_temp_dir(), 'ps') . '.xlsx'; (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($b))->save($f);
        $x = $this->post('/api/intake', ['files' => [UploadedFile::fake()->createWithContent('ci.xlsx', file_get_contents($f))], 'ctx_entity' => 't_src_po', 'ctx_id' => $po])->assertOk()->json('items.0');
        $this->assertSame(['NEW', 'Commercial invoice'], [$x['status'], $x['facts']['kind']]); $this->assertArrayNotHasKey('auto', $x); $d = $this->getJson('/api/intake/' . $x['id'] . '/desk')->json(); $this->assertSame([$po, 'you brought it from this order'], [$d['po']['id'], $d['po']['why']]);
    }

    public function test_the_carton_size_is_taken_only_from_a_carton_heading(): void
    {
        $g = [['Product Info', null, null, null, null, null, null, null, null, null, null], [null, null, 'Product Dimensions', 'Packing Dimensions', null, null, 'Total Carton', 'Units Per Master Carton:', 'Master Carton Dimensions:', null, null, 'GW/ Carton'], ['Product Name', 'Required QTY', 'Dimension/Size', 'L', 'W', 'H', null, null, 'L', 'W', 'H', 'KGS'], ['Mug', 120, '9*9*9', 10, 11, 12, 2, 60, 48, 44, 36, 18.5]];
        $l = PaperRead::table($g, '')['lines'][0]; $this->assertEquals([[48, 44, 36], 18.5], [$l['box'], $l['gwc']]);
        $g[1][8] = 'Something'; $this->assertNull(PaperRead::table($g, '')['lines'][0]['box']);
    }
}
