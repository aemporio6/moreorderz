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
        $this->job = $this->f('t_account_job_history', $job + ['fk_id_account' => $this->va, 'fk_id_marketplace' => $this->mp, 'fk_id_branch' => $this->shop, 'd_job_start_date' => '2026-01-01', 'share_percentage' => 50, 'fk_id_currency' => $this->pkr, 'payout_rate' => 235, 'pay_model' => 'PROFIT_SHARE', 'f_active' => 1]);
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
        DB::table('t_account_job_history')->where('id', $this->job)->update(['d_job_start_date' => '2026-09-16']);      // started in the month: 15 of 30 days
        $s = Payroll::slip(1, $this->va, '2026-09'); $this->assertSame(30000.0, $s['net_pay']); $this->assertStringContainsString('15 of 30 days (16 Sep – 30 Sep)', collect($s['lines'])->firstWhere('item_code', 'SALARY')['label']);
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
        $sl = DB::table('pay_slips')->where('fk_id_run', $run)->first(); $this->assertSame(1, $a['papers']['pdf']); $this->assertFileExists(storage_path('app/' . $sl->pdf_file));      // the paper is made by itself
        $this->assertStringStartsWith('%PDF', $this->get('/api/payroll/slip/' . $sl->id . '/pdf')->assertOk()->getContent());
        $this->postJson('/api/payroll/slip/' . $sl->id . '/send')->assertOk()->assertJsonStructure(['message', 'ways']);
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
        $this->assertTrue(\App\Services\TaskEngine::isOpen('PAY_APPROVE', ['2026-09']));
        $this->postJson('/api/payroll/' . $run . '/approve')->assertOk();
        $card = collect($this->getJson('/api/home')->json('cards'))->firstWhere('label', 'Team pay'); $this->assertNotNull($card);
        $this->assertFalse(\App\Services\TaskEngine::isOpen('PAY_APPROVE', ['2026-09'])); $this->assertTrue(\App\Services\TaskEngine::isOpen('PAY_TO_PAY', ['2026-09']));
        $slip = (int) DB::table('pay_slips')->where('fk_id_run', $run)->value('id');
        $d = $this->getJson('/api/payroll/slip/' . $slip)->assertOk()->json(); $this->assertCount(4, $d['lines']);
        $this->getJson('/api/payroll/preview?person=' . $this->va . '&month=2026-09')->assertOk()->assertJsonPath('net_pay', 18682.5);
        $this->assertSame('#/payroll', \App\Http\Controllers\AppController::routeOf(DB::table('sidebar_modules')->where('module_key', 'M_9_PAYROLL')->first()));
        $this->assertTrue(DB::table('sys_registry')->where('form_key', 'pay_entry')->exists()); $this->assertSame(1, DB::table('sidebar_modules')->where('url', '#/payroll')->count());
    }
    public function test_contracts_screen_saves_a_box_and_off_on_works_the_open_month_again_and_currencies_pinned(): void
    {
        $this->world(); $this->statement('2026-09', 200); $run = Payroll::run('2026-09', $this->owner)['run'];
        $c = $this->getJson('/api/payroll/contracts')->assertOk()->json();
        $this->assertSame(['PKR', 'GBP'], array_values(array_slice(array_column($c['currencies'], 'code'), 0, 2)));
        $row = collect($c['rows'])->firstWhere('id', $this->job); $this->assertSame(['PROFIT_SHARE', 'PKR', 'USD', []], [$row['model_now'], $row['currency_code'], $row['shop_currency'], $row['missing']]);
        $this->postJson('/api/payroll/contracts/' . $this->job, ['field' => 'share_percentage', 'value' => 101])->assertStatus(422);
        $this->postJson('/api/payroll/contracts/' . $this->job, ['field' => 'payout_rate', 'value' => 250])->assertOk();
        $this->assertSame(round(100 * 250 - 20.5 * 250, 2), (float) DB::table('pay_slips')->where('fk_id_run', $run)->value('net_pay'));      // worked out again at the new rate
        $this->postJson('/api/payroll/contracts/' . $this->job, ['field' => 'f_active', 'value' => 0])->assertOk()->assertJsonPath('message', 'Off – no longer counts; months already approved keep it.');
        $this->assertSame(0, DB::table('pay_slips')->where('fk_id_run', $run)->count());      // off → the person is no longer in the open month
        $this->postJson('/api/payroll/contracts/' . $this->job, ['field' => 'f_active', 'value' => 1])->assertOk(); $this->assertSame(1, DB::table('pay_slips')->where('fk_id_run', $run)->count());
        $this->postJson('/api/payroll/contracts/' . $this->job, ['field' => 'fk_id_currency', 'value' => ''])->assertStatus(422)->assertJsonPath('message', 'The pay currency is a must for a contract that is paid through team pay.');
        DB::table('t_account_job_history')->where('id', $this->job)->update(['fk_id_currency' => null]);
        $this->assertContains('pay currency', collect($this->getJson('/api/payroll/contracts')->json('rows'))->firstWhere('id', $this->job)['missing']);
        $this->postJson('/api/payroll/contracts/' . $this->job, ['field' => 'note', 'value' => 'x'])->assertStatus(422);
    }
    public function test_the_old_salary_workbook_is_kept_exactly_matched_and_shown_as_history(): void
    {
        $this->world(); $this->cur('PKR');
        $x = new \PhpOffice\PhpSpreadsheet\Spreadsheet(); $x->getActiveSheet()->setTitle('Template');
        $sh = $x->createSheet(); $sh->setTitle('Oct25');
        foreach (['EMPLOYEE NAME', 'TOTAL PROFIT', 'VA%', 'OWNER %', 'rate', 'Amazon Prime', 'IPBURGER', 'VA SHARE', 'OWNER SHARE', 'Administration Fee', 'proxy fees', 'NET PAY', 'VA Total', 'OWNER TOTAL', 'VA overtime', 'PKR expense', 'Final'] as $i => $h) $sh->setCellValue([$i + 1, 1], $h);
        $sh->setCellValue([1, 2], 'SALARY SHEET');
        $sh->fromArray(['Etsy Maha/Holder 261-Rainbow', 200, 50, 50, 235, 4.5, 6, '=B7*C7%', null, 10, 0, '=H7-F7-G7-J7-K7', '=L7*E7', null, 600, 2000, '=M7+O7-P7'], null, 'A7');
        $sh->fromArray(['Ebay Nobody/Someone', 0, 0, 0, 0, 4.5, 6, '=B8*C8%', null, 10, 0, '=H8-F8-G8-J8-K8', '=L8*E8', null, null, null, '=M8+O8-P8'], null, 'A8');
        $cp = $x->createSheet(); $cp->setTitle('Active Oct25'); $cp->setCellValue('A1', 'EMPLOYEE NAME'); $cp->setCellValue('A7', 'Etsy Maha/Holder 261-Rainbow');
        $f = tempnam(sys_get_temp_dir(), 'ps') . '.xlsx'; (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($x))->save($f);
        DB::table('t_account')->where('id', $this->va)->update(['first_name' => 'Maha']);
        $r = \App\Services\PayrollImport::load($f, 'Salary-Sheets.xlsx', $this->owner); $this->assertSame([3, 1, 1], [$r['rows'], $r['matched'], $r['months']]);
        $row = DB::table('pay_import_rows')->where('raw_name', 'Etsy Maha/Holder 261-Rainbow')->where('f_copy', 0)->first();
        $this->assertSame([100.0, 79.5, 18682.5, 17282.5, $this->shop, $this->va], [(float) $row->va_share, (float) $row->net_pay, (float) $row->va_total, (float) $row->final, (int) $row->fk_id_branch, (int) $row->fk_id_account]);
        $this->assertSame('Etsy Maha/Holder 261-Rainbow', json_decode($row->raw, true)['EMPLOYEE NAME']);
        $slip = DB::table('pay_slips')->where('period_month', '2025-10-01')->where('fk_id_account', $this->va)->first(); $this->assertSame(['PAID', 'IMPORT', 17282.5], [$slip->status, $slip->source, (float) $slip->net_pay]);
        $this->assertSame('Saved for 1 months of "Ebay Nobody/Someone".', \App\Services\PayrollImport::choose('Ebay Nobody/Someone', null, $this->va, $this->owner)['message']);
        $this->assertSame([17282.5, 2], [(float) DB::table('pay_slips')->where('period_month', '2025-10-01')->where('fk_id_account', $this->va)->value('net_pay'), DB::table('pay_slip_lines')->where('fk_id_slip', DB::table('pay_slips')->where('period_month', '2025-10-01')->value('id'))->where('item_code', 'VA_SHARE')->count()]);      // the second name joined the same person: rate 0 → 0
        $this->assertSame('This file is already in the tool – nothing added.', \App\Services\PayrollImport::load($f, 'again.xlsx', $this->owner)['message']);
        try { Payroll::run('2025-10', $this->owner); $this->fail('no error'); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('approved and locked', $e->getMessage()); }
        $this->getJson('/api/payroll/import/unmatched')->assertOk()->assertJsonPath('loaded', 3);
        $this->postJson('/api/payroll/import/skip', ['name' => 'Ebay Nobody/Someone', 'skip' => 1])->assertOk();      // not ours: it stops waiting, it is still kept
        $u = $this->getJson('/api/payroll/import/unmatched')->assertOk()->json(); $this->assertNotContains('Ebay Nobody/Someone', array_column($u['rows'], 'raw_name')); $this->assertSame(['Ebay Nobody/Someone'], $u['skipped']); $this->assertSame(3, $u['loaded']);
        $this->postJson('/api/payroll/import/skip', ['name' => 'Ebay Nobody/Someone', 'skip' => 0])->assertOk(); $this->assertSame([], \App\Services\PayrollImport::skipped());
        @unlink($f);
    }
    public function test_matching_by_shop_name_and_person_word_rematch_and_the_month_view(): void
    {
        $this->world();
        DB::table('t_branches')->where('id', $this->shop)->update(['shop_no' => '101D', 'shop_name' => 'Rainbow-Doors-MAHA']); DB::table('cat_marketplaces')->where('id', $this->mp)->update(['marketplace_short' => 'ETSY']);
        DB::table('t_account')->where('id', $this->va)->update(['account_code' => '120-VA', 'first_name' => 'MAHA', 'sur_name' => 'Noor']);
        $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => '300-SO', 'first_name' => 'Maha', 'sur_name' => 'Other', 'f_active' => 1]);      // two Mahas – the VA account wins
        $this->assertSame([$this->shop, $this->va], \App\Services\PayrollImport::match(1, \App\Services\PayrollImport::parseName('Etsy Maha/Holder 261-RainbowDoors')));
        $this->assertSame([null, null], \App\Services\PayrollImport::match(1, \App\Services\PayrollImport::parseName('Ebay Nobody/Someone')));
        DB::table('pay_import_rows')->insert(['fk_id_ent' => 1, 'file_name' => 'x.xlsx', 'file_hash' => 'h', 'sheet' => 'Oct25', 'period_month' => '2025-10-01', 'f_copy' => 0, 'row_no' => 7, 'raw_name' => 'Etsy Maha/Holder 261-RainbowDoors', 'marketplace_word' => 'Etsy', 'va_name' => 'Maha', 'holder_name' => 'Holder', 'shop_no' => '261', 'shop_name' => 'RainbowDoors',
            'profit' => 200, 'va_pct' => 50, 'rate' => 235, 'prime' => 4.5, 'ipburger' => 6, 'admin_fee' => 10, 'va_share' => 100, 'net_pay' => 79.5, 'va_total' => 18682.5, 'final' => 18000, 'raw' => '{}']);
        $this->assertSame(1, \App\Services\PayrollImport::rematch($this->owner)['rows']);
        $this->assertSame(18000.0, (float) DB::table('pay_slips')->where('period_month', '2025-10-01')->where('fk_id_account', $this->va)->value('net_pay'));
        $m = $this->getJson('/api/payroll/import/months')->assertOk()->json();
        $this->assertSame(['2025-10', 1, 18000.0], [$m['month'], $m['months'][0]['people_ok'], (float) $m['months'][0]['final']]);
        $this->assertSame(['final ≠ total + overtime − expense'], $m['rows'][0]['check']);      // the sheet's own number is kept, the row is marked
    }
    public function test_never_twice_reopen_forgive_old_minus_carried_and_the_tool_fills_the_setup(): void
    {
        $this->world(); $this->statement('2026-09', 200);
        // a statement payable of the person already paid from the bank comes off – never paid twice
        $this->f('fin_cash_commitments', ['fk_id_enterprise' => 1, 'dedupe_key' => "VA_SHARE:{$this->va}:{$this->shop}:2026-09", 'what' => 'VA share Sep', 'due_on' => '2026-09-30', 'amount' => 100, 'amount_gbp' => 28, 'fk_id_payee' => $this->va, 'category_code' => 'VA_SHARE_PAYOUT', 'status' => 'PAID']);
        $s = Payroll::slip(1, $this->va, '2026-09'); $this->assertContains('ALREADY_PAID', array_column($s['lines'], 'item_code')); $this->assertSame(round(18682.5 - 10000, 2), $s['net_pay']);      // 28 GBP / 0.0028 = 10,000 PKR
        // approve, then open again (nothing paid yet) → payable back, month waits again
        $loan = $this->f('fin_loans', ['company_id' => 1, 'counterparty' => (string) $this->va, 'direction' => 'GIVEN', 'amount' => 1000, 'currency' => 'PKR', 'start_date' => '2026-08-01', 'balance' => 1000, 'instalment' => 500, 'is_active' => 1, 'f_payroll' => 1, 'note' => 'Advance']);
        $run = Payroll::run('2026-09', $this->owner)['run']; Payroll::approve($run, $this->owner);
        $this->assertSame(500.0, (float) DB::table('fin_loans')->where('id', $loan)->value('balance'));      // read the person from Counterparty, instalment booked
        try { Payroll::reopen($run, '', $this->owner); $this->fail('no error'); } catch (\InvalidArgumentException $e) { $this->assertSame('Write why the month is opened again.', $e->getMessage()); }
        Payroll::reopen($run, 'wrong bonus', $this->owner);
        $this->assertSame(['WAITING', 'CANCELLED', 1000.0], [DB::table('pay_runs')->where('id', $run)->value('status'), DB::table('fin_cash_commitments')->where('dedupe_key', "PAY:{$this->va}:2026-09")->value('status'), (float) DB::table('fin_loans')->where('id', $loan)->value('balance')]);
        Payroll::approve($run, $this->owner); DB::table('fin_cash_commitments')->where('dedupe_key', "PAY:{$this->va}:2026-09")->update(['status' => 'PAID']);
        try { Payroll::reopen($run, 'again', $this->owner); $this->fail('no error'); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('already paid from the bank', $e->getMessage()); }
        // the old sheet's minus is carried (not paid) and taken from the first month in the tool; the Owner may forgive it
        DB::table('pay_import_rows')->insert(['fk_id_ent' => 1, 'file_name' => 'x.xlsx', 'file_hash' => 'h2', 'sheet' => 'Oct26', 'period_month' => '2026-10-01', 'f_copy' => 0, 'row_no' => 7, 'raw_name' => 'Etsy Maha 261-Rainbow', 'fk_id_account' => $this->va, 'fk_id_branch' => $this->shop,
            'profit' => 0, 'va_pct' => 50, 'rate' => 235, 'prime' => 4.5, 'ipburger' => 6, 'admin_fee' => 10, 'va_share' => 0, 'net_pay' => -20.5, 'va_total' => -4817.5, 'final' => -4817.5, 'raw' => '{}']);
        \App\Services\PayrollImport::history(1, '2026-10', $this->owner);
        $old = DB::table('pay_slips')->where('source', 'IMPORT')->where('period_month', '2026-10-01')->first(); $this->assertSame([0.0, 4817.5, 'PAID'], [(float) $old->net_pay, (float) $old->carry_out, $old->status]);
        DB::table('pay_import_rows')->insert(['fk_id_ent' => 1, 'file_name' => 'x.xlsx', 'file_hash' => 'h2', 'sheet' => 'Oct26', 'period_month' => '2026-10-01', 'f_copy' => 0, 'row_no' => 8, 'raw_name' => 'Etsy Maha other', 'fk_id_account' => $this->va,
            'va_total' => -9000, 'final' => null, 'raw' => '{}']);      // the sheet's Final is empty: the tool never makes a minus of its own
        \App\Services\PayrollImport::history(1, '2026-10', $this->owner); $old = DB::table('pay_slips')->where('source', 'IMPORT')->where('period_month', '2026-10-01')->first(); $this->assertSame(4817.5, (float) $old->carry_out);
        $this->statement('2026-11', 200); $this->assertSame(4817.5, Payroll::slip(1, $this->va, '2026-11')['carry_in']);
        Payroll::waive((int) $old->id, 'old sheet error', $this->owner); $this->assertSame(0.0, Payroll::slip(1, $this->va, '2026-11')['carry_in']);
        // the tool fills the set-up from the old sheet: empty boxes only, shop costs every month, never twice
        DB::table('t_account_job_history')->where('id', $this->job)->update(['payout_rate' => null, 'fk_id_currency' => null]);
        DB::table('pay_standing')->where('fk_id_branch', $this->shop)->delete();
        $p = \App\Services\PaySetup::proposals(1); $keys = array_column($p, 'key');
        $this->assertContains("job:{$this->job}", $keys); $this->assertContains("line:{$this->shop}:AMAZON_PRIME", $keys);
        $r = \App\Services\PaySetup::apply([], $this->owner); $this->assertSame(count($p), $r['done'], json_encode($r['errors']));
        $j = DB::table('t_account_job_history')->where('id', $this->job)->first(); $this->assertSame([235.0, $this->pkr], [(float) $j->payout_rate, (int) $j->fk_id_currency]);
        $this->assertSame(3, DB::table('pay_standing')->where('fk_id_branch', $this->shop)->where('f_active', 1)->count()); $this->assertSame([], \App\Services\PaySetup::proposals(1));
    }

    public function test_checks_before_approval_and_the_tool_learns_a_repeated_entry(): void
    {
        $this->world(); $this->statement('2026-09', 200);
        foreach (['2026-06', '2026-07', '2026-08'] as $i => $m) {      // 3 earlier months paid about 10,000
            $run = $this->f('pay_runs', ['fk_id_ent' => 1, 'period_month' => "$m-01", 'version_no' => 1, 'status' => 'APPROVED']);
            $this->f('pay_slips', ['fk_id_run' => $run, 'fk_id_ent' => 1, 'fk_id_account' => $this->va, 'period_month' => "$m-01", 'pay_currency' => 'PKR', 'net_pay' => 10000, 'status' => 'PAID']);
        }
        foreach ([1, 2] as $x) $this->f('pay_entries', ['fk_id_ent' => 1, 'fk_id_account' => $this->va, 'fk_id_pay_item' => $this->item('OVERTIME'), 'period_month' => '2026-09-01', 'amount' => 600, 'f_active' => 1]);
        $w = implode(' | ', Payroll::slip(1, $this->va, '2026-09')['warnings']);
        $this->assertStringContainsString('more than the average of the last 3 months (10,000.00)', $w); $this->assertStringContainsString('The same entry twice: Overtime 600.00', $w);
        // learning: the same entry in 3 months in a row → a proposed every-month line
        $m0 = date('Y-m-01'); foreach ([1, 2, 3] as $k) $this->f('pay_entries', ['fk_id_ent' => 1, 'fk_id_account' => $this->va, 'fk_id_pay_item' => $this->item('RENT'), 'period_month' => date('Y-m-01', strtotime("$m0 -$k months")), 'amount' => 5000, 'currency_code' => 'PKR', 'f_active' => 1]);
        $p = collect(\App\Services\PaySetup::proposals(1))->firstWhere('kind', 'Learned from your entries'); $this->assertNotNull($p); $this->assertSame('Rent 5,000.00 PKR every month', $p['what']);
        $r = \App\Services\PaySetup::apply([$p['key']], $this->owner); $this->assertSame(1, $r['done'], json_encode($r['errors']));
        $this->assertSame(1, DB::table('pay_standing')->where('fk_id_account', $this->va)->where('fk_id_pay_item', $this->item('RENT'))->where('month_from', $m0)->count());
        $this->assertNull(collect(\App\Services\PaySetup::proposals(1))->firstWhere('kind', 'Learned from your entries'));
    }

    public function test_the_minus_is_carried_for_everyone_still_running_whatever_year_he_came(): void
    {
        $this->world(); $this->statement('2026-09', 0);      // a minus month: costs 4,817.50, no profit
        DB::table('t_account_job_history')->where('id', $this->job)->update(['d_job_start_date' => '2022-03-01']);      // he came in 2022 and still runs: the rule is his too
        $this->assertTrue(Payroll::carries($this->va)); $this->assertSame(4817.5, Payroll::slip(1, $this->va, '2026-09')['carry_out']);
        DB::table('t_account_job_history')->where('id', $this->job)->update(['d_end_date' => '2025-06-30']);      // he stopped before 2026: his account runs its own way
        $this->assertFalse(Payroll::carries($this->va)); $this->assertSame('2025-06-30', Payroll::lastSeen($this->va));
        DB::table('pay_import_rows')->insert(['fk_id_ent' => 1, 'file_name' => 'x.xlsx', 'file_hash' => 'h3', 'sheet' => 'May25', 'period_month' => '2025-05-01', 'f_copy' => 0, 'row_no' => 7, 'raw_name' => 'Etsy Maha 261-Rainbow', 'fk_id_account' => $this->va, 'fk_id_branch' => $this->shop, 'va_total' => -4817.5, 'final' => -4817.5, 'raw' => '{}']);
        \App\Services\PayrollImport::history(1, '2025-05', $this->owner); $old = DB::table('pay_slips')->where('source', 'IMPORT')->where('period_month', '2025-05-01')->first();
        $this->assertSame(0.0, (float) $old->carry_out); $this->assertStringContainsString('not carried: this person stopped before 2026', $old->reason);
        $this->postJson('/api/payroll/rules', ['carry_from' => '2025-01-01', 'cap' => 25])->assertOk(); $this->assertTrue(Payroll::carries($this->va));      // the day is a rule the Owner sets on the screen
        DB::table('t_account_job_history')->where('id', $this->job)->update(['d_end_date' => null]);
        $c = $this->getJson('/api/payroll/contracts')->assertOk()->json(); $this->assertSame(['2025-01-01', 25.0, true, 'APPROVAL'], [$c['carry_from'], (float) $c['cap_default'], $c['rows'][0]['carries'], $c['expense_at']]); $this->assertCount(2, $c['expense_opts']);
        Payroll::run('2026-09', $this->owner); $o = $this->getJson('/api/payroll?month=2026-09')->assertOk()->json();      // the filters get their values from the rows
        $this->assertSame([['261 Rainbow'], ['Etsy'], ['PROFIT_SHARE'], true], [$o['rows'][0]['shops'], $o['rows'][0]['marketplaces'], $o['rows'][0]['models'], $o['rows'][0]['carries']]);
    }

    public function test_the_pay_is_a_cost_at_approval_or_at_payment_as_the_owner_chooses(): void
    {
        $this->world(); $this->statement('2026-09', 200); $bal = fn ($a) => round(\App\Services\Ledger::balance(1, $a), 2);
        $run = Payroll::run('2026-09', $this->owner)['run']; $a = Payroll::approve($run, $this->owner); $gbp = round((float) DB::table('pay_slips')->where('fk_id_run', $run)->value('net_pay_gbp'), 2);
        $this->assertNotNull($a['journal']); $this->assertSame([$gbp, -$gbp], [$bal('6100'), $bal('2300')]); $this->assertTrue(Payroll::accrued(1, $this->va));      // recommended: the cost sits in the month it was earned
        // the bank pays it: the payable is cleared, the cost is NOT counted a second time
        $bank = DB::table('fin_bank_accounts')->insertGetId(['company_id' => 1, 'bank_name' => 'Test Bank', 'account_label' => 'Pay bank', 'currency' => 'GBP', 'is_active' => 1]);
        $line = fn () => DB::table('fin_bank_transactions')->insertGetId(['batch_id' => 0, 'company_id' => 1, 'bank_account_id' => $bank, 'txn_date' => '2026-10-05', 'description' => 'Pay Maha', 'amount' => -$gbp, 'currency' => 'GBP', 'amount_gbp' => -$gbp, 'match_status' => 'UNMATCHED', 'bank_txn_id' => 'PB' . uniqid()]);
        $l1 = $line(); \App\Services\MoneyService::categorise(1, $l1, ['category' => 'SALARY_VA', 'party' => $this->va]); $this->assertSame([$gbp, 0.0], [$bal('6100'), $bal('2300')]);
        \App\Services\Ledger::reverse((int) DB::table('gl_journals')->whereIn('source_type', ['EXPENSE', 'BANK_LINE'])->orderByDesc('id')->value('id'), '2026-10-05'); DB::table('fin_cash_commitments')->where('dedupe_key', "PAY:{$this->va}:2026-09")->update(['status' => 'COMMITTED']); DB::table('pay_slips')->where('fk_id_run', $run)->update(['status' => 'APPROVED', 'paid' => 0]);
        Payroll::reopen($run, 'check again', $this->owner); $this->assertSame([0.0, 0.0], [$bal('6100'), $bal('2300')]); $this->assertFalse(Payroll::accrued(1, $this->va));      // opened again: the journal is reversed
        $this->postJson('/api/payroll/rules', ['expense_at' => 'PAYMENT'])->assertOk();      // as it ran before: nothing in the books until the bank pays
        $run = (int) DB::table('pay_runs')->where('period_month', '2026-09-01')->where('status', 'WAITING')->value('id'); $a = Payroll::approve($run, $this->owner);
        $this->assertNull($a['journal']); $this->assertSame(0.0, $bal('6100')); $this->assertFalse(Payroll::accrued(1, $this->va));
        $this->postJson('/api/payroll/rules', ['expense_at' => 'SOMETIME'])->assertStatus(422);
    }

    public function test_a_month_runs_on_an_estimate_until_the_real_statement_takes_its_place(): void
    {
        $this->world();
        DB::table('pay_import_rows')->insert(['fk_id_ent' => 1, 'file_name' => 'x.xlsx', 'file_hash' => 'h4', 'sheet' => 'Aug26', 'period_month' => '2026-08-01', 'f_copy' => 0, 'row_no' => 7, 'raw_name' => 'Etsy Maha 261-Rainbow', 'fk_id_account' => $this->va, 'fk_id_branch' => $this->shop, 'profit' => 200, 'va_pct' => 50, 'final' => 18682.5, 'raw' => '{}']);
        $r = $this->postJson('/api/payroll/estimate', ['month' => '2026-09'])->assertOk()->json(); $this->assertSame(1, $r['rows']); $this->assertStringContainsString('from Aug 2026 of the old sheet', $r['message']);
        $s = Payroll::slip(1, $this->va, '2026-09'); $l = collect($s['lines'])->firstWhere('source_table', 'pay_estimates'); $this->assertStringStartsWith('ESTIMATE · VA share', $l['label']); $this->assertSame(18682.5, $s['net_pay']);      // 200 × 50 % = 100 − 20.50 costs = 79.50 × 235
        $o = $this->getJson('/api/payroll?month=2026-09')->assertOk()->json(); $this->assertSame([1, 1, 'WAITING'], [$o['estimates'], $o['estimates_kept'], $o['run']['status']]);
        $this->assertSame(0, DB::table('fin_cash_commitments')->where('dedupe_key', "PAY:{$this->va}:2026-09")->count());      // nothing owed while it waits
        $this->postJson('/api/payroll/' . $o['run']['id'] . '/approve')->assertStatus(422);      // not approved by accident
        $this->f('t_account_emails', ['fk_id_account' => $this->va, 'email' => 'maha@example.test', 'f_active' => 1]);      // approved knowingly: the paper is made, but an estimate is never sent to the person by itself
        $a = $this->postJson('/api/payroll/' . $o['run']['id'] . '/approve', ['with_estimates' => 1])->assertOk()->json(); $this->assertSame([1, 0], [$a['papers']['pdf'], $a['papers']['sent']]); $this->assertSame(0, DB::table('tm_messages')->where('template_key', 'PAY_SLIP')->count());
        Payroll::reopen((int) $o['run']['id'], 'back to waiting', $this->owner);
        $this->assertStringContainsString('/app/mod/', (string) file_get_contents(public_path('app/app.js'))); $this->assertFileExists(public_path('app/mod/pay.js')); $this->assertSame(\App\Http\Middleware\SlowLog::appV(), (string) max(array_map('filemtime', array_merge([public_path('app/app.js')], glob(public_path('app/mod/*.js'))))));
        $this->assertSame(0, $this->postJson('/api/payroll/estimate', ['month' => '2026-09'])->assertOk()->json('rows'));      // never twice
        $this->statement('2026-09', 300); $s = Payroll::slip(1, $this->va, '2026-09');      // the real statement comes: it takes the estimate's place by itself
        $this->assertNull(collect($s['lines'])->firstWhere('source_table', 'pay_estimates')); $this->assertSame(round((150 - 20.5) * 235, 2), $s['net_pay']);
        $this->assertSame(1, $this->postJson('/api/payroll/estimate', ['month' => '2026-09', 'clear' => 1])->assertOk()->json('rows')); $this->assertSame(0, DB::table('pay_estimates')->count());
    }

    public function test_the_setup_proposals_go_through_on_old_rows(): void
    {
        $this->world(['pound_exchange_rate' => 0]);      // an old row kept 0 as its £ rate: taking a proposal must still save
        DB::table('t_account_job_history')->where('id', $this->job)->update(['fk_id_currency' => null]);
        $p = collect(\App\Services\PaySetup::proposals(1))->firstWhere('key', 'job:' . $this->job); $this->assertSame('Pay currency: PKR', $p['what']);
        $r = \App\Services\PaySetup::apply([$p['key']], $this->owner); $this->assertSame([1, []], [$r['done'], $r['errors']]);
        $j = DB::table('t_account_job_history')->where('id', $this->job)->first(); $this->assertSame($this->pkr, (int) $j->fk_id_currency); $this->assertGreaterThan(0, (float) $j->pound_exchange_rate);
        // an old row that already overlaps another one can still get its pay boxes filled; moving its dates is still checked
        $two = $this->f('t_account_job_history', ['fk_id_account' => $this->va, 'fk_id_marketplace' => $this->mp, 'fk_id_branch' => $this->shop, 'd_job_start_date' => '2026-03-01', 'share_percentage' => 50, 'f_active' => 1]);
        $this->assertSame(['id' => $two], array_intersect_key(RecordService::save('t_account_job_history', ['payout_rate' => 240], $two), ['id' => 1]));
        try { RecordService::save('t_account_job_history', ['d_job_start_date' => '2026-04-01'], $two); $this->fail('no error'); } catch (\Throwable $e) { $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e); }
        DB::table('t_account_job_history')->where('id', $two)->delete();
        // a running contract for the marketplace without a shop: the sheet's shop goes on it, no second contract
        DB::table('t_account_job_history')->where('id', $this->job)->update(['fk_id_branch' => null]);
        DB::table('pay_import_rows')->insert(['fk_id_ent' => 1, 'file_name' => 'x.xlsx', 'file_hash' => 'h5', 'sheet' => 'Aug26', 'period_month' => '2026-08-01', 'f_copy' => 0, 'row_no' => 7, 'raw_name' => 'Etsy Maha 261-Rainbow', 'fk_id_account' => $this->va, 'fk_id_branch' => $this->shop, 'profit' => 200, 'va_pct' => 50, 'rate' => 235, 'final' => 1, 'raw' => '{}']);
        $all = \App\Services\PaySetup::proposals(1); $this->assertNull(collect($all)->first(fn ($x) => str_starts_with($x['key'], 'job:new:'))); $p = collect($all)->firstWhere('key', 'job:' . $this->job); $this->assertStringStartsWith('Put the shop on his running contract', $p['what']);
        $r = \App\Services\PaySetup::apply([$p['key']], $this->owner); $this->assertSame([1, []], [$r['done'], $r['errors']]); $this->assertSame($this->shop, (int) DB::table('t_account_job_history')->where('id', $this->job)->value('fk_id_branch'));
    }

    /** Owner 24-12 17:05 (audit): a pound loan paid back out of rupee pay goes down by pounds, and that part of the pay is a cost against the loan. */
    public function test_a_loan_in_another_money_goes_down_in_its_own_money_and_its_part_is_a_cost(): void
    {
        $this->world(); $this->statement('2026-09', 200); $bal = fn ($a) => round(\App\Services\Ledger::balance(1, $a), 2);
        $bank = \App\Services\MoneyService::createBank(1, ['bank_name' => 'B', 'account_label' => 'M', 'currency' => 'GBP', 'opening_balance' => 1000, 'opening_date' => '2026-08-01']);
        $loan = \App\Services\FinanceExtras::loanNew(1, ['direction' => 'GIVEN', 'counterparty' => 'Maha', 'party' => $this->va, 'amount' => 200, 'bank' => $bank, 'date' => '2026-08-01', 'instalment' => 20, 'note' => 'Advance']); $loan = (int) (is_array($loan) ? $loan['id'] : $loan);
        DB::table('fin_loans')->where('id', $loan)->update(['f_payroll' => 1]); \App\Services\Settings::set('PAY_DEDUCT_CAP_PCT', '100', 1); \App\Services\Settings::flush(); $this->assertSame(200.0, $bal('1150'));
        $free = Payroll::slip(1, $this->va, '2026-09'); $l = collect($free['lines'])->firstWhere('source_table', 'fin_loans'); $this->assertSame([20.0, 'GBP'], [(float) $l['src_amount'], $l['src_currency']]); $this->assertLessThan(-1000, $l['amount']); $this->assertStringContainsString('balance after 180.00 GBP', $l['label']);
        $run = Payroll::run('2026-09', $this->owner)['run']; Payroll::approve($run, $this->owner); $net = round((float) DB::table('pay_slips')->where('fk_id_run', $run)->value('net_pay_gbp'), 2);
        $this->assertSame([180.0, 1], [(float) DB::table('fin_loans')->where('id', $loan)->value('balance'), (int) DB::table('fin_loans')->where('id', $loan)->value('is_active')]);
        $this->assertSame([round($net + 20, 2), -$net, 180.0], [$bal('6100'), $bal('2300'), $bal('1150')]);      // the whole pay earned is the cost; the loan on the books = the loan's balance
        Payroll::reopen($run, 'again', $this->owner); $this->assertSame([0.0, 0.0, 200.0, 200.0], [$bal('6100'), $bal('2300'), $bal('1150'), (float) DB::table('fin_loans')->where('id', $loan)->value('balance')]);
    }

    /** Owner 24-12 17:05 (audit): a slip held when the month was approved is a cost when it is released – once. */
    public function test_a_held_slip_becomes_a_cost_when_it_is_released(): void
    {
        $this->world(); $this->statement('2026-09', 200); $bal = fn ($a) => round(\App\Services\Ledger::balance(1, $a), 2);
        $run = Payroll::run('2026-09', $this->owner)['run']; $slip = (int) DB::table('pay_slips')->where('fk_id_run', $run)->value('id'); $gbp = round((float) DB::table('pay_slips')->where('id', $slip)->value('net_pay_gbp'), 2);
        Payroll::mark($slip, 'HELD', 'bank details', $this->owner); $this->assertNull(Payroll::approve($run, $this->owner)['journal']); $this->assertSame([0.0, 0.0], [$bal('6100'), $bal('2300')]); $this->assertFalse(Payroll::accrued(1, $this->va));
        Payroll::mark($slip, 'WAITING', null, $this->owner); $this->assertSame([$gbp, -$gbp], [$bal('6100'), $bal('2300')]); $this->assertTrue(Payroll::accrued(1, $this->va)); $this->assertSame('COMMITTED', DB::table('fin_cash_commitments')->where('dedupe_key', "PAY:{$this->va}:2026-09")->value('status'));
        Payroll::mark($slip, 'HELD', 'once more', $this->owner); Payroll::mark($slip, 'APPROVED', null, $this->owner); $this->assertSame([$gbp, -$gbp], [$bal('6100'), $bal('2300')]);      // held and released again: still once
        Payroll::reopen($run, 'again', $this->owner); $this->assertSame([0.0, 0.0], [$bal('6100'), $bal('2300')]); Payroll::approve($run, $this->owner); $this->assertSame([$gbp, -$gbp], [$bal('6100'), $bal('2300')]);
    }
}
