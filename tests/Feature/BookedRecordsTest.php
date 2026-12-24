<?php

namespace Tests\Feature;

use App\Services\FinanceExtras as Extras;
use App\Services\Ledger;
use App\Services\MoneyService as Money;
use App\Services\PartnerService as Partners;
use App\Services\RecordService;
use App\Services\StockService as Stock;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Audit 24-12: figures in the books / the stock do not change behind their back, and nothing is paid twice. */
class BookedRecordsTest extends TestCase
{
    private int $bank; private int $partner;
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    protected function setUp(): void
    {
        parent::setUp(); $this->actingAs($this->owner);
        $this->bank = Money::createBank(1, ['bank_name' => 'Bank One', 'account_label' => 'Main', 'currency' => 'GBP', 'opening_balance' => 1000, 'opening_date' => '2026-08-01']);
        $this->partner = $this->f('t_account', ['fk_id_ent' => 1, 'first_name' => 'Partner', 'sur_name' => 'One', 'account_code' => 'BR1', 'f_active' => 1]);
    }
    private function rec(string $form, array $v, ?int $id = null) { return $this->postJson("/api/record/$form" . ($id ? "/$id" : ''), ['values' => $v]); }

    public function test_an_expense_on_the_form_is_in_the_books_and_a_correction_reverses_the_old_booking(): void
    {
        $gbp = Money::currencyId('GBP', 1);
        $id = $this->rec('expense', ['date' => '2026-08-05', 'd_expense' => '2026-08-05', 'amount' => 40, 'fk_id_currency' => $gbp, 'category_code' => 'OFFICE', 'fk_id_paid_from' => $this->bank, 'note' => 'Paper'])->assertOk()->json('id');
        $e = DB::table('fin_expenses')->where('id', $id)->first(); $this->assertSame([40.0, 960.0, 40.0], [(float) $e->amount_gbp, Ledger::balance(1, '1000', null, $this->bank), Ledger::balance(1, '6000')], 'the form books it like Money › Add expense');
        $this->rec('fin_expenses', ['amount' => 55], $id)->assertOk();
        $this->assertSame([945.0, 55.0, 3], [Ledger::balance(1, '1000', null, $this->bank), Ledger::balance(1, '6000'), DB::table('gl_journals')->where('source_type', 'EXPENSE')->where('source_id', $id)->count()], 'old booking, its reversal, the right one');
        $this->assertSame('2026-08-05', DB::table('gl_journals')->where('source_type', 'EXPENSE')->where('source_id', $id)->whereNotNull('reverses_id')->value('journal_date'), 'inside its own month');
        $this->rec('fin_expenses', ['note' => 'Paper and ink'], $id)->assertOk(); $this->assertSame(3, DB::table('gl_journals')->where('source_type', 'EXPENSE')->where('source_id', $id)->count(), 'a note books nothing');
        $n = $this->rec('expense', ['d_expense' => '2026-08-06', 'amount' => 9, 'fk_id_currency' => $gbp, 'category_code' => 'OFFICE'])->assertOk()->json('id');
        $this->assertSame([9.0, 0], [(float) DB::table('fin_expenses')->where('id', $n)->value('amount_gbp'), DB::table('gl_journals')->where('source_type', 'EXPENSE')->where('source_id', $n)->count()], 'no bank account: a cost, not a payment');
        DB::table('fin_expenses')->where('id', $id)->update(['fk_id_bank_line' => 5]); $this->rec('fin_expenses', ['amount' => 60], $id)->assertStatus(422);
    }

    public function test_the_opening_balance_of_a_bank_account_corrects_the_books(): void
    {
        $this->rec('fin_bank_account', ['opening_balance' => 1500], $this->bank)->assertOk();
        $this->assertSame([1500.0, 1500.0], [Ledger::balance(1, '1000', null, $this->bank), -Ledger::balance(1, '3000')]);
    }

    public function test_stock_partner_and_matched_bank_figures_change_on_their_own_screen_only(): void
    {
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'BR-1', 'product_name_vendor' => 'x', 'stock' => 0, 'f_active' => 1]); $bin = $this->f('cat_inventory_locations', ['location_name' => 'A-1', 'kind' => 'BIN', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1]);
        Stock::receive(1, [['product' => $p, 'qty' => 10, 'location' => $bin, 'unit_cost' => 4]], 'GRN', 1); $lot = (int) DB::table('fin_lots')->where('fk_id_product', $p)->value('id'); $mv = (int) DB::table('t_stock_movements')->where('fk_id_product', $p)->value('id');
        $cap = Partners::capitalIn(1, $this->partner, 500, $this->bank, '2026-08-03'); $line = $this->f('fin_bank_transactions', ['company_id' => 1, 'bank_account_id' => $this->bank, 'txn_date' => '2026-08-04', 'amount' => -30, 'amount_gbp' => -30, 'currency' => 'GBP', 'description' => 'x', 'match_status' => 'UNMATCHED', 'bank_txn_id' => 'br1']); Money::categorise(1, $line, ['category' => 'OFFICE']);
        $this->rec('fin_lot', ['qty_left' => 99], $lot)->assertStatus(422); $this->rec('fin_lot', ['unit_cost_gbp' => 1], $lot)->assertStatus(422); $this->rec('stock_adjust', ['qty_change' => 77], $mv)->assertStatus(422);
        $this->rec('fin_ledger_entry', ['amount' => 9999], $cap)->assertStatus(422); $this->rec('fin_bank_line', ['amount' => -3], $line)->assertStatus(422); $this->rec('fin_bank_line', ['match_status' => 'UNMATCHED'], $line)->assertStatus(422);
        $this->assertSame([10, 4.0, 10, 500.0, -30.0], [(int) DB::table('fin_lots')->where('id', $lot)->value('qty_left'), (float) DB::table('fin_lots')->where('id', $lot)->value('unit_cost_gbp'), (int) DB::table('t_stock_movements')->where('id', $mv)->value('qty_change'), (float) DB::table('fin_investor_ledger')->where('id', $cap)->value('amount'), (float) DB::table('fin_bank_transactions')->where('id', $line)->value('amount')]);
        $n = DB::table('t_stock_movements')->count(); $this->assertStringContainsString('Adjust stock', json_encode($this->rec('stock_adjust', ['fk_id_product' => $p, 'fk_id_location' => $bin, 'qty_change' => 5])->assertStatus(422)->json())); $this->rec('withdrawal', ['investor_id' => $this->partner, 'amount' => 50])->assertStatus(422);
        $this->assertSame([$n, 0], [DB::table('t_stock_movements')->count(), DB::table('fin_withdrawals')->where('investor_id', $this->partner)->count()]);
        $this->rec('fin_ledger_entry', ['note' => 'First money'], $cap)->assertOk(); $this->assertSame('First money', DB::table('fin_investor_ledger')->where('id', $cap)->value('note'), 'words may be changed');
    }

    public function test_a_second_press_pays_nothing_twice(): void
    {
        $no = function (callable $fn) { try { $fn(); } catch (\InvalidArgumentException|\RuntimeException $e) { $this->addToAssertionCount(1); return; } $this->fail('the second press went through'); };
        $loan = Extras::loanNew(1, ['amount' => 100, 'bank' => $this->bank, 'counterparty' => 'Lender', 'date' => '2026-08-02']); Extras::loanPay(1, $loan, ['principal' => 100, 'date' => '2026-08-10']); $no(fn () => Extras::loanPay(1, $loan, ['principal' => 100, 'date' => '2026-08-10']));
        $other = $this->f('t_account', ['fk_id_ent' => 1, 'first_name' => 'Partner', 'sur_name' => 'Two', 'account_code' => 'BR2', 'f_active' => 1]);
        $call = Extras::callNew(1, ['amount' => 300, 'reason' => 'stock', 'partners' => [$this->partner => 50, $other => 50]]); $ans = (int) DB::table('fin_capital_call_responses')->where('call_id', $call)->where('investor_id', $this->partner)->value('id');
        Extras::callAnswer(1, $ans, 'RECEIVED', null, $this->bank, '2026-08-11'); $no(fn () => Extras::callAnswer(1, $ans, 'RECEIVED', null, $this->bank, '2026-08-11')); $this->assertSame(150.0, Partners::account(1, $this->partner)['capital'], 'the call is still open for the other partner – this one\'s money is in once');
        $j = Ledger::post(1, '2026-08-12', 'TEST', 1, [['account' => '6000', 'debit' => 5], ['account' => '1000', 'credit' => 5, 'ref_id' => $this->bank]]); Ledger::reverse($j); $no(fn () => Ledger::reverse($j));
        $v = $this->f('mo_vat_returns', ['fk_id_ent' => 1, 'period_from' => '2026-04-01', 'period_to' => '2026-06-30', 'box5' => 50, 'status' => 'BOOKED']); Extras::vatPay(1, $v, $this->bank, '2026-08-13'); $no(fn () => Extras::vatPay(1, $v, $this->bank, '2026-08-13'));
    }
}
