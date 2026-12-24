<?php

namespace Tests\Feature;

use App\Services\BuyingService as Buy;
use App\Services\DirectPo;
use App\Services\Ledger;
use App\Services\Merges;
use App\Services\MoneyService;
use App\Services\RecordService;
use App\Services\StockService as Stock;
use App\Services\SupplierClaims;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Audit 24-12, part 4: goods are received once, a claim is credited once, and a paper that is in the stock or in the books changes only together with them. */
class BuyingDoorsTest extends TestCase
{
    private int $sup; private int $p; private int $wh; private int $bank;

    protected function setUp(): void
    {
        parent::setUp(); $this->actingAs($this->owner);
        $f = fn ($t, $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $this->sup = $f('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_name' => 'Factory A', 'f_active' => 1]);
        $this->p = $f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'CUP-1', 'product_name_vendor' => 'Cup', 'stock' => 0, 'f_active' => 1, 'e_product_type' => 'pool']);
        $this->wh = $f('cat_inventory_locations', ['location_name' => 'W', 'kind' => 'WAREHOUSE', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1]);
        $this->bank = MoneyService::createBank(1, ['bank_name' => 'B', 'account_label' => 'M', 'currency' => 'GBP', 'opening_balance' => 1000, 'opening_date' => date('Y-m-01')]);
    }

    /** 100 cups at 2.00, deposit 30 % → [po, terms, line, shipment] */
    private function order(): array
    {
        $po = DirectPo::save(1, ['supplier' => $this->sup, 'currency' => 'GBP', 'date' => date('Y-m-d'), 'deposit_pct' => 30, 'lines' => [['product' => $this->p, 'qty' => 100, 'unit_price' => 2]]])['po'];
        return [$po, DB::table('t_src_payment_terms')->where('fk_id_po', $po)->orderBy('term_no')->pluck('id')->all(), (int) DB::table('t_src_po_lines')->where('fk_id_po', $po)->value('id'), Buy::createShipment(['po' => $po, 'eta' => date('Y-m-d')])];
    }
    private function grn(int $ship, ?array $lines = null): int { return Buy::createGrn(['shipment' => $ship, 'location' => $this->wh, 'date' => date('Y-m-d')] + ($lines ? ['lines' => $lines] : [])); }
    private function refused(callable $f, string $words): void { try { $f(); $this->fail("not refused: $words"); } catch (\InvalidArgumentException|\RuntimeException $e) { $this->assertStringContainsString($words, $e->getMessage()); } }
    private function form(string $table, int $id, array $v) { return $this->postJson('/api/record/' . RecordService::formOfTable($table) . "/$id", ['values' => $v]); }
    private function booksOk(): void { $c = Stock::selfCheck(1); $this->assertSame([0, true], [$c['mismatch'], $c['value_matches_ledger']]); }

    public function test_a_shipment_is_received_once_and_the_rest_may_come_later(): void
    {
        [, , $l, $s] = $this->order(); $this->refused(fn () => $this->grn($s, [['po_line' => $l, 'received' => 1.5]]), 'whole units');
        $g = $this->grn($s, [['po_line' => $l, 'received' => 60, 'missing' => 0]]); Buy::postGrn($g);
        $this->refused(fn () => $this->grn($s, [['po_line' => $l, 'received' => 100]]), 'only 40 can still come');
        Buy::postGrn($this->grn($s)); $this->assertSame([100, -200.0], [Stock::balance($this->p), Ledger::balance(1, '2000')]);
        $this->refused(fn () => $this->grn($s), 'already received'); $this->booksOk();
    }

    public function test_a_claim_is_credited_once_and_missing_units_meet_the_money_paid_ahead(): void
    {
        [$po, $t, $l, $s] = $this->order(); foreach ([[0, 60], [1, 140]] as [$i, $a]) Buy::pay(['term' => $t[$i], 'amount' => $a, 'date' => date('Y-m-d'), 'bank' => $this->bank]);
        $g = $this->grn($s, [['po_line' => $l, 'received' => 90]]); Buy::postGrn($g);
        SupplierClaims::status(1, $g, 'SETTLED', ['settled_as' => 'CREDIT_NOTE']); $a = Ledger::balance(1, '1300') + Ledger::balance(1, '2000');
        $this->refused(fn () => SupplierClaims::status(1, $g, 'SETTLED', ['settled_as' => 'CREDIT_NOTE']), 'already settled');
        $this->assertSame([20.0, 20.0, 1], [round($a, 2), Ledger::balance(1, '1300'), DB::table('gl_journals')->where('source_type', 'SUPPLIER_CLAIM')->count()], 'the supplier owes the 10 missing cups, once'); $this->booksOk();
    }

    public function test_a_posted_receipt_and_its_papers_do_not_change_on_the_plain_form(): void
    {
        [$po, $t, $l, $s] = $this->order(); $g = $this->grn($s);
        $this->form('t_src_grn', $g, ['posting_status' => 'POSTED'])->assertStatus(422); Buy::postGrn($g); $gl = (int) DB::table('t_src_grn_lines')->where('fk_id_grn', $g)->value('id');
        foreach ([['t_src_grn', $g, ['posting_status' => 'DRAFT']], ['t_src_grn', $g, ['f_active' => 0]], ['t_src_grn_lines', $gl, ['received_qty' => 50]], ['t_src_shipments', $s, ['f_active' => 0]], ['t_src_po', $po, ['f_active' => 0]], ['t_src_po_lines', $l, ['qty_ordered' => 50]]] as [$tb, $id, $v]) $this->form($tb, $id, $v)->assertStatus(422);
        $this->form('t_src_grn', $g, ['notes' => 'two boxes were wet'])->assertOk(); $this->booksOk();
    }

    public function test_a_booked_payment_corrected_on_its_form_takes_the_books_along(): void
    {
        [, $t] = $this->order(); $id = Buy::pay(['term' => $t[0], 'amount' => 60, 'date' => date('Y-m-d'), 'bank' => $this->bank]); $b = fn () => [Ledger::balance(1, '1000', null, $this->bank), Ledger::balance(1, '1300', 'PARTY', $this->sup)];
        $this->form('t_src_payments', $id, ['payment_amount' => 45])->assertOk(); $this->assertSame([955.0, 45.0], $b()); $this->assertSame([45.0, 15.0], [(float) DB::table('t_src_payments')->where('id', $id)->value('base_amount'), (float) DB::table('t_src_payment_terms')->where('id', $t[0])->value('remaining_amount')]);
        $this->form('t_src_payments', $id, ['notes' => 'by Wise'])->assertOk(); $this->assertSame(1, DB::table('gl_journals')->where('source_type', 'PAYMENT')->where('source_id', $id)->whereNull('reverses_id')->whereNull('reversed_by_id')->count());
        $this->form('t_src_payments', $id, ['f_active' => 0])->assertOk(); $this->assertSame([1000.0, 0.0], $b());
    }

    public function test_dates_that_cannot_be_right_are_refused(): void
    {
        [, $t] = $this->order(); $pay = fn (string $d) => fn () => Buy::pay(['term' => $t[0], 'amount' => 1, 'date' => $d, 'bank' => $this->bank]);
        $this->refused($pay('2050-01-01'), 'in the future'); $this->refused($pay('1900-01-01'), 'Check the date');
        $this->refused(fn () => DirectPo::save(1, ['supplier' => $this->sup, 'date' => '1900-01-01', 'lines' => [['product' => $this->p, 'qty' => 1, 'unit_price' => 1]]]), 'Check the order date');
    }

    public function test_merged_suppliers_bring_their_open_money_and_a_merge_can_be_undone_and_made_again(): void
    {
        $keep = (int) DB::table('t_src_suppliers')->insertGetId(RecordService::fillNotNull('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_name' => 'Factory A Ltd', 'f_active' => 1]));
        [, $t, , $s] = $this->order(); Buy::pay(['term' => $t[0], 'amount' => 60, 'date' => date('Y-m-d'), 'bank' => $this->bank]); $adv = fn (int $x) => Ledger::balance(1, '1300', 'PARTY', $x);
        $m = Merges::merge('SUPPLIER', $keep, $this->sup, 'same factory'); $this->assertSame([0.0, 60.0], [$adv($this->sup), $adv($keep)]);
        $this->refused(fn () => Merges::merge('SUPPLIER', $keep, $this->sup, 'again'), 'already folded'); $this->refused(fn () => Merges::merge('SUPPLIER', $this->sup, $keep, 'other way'), 'Keep an active one');
        Merges::undo($m['merge']); $this->assertSame([60.0, 0.0], [$adv($this->sup), $adv($keep)]); $this->refused(fn () => Merges::undo($m['merge']), 'Only a merge made by hand');
        Merges::merge('SUPPLIER', $keep, $this->sup, 'same after all'); Buy::postGrn($this->grn($s)); $this->assertSame([0.0, -140.0], [Ledger::balance(1, '1300'), Ledger::balance(1, '2000')], 'the deposit meets the bill of the kept supplier');
    }

    public function test_a_web_page_somebody_put_in_is_dead_and_a_product_takes_no_minus(): void
    {
        $go = fn (string $type) => (new \App\Http\Middleware\SafeHeaders)->handle(\Illuminate\Http\Request::create('/api/x/1/file'), fn () => response('x', 200, ['Content-Type' => $type, 'Content-Disposition' => 'inline']))->headers->get('Content-Security-Policy');
        foreach (['text/html; charset=utf-8', 'image/svg+xml', 'application/xml'] as $t) $this->assertStringStartsWith('sandbox;', (string) $go($t)); foreach (['application/pdf', 'image/png', 'text/csv', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'] as $t) $this->assertNull($go($t));
        $this->form('t_product_vendors', $this->p, ['sale_price' => -5])->assertStatus(422); $this->form('t_product_vendors', $this->p, ['weight' => -1])->assertStatus(422);
    }

    public function test_an_old_order_without_a_rate_counts_in_pounds_not_in_its_own_money(): void
    {
        \App\Services\Fx::set('CNY', '2026-08-01', 0.11); [$po] = $this->order(); $cny = Buy::currencyId('CNY');
        DB::table('t_src_po')->where('id', $po)->update(['exchange_rate' => null, 'fk_id_currency' => $cny, 'po_date' => '2026-08-20']); $this->assertSame(22.0, Buy::dashboard(1)['pay_due_base'], '200 yuan = 22 pounds');
        DB::table('t_src_po')->where('id', $po)->update(['po_date' => '2024-01-01']); $this->assertSame(22.0, Buy::dashboard(1)['pay_due_base'], 'before the first rate: the nearest one');
    }
}
