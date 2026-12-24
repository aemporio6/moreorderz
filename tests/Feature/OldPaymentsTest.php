<?php

namespace Tests\Feature;

use App\Services\FinanceExtras as F;
use App\Services\Ledger;
use App\Services\MoneyService;
use App\Services\OldPayments;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 24-12 05:50: the old supplier payments go into the books from one (temporary) bank account; a loan can be cancelled. */
class OldPaymentsTest extends TestCase
{
    public function test_books_what_is_right_names_the_rest_and_undoes(): void
    {
        $f = fn ($t, $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); $this->actingAs($this->owner);
        $gbp = \App\Services\BuyingService::currencyId('GBP'); $sup = $f('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_name' => 'Factory A', 'f_active' => 1]);
        $pay = fn ($amt, $base, $day, $cur) => $f('t_src_payments', ['fk_id_ent' => 1, 'payment_code' => null, 'fk_id_supplier' => $sup, 'payment_amount' => $amt, 'base_amount' => $base, 'fk_id_currency' => $cur, 'payment_date' => $day, 'status' => 'Paid', 'f_active' => 1, 'paid_via' => 'BANK', 'fk_id_bank_line' => null]);
        $a = $pay(500, 500, '2025-03-01', $gbp); $b = $pay(200, 0, '2026-10-10', $gbp); $pay(100, 27623, '2026-09-25', $gbp); $pay(100, 100, null, $gbp); $pay(0, 0, '2026-09-25', $gbp);
        DB::table('t_src_payments')->where('id', $a + 3)->update(['payment_date' => null]);

        $x = OldPayments::plan(1); $this->assertSame([2, 3, 700.0], [count($x['book']), count($x['left']), $x['total']]); $this->assertSame(0, DB::table('fin_bank_accounts')->where('company_id', 1)->count(), 'the list writes nothing');
        $this->artisan('mo:book-old-payments', ['--apply' => true])->assertExitCode(0);
        $bank = (int) DB::table('fin_bank_accounts')->where('bank_name', 'Wise')->value('id');
        $this->assertSame([-700.0, 700.0], [Ledger::balance(1, '1000', null, $bank), Ledger::balance(1, '1300', 'PARTY', $sup)]); $this->assertSame(200.0, (float) DB::table('t_src_payments')->where('id', $b)->value('base_amount'));
        $this->assertSame('2025-03-01', substr((string) DB::table('gl_journals')->where('source_type', 'PAYMENT')->where('source_id', $a)->value('journal_date'), 0, 10));
        $this->artisan('mo:book-old-payments', ['--apply' => true])->assertExitCode(1); $this->assertSame(-700.0, Ledger::balance(1, '1000', null, $bank), 'never twice');
        $this->artisan('mo:book-old-payments', ['--undo' => true])->assertExitCode(0); $this->assertSame([0.0, 0.0, 0], [Ledger::balance(1, '1000', null, $bank), Ledger::balance(1, '1300', 'PARTY', $sup), (int) DB::table('fin_bank_accounts')->where('id', $bank)->value('is_active')]);
        $this->assertCount(2, OldPayments::plan(1)['book'], 'after an undo they can be booked again');
    }

    public function test_a_loan_entered_by_mistake_is_cancelled_with_its_payments(): void
    {
        $this->actingAs($this->owner); $bank = MoneyService::createBank(1, ['bank_name' => 'B', 'account_label' => 'M', 'currency' => 'GBP', 'opening_balance' => 1000, 'opening_date' => date('Y-m-01')]);
        $id = F::loanNew(1, ['amount' => 300, 'bank' => $bank, 'counterparty' => 'Lender']); F::loanPay(1, $id, ['principal' => 50, 'interest' => 5]);
        $this->assertSame(1245.0, Ledger::balance(1, '1000', null, $bank));
        $this->postJson("/api/loans/$id/cancel", [])->assertStatus(422); $this->actingAs($this->makeUser('VA'))->postJson("/api/loans/$id/cancel", ['reason' => 'mistake'])->assertStatus(422);
        $this->actingAs($this->owner)->postJson("/api/loans/$id/cancel", ['reason' => 'typed twice'])->assertOk()->assertJsonPath('reversed', 2);
        $this->assertSame([1000.0, 0.0, 0.0], [Ledger::balance(1, '1000', null, $bank), Ledger::balance(1, '2400'), Ledger::balance(1, '6200')]);
        $this->postJson("/api/loans/$id/cancel", ['reason' => 'again'])->assertStatus(422); $this->postJson("/api/loans/$id/pay", ['principal' => 1])->assertStatus(422);
        $this->assertSame('typed twice', $this->getJson('/api/loans')->assertOk()->json('loans.0.cancel_reason'));
    }
}
