<?php

namespace Tests\Feature;

use App\Services\Payroll;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 17-12: team pay – contract model, shop costs and who bears them, a minus shop carried and taken from the next months first, recovery cap, Off/On works the open month out again, approve → payable. */
class PayrollTest extends TestCase
{
    private int $mp; private int $shop; private int $va; private int $job; private int $usd; private int $pkr;

    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function cur(string $c): int { return (int) (DB::table('cat_currency')->where('currency_code', $c)->value('id') ?: $this->f('cat_currency', ['currency_code' => $c, 'currency_name' => $c])); }
    private function item(string $code): int { return (int) DB::table('pay_items')->where('code', $code)->value('id'); }

    private function world(array $job = []): void
    {
        $this->actingAs($this->owner);
        $this->usd = $this->cur('USD'); $this->pkr = $this->cur('PKR');
        foreach (['USD' => 0.8, 'PKR' => 0.0028] as $c => $r) DB::table('fin_fx_rates')->insert(RecordService::fillNotNull('fin_fx_rates', ['currency' => $c, 'rate_date' => '2026-01-01', 'rate_to_gbp' => $r]));
        $this->mp = $this->f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'Etsy', 'marketplace_descr' => 'Etsy', 'f_active' => 1]);
        $this->va = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => 'VA-9', 'first_name' => 'Maha', 'sur_name' => 'Test', 'f_active' => 1]);
        $this->shop = $this->f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $this->mp, 'shop_no' => '261', 'shop_name' => 'Rainbow', 'iso_branch' => 'R1', 'f_active' => 1, 'fk_id_seller' => $this->va, 'fk_id_payout_currency' => $this->usd]);
        $this->job = $this->f('t_account_job_history', $job + ['fk_id_account' => $this->va, 'fk_id_marketplace' => $this->mp, 'fk_id_branch' => $this->shop, 'd_job_start_date' => '2025-01-01', 'share_percentage' => 50, 'fk_id_currency' => $this->pkr, 'payout_rate' => 235, 'pay_model' => 'PROFIT_SHARE', 'f_active' => 1]);
        foreach (['AMAZON_PRIME' => 4.5, 'IPBURGER' => 6, 'ADMIN_FEE' => 10] as $c => $a) $this->f('pay_standing', ['fk_id_ent' => 1, 'fk_id_pay_item' => $this->item($c), 'fk_id_branch' => $this->shop, 'amount' => $a, 'f_active' => 1]);
    }

    private function statement(string $ym, float $profit, float $pct = 50): void
    {
        $this->f('va_statements', ['fk_id_ent' => 1, 'fk_id_branch' => $this->shop, 'fk_id_va' => $this->va, 'period_month' => $ym . '-01', 'version_no' => 1, 'sale_total' => $profit * 3, 'buy_total' => $profit * 2, 'fee_total' => 0, 'expenses' => 0,
            'profit' => $profit, 'after_fee_profit' => $profit, 'va_share_pct' => $pct, 'va_share_amount' => round($profit * $pct / 100, 2), 'net_to_store' => 0, 'status' => 'APPROVED', 'created_at' => now()]);
    }

    public function test_share_costs_on_the_va_and_a_minus_month_taken_from_the_next_month_first(): void
    {
        $this->world();
        // Sep: profit 200 → share 100 $ × 235 = 23,500; costs 20.5 $ × 235 = 4,817.50 come off the VA (the old sheet)
        $this->statement('2026-09', 200); $s = Payroll::slip(1, $this->va, '2026-09');
        $this->assertSame(['PKR', 23500.0, 4817.5, 18682.5, 0.0], [$s['pay_currency'], $s['earnings'], $s['deductions'], $s['net_pay'], $s['carry_out']]);
        $this->assertSame(['VA_SHARE', 'AMAZON_PRIME', 'IPBURGER', 'ADMIN_FEE'], array_column($s['lines'], 'item_code'));
        Payroll::run('2026-09', $this->owner);
        // Oct: profit 0 → the costs make the shop minus 4,817.50; nothing paid; the minus is carried to the shop's next month
        $this->statement('2026-10', 0); $s = Payroll::slip(1, $this->va, '2026-10');
        $this->assertSame([0.0, 4817.5], [$s['net_pay'], $s['carry_out']]); $this->assertStringContainsString("taken from this shop's next months", implode(' ', $s['warnings']));
        Payroll::run('2026-10', $this->owner);
        // Nov: profit 200 → the minus comes off first: 23,500 − 4,817.50 (Nov costs) − 4,817.50 (Oct minus) = 13,865
        $this->statement('2026-11', 200); $s = Payroll::slip(1, $this->va, '2026-11');
        $this->assertSame([13865.0, 0.0], [$s['net_pay'], $s['carry_out']]); $this->assertContains('MINUS_RECOVERY', array_column($s['lines'], 'item_code'));
        $this->assertSame(round(13865 * 0.0028, 2), $s['net_pay_gbp']);
    }

    public function test_who_bears_the_costs_and_the_loss_rule(): void
    {
        $this->world(['cost_bearer' => 'STORE']); $this->statement('2026-09', 0);
        $s = Payroll::slip(1, $this->va, '2026-09'); $this->assertSame([0.0, 0.0, 4817.5], [$s['deductions'], $s['carry_out'], $s['store_bears']]);
        DB::table('t_account_job_history')->where('id', $this->job)->update(['cost_bearer' => 'SHARE']);      // split by the 50 % share
        $s = Payroll::slip(1, $this->va, '2026-09'); $this->assertSame([2408.75, 2408.75], [$s['deductions'], $s['store_bears']]); $this->assertSame(2408.75, $s['carry_out']);
        DB::table('t_account_job_history')->where('id', $this->job)->update(['loss_rule' => 'STORE']);      // a minus month is the store's
        $s = Payroll::slip(1, $this->va, '2026-09'); $this->assertSame([0.0, 0.0, 4817.5], [$s['net_pay'], $s['carry_out'], $s['store_bears']]);
        // salary model: costs default to the store, the salary in its own currency
        DB::table('t_account_job_history')->where('id', $this->job)->update(['pay_model' => 'SALARY', 'salary' => 60000, 'cost_bearer' => null, 'loss_rule' => null]);
        $s = Payroll::slip(1, $this->va, '2026-09'); $this->assertSame([60000.0, 0.0, 60000.0], [$s['earnings'], $s['deductions'], $s['net_pay']]);
    }

    public function test_entries_loans_with_the_cap_and_off_works_the_open_month_out_again(): void
    {
        $this->world(); $this->statement('2026-09', 200);
        $this->f('pay_entries', ['fk_id_ent' => 1, 'fk_id_account' => $this->va, 'fk_id_pay_item' => $this->item('OVERTIME'), 'period_month' => '2026-09-01', 'amount' => 600, 'f_active' => 1]);
        $loan = $this->f('fin_loans', ['company_id' => 1, 'counterparty' => 'Maha', 'direction' => 'GIVEN', 'amount' => 50000, 'currency' => 'PKR', 'start_date' => '2026-08-01', 'balance' => 50000, 'instalment' => 10000, 'is_active' => 1, 'fk_id_account' => $this->va, 'f_payroll' => 1, 'note' => 'Advance']);
        \App\Services\Settings::set('PAY_DEDUCT_CAP_PCT', '30', 1); \App\Services\Settings::flush();
        $s = Payroll::slip(1, $this->va, '2026-09');      // pay before recoveries 23,500 + 600 − 4,817.50 = 19,282.50; 30 % = 5,784.75 < 10,000
        $this->assertSame([5784.75, 13497.75], [$s['recoveries'], $s['net_pay']]); $this->assertStringContainsString('the 30 % cap', implode(' ', $s['warnings']));
        $run = Payroll::run('2026-09', $this->owner)['run'];
        // switch the IPBurger line Off → the open month works itself out again at once
        $ip = (int) DB::table('pay_standing')->where('fk_id_pay_item', $this->item('IPBURGER'))->value('id');
        RecordService::save('pay_standing', ['f_active' => 0], $ip);
        $after = (float) DB::table('pay_slips')->where('fk_id_run', $run)->value('net_pay'); $this->assertSame(round(13497.75 + 1410 * 0.7, 2), $after);      // 6 $ × 235 back, less the 30 % cap that grew with it
        // approve: locked, one payable per person, loan instalment booked, a second run of the month refused
        $a = Payroll::approve($run, $this->owner); $this->assertSame(1, $a['slips']);
        $c = DB::table('fin_cash_commitments')->where('dedupe_key', "PAY:{$this->va}:2026-09")->first(); $this->assertSame(['COMMITTED', 'SALARY_VA', $after], [$c->status, $c->category_code, (float) $c->amount]);
        $this->assertSame(1, DB::table('fin_loan_payments')->where('fk_id_loan', $loan)->count()); $this->assertLessThan(50000, (float) DB::table('fin_loans')->where('id', $loan)->value('balance'));
        try { Payroll::run('2026-09', $this->owner); $this->fail('no error'); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('approved and locked', $e->getMessage()); }
        // hold: not paid until released
        $slip = (int) DB::table('pay_slips')->where('fk_id_run', $run)->value('id');
        try { Payroll::mark($slip, 'HELD', '', $this->owner); $this->fail('no error'); } catch (\InvalidArgumentException $e) { $this->assertSame('Write the reason.', $e->getMessage()); }
        Payroll::mark($slip, 'HELD', 'bank details wrong', $this->owner); $this->assertSame('PLANNED', DB::table('fin_cash_commitments')->where('id', $c->id)->value('status'));
        Payroll::mark($slip, 'WAITING', null, $this->owner); $this->assertSame(['APPROVED', 'COMMITTED'], [DB::table('pay_slips')->where('id', $slip)->value('status'), DB::table('fin_cash_commitments')->where('id', $c->id)->value('status')]);
        // the bank line closes the payable → the slip shows paid
        \App\Services\VaStatements::bankPaid(1, 'SALARY_VA', $this->va, (float) $c->amount_gbp, 77);
        $o = $this->getJson('/api/payroll?month=2026-09')->assertOk()->json(); $this->assertSame(['PAID', 1], [$o['rows'][0]['status'], $o['tiles']['paid']]);
    }

    public function test_a_finance_person_runs_only_the_owner_approves_and_the_screen_api(): void
    {
        $this->world(); $this->statement('2026-09', 200);
        $fin = \App\Models\User::find($this->f('t_users', ['fk_id_ent' => 1, 'login_id' => 'fin@demo.test', 'display_name' => 'F', 'role_code' => 'FINANCE', 'f_active' => 1]));
        $run = Payroll::run('2026-09', $fin)['run'];
        try { Payroll::approve($run, $fin); $this->fail('no error'); } catch (\Throwable $e) { $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e); }
        $this->postJson('/api/payroll/' . $run . '/approve')->assertOk();
        $slip = (int) DB::table('pay_slips')->where('fk_id_run', $run)->value('id');
        $d = $this->getJson('/api/payroll/slip/' . $slip)->assertOk()->json(); $this->assertCount(4, $d['lines']);
        $this->getJson('/api/payroll/preview?person=' . $this->va . '&month=2026-09')->assertOk()->assertJsonPath('net_pay', 18682.5);
        $this->assertTrue(DB::table('sys_registry')->where('form_key', 'pay_entry')->exists()); $this->assertSame(1, DB::table('sidebar_modules')->where('url', '#/payroll')->count());
    }
}
