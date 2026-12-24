<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\FinanceExtras as F;
use App\Services\Ledger;
use App\Services\MoneyService as Money;
use App\Services\RecordService;
use App\Services\VatCompany;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 24-12 18:17: a VAT switch for every company – only the UK shops of the registered one count, from its date; the others are watched against the limit. */
class VatByCompanyTest extends TestCase
{
    private int $a; private int $b; private int $sa; private int $sb; private int $su; private int $bank;

    protected function setUp(): void
    {
        parent::setUp(); $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $f = fn ($t, $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $us = $f('cat_country', ['country_name' => 'Test States', 'iso_code' => 'US', 'country_code' => 1, 'f_active' => 1]); $com = $f('cat_marketplaces', ['marketplace_short' => 'USMART', 'country_id' => $us, 'f_active' => 1]);
        $this->a = $f('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Alpha Limited', 'f_active' => 1]); $this->b = $f('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Beta Limited', 'f_active' => 1]);
        $shop = fn ($n, $c, $m = 0) => $f('t_branches', ['fk_id_ent' => 1, 'shop_name' => $n, 'shop_no' => $n, 'iso_branch' => $n, 'f_active' => 1, 'fk_id_company' => $c, 'fk_id_marketplace' => $m]);
        $this->sa = $shop('VA1', $this->a); $this->sb = $shop('VB1', $this->b); $this->su = $shop('VAU', $this->a, $com);
        $this->bank = Money::createBank(1, ['bank_name' => 'Bank V', 'account_label' => 'Main', 'currency' => 'GBP', 'opening_balance' => 5000, 'opening_date' => '2026-01-01']);
    }

    private function sold(int $shop, string $d, float $v): void { Ledger::post(1, $d, 'SALE_CONFIRM', $shop, [['account' => '1100', 'debit' => $v, 'ref_id' => $shop], ['account' => '4000', 'credit' => $v, 'ref_id' => $shop]]); }
    private function sale(int $shop, string $d, float $v, ?string $to = null, string $st = 'Confirmed'): void { DB::table('t_sales')->insert(RecordService::fillNotNull('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'order_no' => uniqid(), 'd_order' => $d, 'sku' => 'X', 'qty' => 1, 'total_amount' => $v, 'status' => $st, 'ship_to_country_code' => $to])); }

    public function test_only_the_registered_companys_uk_shops_count_from_its_date(): void
    {
        $this->getJson('/api/vat-return')->assertOk()->assertJsonPath('none', true);
        $this->postJson('/api/vat-return/company', ['company' => $this->a, 'on' => true])->assertStatus(422);      // no date
        $this->postJson('/api/vat-return/company', ['company' => $this->a, 'on' => true, 'date' => '2026-04-01', 'stagger' => 1])->assertOk();
        $this->sold($this->sa, '2026-08-10', 120); $this->sold($this->sa, '2026-08-11', 24); $this->sold($this->sb, '2026-08-12', 600); $this->sold($this->su, '2026-08-13', 240); $this->sold($this->sa, '2026-03-20', 60);
        $this->sale($this->sa, '2026-08-11', 24, 'FR');
        $c = F::vatCalc(1, '2026-07-01', '2026-09-30');
        $this->assertSame([20.0, 124.0, 'Alpha Limited'], [$c['box1'], $c['box6'], $c['company_name']], '120 with 20 VAT; 24 sent to France at 0 %; Beta and the US shop do not count');
        $this->assertCount(1, $c['shops']); $this->assertSame(24.0, $c['shops'][0]['abroad']);
        $this->assertSame(0.0, F::vatCalc(1, '2026-01-01', '2026-03-31')['box1'], 'before the registration');
        // a cost: Alpha's shop → claimed; Beta's shop, or no shop and no company on the bank → stays in the cost
        $x = fn (?int $shop) => Money::addExpense(1, ['bank' => $this->bank, 'category' => 'SOFTWARE', 'amount' => 12, 'vat_amount' => 2, 'date' => '2026-08-15', 'branch' => $shop]);
        $x($this->sa); $x($this->sb); $x(null); $this->assertSame([2.0, 34.0], [Ledger::balance(1, '1400'), Ledger::balance(1, '6000')]);
        DB::table('fin_bank_accounts')->where('id', $this->bank)->update(['fk_id_company' => $this->a]); $x(null); $this->assertSame(4.0, Ledger::balance(1, '1400'));
        $this->assertSame(4.0, F::vatCalc(1, '2026-07-01', '2026-09-30')['box4']);
        $r = $this->postJson('/api/vat-return/book', ['from' => '2026-07-01', 'to' => '2026-09-30'])->assertOk()->json(); $this->assertEqualsWithDelta(16.0, $r['box5'], 0.001);
        $this->assertSame($this->a, (int) DB::table('mo_vat_returns')->where('id', $r['id'])->value('fk_id_company')); $this->assertTrue(Ledger::trialBalance(1)['balanced']);
        $this->postJson('/api/vat-return/company', ['company' => $this->a, 'on' => false])->assertStatus(422);      // a booked return holds it
        $j = $this->getJson('/api/vat-return')->assertOk()->json(); $this->assertSame($this->a, $j['company']);
    }

    public function test_two_registered_companies_never_mix(): void
    {
        foreach ([$this->a, $this->b] as $co) VatCompany::set(1, $co, true, ['date' => '2026-04-01'], $this->owner);
        $this->sold($this->sa, '2026-08-10', 120); $this->sold($this->sb, '2026-08-12', 600);
        Money::addExpense(1, ['bank' => $this->bank, 'category' => 'SOFTWARE', 'amount' => 12, 'vat_amount' => 2, 'date' => '2026-08-15', 'branch' => $this->sb]);
        $a = F::vatCalc(1, '2026-07-01', '2026-09-30', $this->a); $b = F::vatCalc(1, '2026-07-01', '2026-09-30', $this->b);
        $this->assertSame([[20.0, 0.0], [100.0, 2.0]], [[$a['box1'], $a['box4']], [$b['box1'], $b['box4']]]);
        F::vatBook(1, '2026-07-01', '2026-09-30', null, $this->a); F::vatBook(1, '2026-07-01', '2026-09-30', null, $this->b);
        $this->assertSame(2, DB::table('mo_vat_returns')->count()); $this->assertEqualsWithDelta(0.0, Ledger::balance(1, '1400'), 0.001);
    }

    public function test_a_company_near_the_limit_is_said_once_a_month(): void
    {
        VatCompany::set(1, $this->a, true, ['date' => '2026-04-01'], $this->owner);
        $this->sale($this->sb, '2026-10-01', 75000); $this->sale($this->sb, '2026-10-02', 50000, null, 'Cancelled'); $this->sale($this->sa, '2026-10-01', 200000);
        $t = collect(VatCompany::table(1, '2026-12-24')['rows'])->keyBy('id'); $this->assertSame([83, false], [$t[$this->b]['pct'], $t[$this->b]['registered']]); $this->assertContains('USMART VAU (abroad)', $t[$this->a]['shops']);
        $this->assertGreaterThan(0, VatCompany::watch(1, '2026-12-24')); $this->assertSame(0, VatCompany::watch(1, '2026-12-25'));
        $this->sale($this->sb, '2026-11-01', 20000); $this->assertGreaterThan(0, VatCompany::watch(1, '2026-12-26'), 'over the limit is said at once');
    }
}
