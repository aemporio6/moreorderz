<?php

namespace Tests\Feature;

use App\Services\BuyingService as Buy;
use App\Services\CloseService as Close;
use App\Services\Context;
use App\Services\DirectPo;
use App\Services\DispatchService as Dispatch;
use App\Services\Ledger;
use App\Services\MoneyService as Money;
use App\Services\PartnerService as Partners;
use App\Services\RecordService;
use App\Services\SalesService as Sales;
use App\Services\Settings;
use App\Services\SettlementService as Settle;
use App\Services\StockService as Stock;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Audit 24-12: one product all the way – ordered, paid, received, landed cost, sold, picked, packed, sent, month confirmed, payout file, bank, refund, cost, month closed, partner's share, taken out. Every stop to the penny. */
class WholeJourneyTest extends TestCase
{
    private array $c;

    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    /** After every stop: the books balance, and the stock account is what the lots are worth. */
    private function at(string $stop, array $want): void
    {
        $tb = Ledger::trialBalance(1); $this->assertSame($tb['debit'], $tb['credit'], "$stop: the books balance");
        $this->assertEqualsWithDelta(Stock::value(1), Ledger::balance(1, '1200'), 0.004, "$stop: stock on the books = the lots");
        $got = ['units' => Stock::balance($this->c['p']), 'bank' => Ledger::balance(1, '1000', null, $this->c['bank']), 'supplier' => round(-Ledger::balance(1, '2000'), 2) + 0.0];
        foreach ($want as $k => $v) $this->assertEqualsWithDelta($v, $got[$k] ?? Ledger::balance(1, (string) $k), 0.004, "$stop: $k");
    }

    public function test_from_the_order_to_the_partners_money(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id); $c = [];
        $mp = $this->f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'TikTok']); $c['sup'] = $this->f('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_name' => 'Factory', 'f_active' => 1]);
        $c['p'] = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'BOWL-01', 'product_name_vendor' => 'Dog bowl', 'stock' => 0, 'f_active' => 1, 'e_product_type' => 'pool']);
        $c['bin'] = $this->f('cat_inventory_locations', ['location_name' => 'A-A-01', 'kind' => 'BIN', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1, 'pick_seq' => 1]); $c['car'] = $this->f('t_carriers', ['fk_id_ent' => 1, 'carrier_name' => 'Carrier A', 'f_active' => 1]);
        $c['shop'] = $this->f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => 'S1', 'iso_branch' => 'S1', 'shop_name' => 'Shop A', 'f_active' => 1, 'fk_id_main_location' => $c['bin'], 'fk_id_default_carrier' => $c['car'], 'fulfilment_channel' => 'SELF']);
        $c['bank'] = Money::createBank(1, ['bank_name' => 'Bank One', 'account_label' => 'Main', 'currency' => 'GBP', 'opening_balance' => 1000, 'opening_date' => '2026-08-01']); $this->c = $c;
        $who = $this->f('t_account', ['fk_id_ent' => 1, 'first_name' => 'Partner', 'sur_name' => 'One', 'account_code' => 'P1', 'f_active' => 1]); Partners::saveAgreement(1, ['investor_id' => $who, 'partner_type' => 'SLEEPING', 'scope' => 'POOL', 'effective_from' => '2026-08-01', 'profit_share_pct' => 40]);

        // buying: 100 at 2.00, 30% first, the rest later
        $r = DirectPo::save(1, ['supplier' => $c['sup'], 'currency' => 'GBP', 'date' => '2026-08-02', 'order_ref' => 'PI1', 'deposit_pct' => 30, 'lines' => [['product' => $c['p'], 'qty' => 100, 'unit_price' => 2]]]); $terms = DB::table('t_src_payment_terms')->where('fk_id_po', $r['po'])->orderBy('term_no')->pluck('id')->all();
        $this->at('ordered', ['units' => 0, 'bank' => 1000, 'supplier' => 0]);
        Buy::pay(['term' => $terms[0], 'amount' => 60, 'date' => '2026-08-03', 'bank' => $c['bank']]); $this->at('30% paid', ['bank' => 940, 'units' => 0]);
        $ship = Buy::createShipment(['po' => $r['po'], 'eta' => '2026-08-20']); Buy::postGrn(Buy::createGrn(['shipment' => $ship, 'location' => $c['bin'], 'date' => '2026-08-20']));
        $this->at('received', ['units' => 100, 'bank' => 940]);
        Buy::pay(['term' => $terms[1], 'amount' => 140, 'date' => '2026-08-21', 'bank' => $c['bank']]); $this->at('paid in full', ['bank' => 800, 'supplier' => 0]);
        Buy::landedCost($r['po'], ['freight' => 50]); $this->assertEqualsWithDelta(250.0, Stock::value(1), 0.004, 'freight sits in the cost: 2.50 each');

        // selling: two orders, picked, packed, handed over
        Sales::intake($c['shop'], [['order_no' => 'ORD-1', 'd_order' => '2026-09-01', 'sku' => 'BOWL-01', 'qty' => 1, 'sale_rate' => 20], ['order_no' => 'ORD-2', 'd_order' => '2026-09-01', 'sku' => 'BOWL-01', 'qty' => 1, 'sale_rate' => 15]]);
        $this->assertSame(98, Stock::available($c['p'])); Settings::set('WH_SCAN_CONFIRM_PACK', 'N', 1);
        $task = Dispatch::buildPickList(1); foreach (DB::table('wh_pick_task_lines')->where('fk_id_pick_task', $task)->pluck('id') as $l) Dispatch::pick($l);
        foreach (['ORD-1', 'ORD-2'] as $o) Dispatch::pack(['order_no' => $o, 'branch' => $c['shop'], 'weight_g' => 900, 'tracking_no' => "T-$o"]);
        $h = Dispatch::openHandover($c['car']); foreach (['ORD-1', 'ORD-2'] as $o) $this->assertSame('OK', Dispatch::scan($h, "T-$o")['result']); $this->assertSame(2, Dispatch::closeHandover($h, 'Driver')['shipped']);
        $this->at('sent', ['units' => 100, '5000' => 0]);
        $m = Sales::confirmMonth($c['shop'], '2026-09'); $this->assertSame([2, 35.0, 5.0], [$m['lines'], $m['sales'], $m['cost']]);
        $this->at('month confirmed', ['units' => 98, '4000' => -35, '5000' => 5, '1100' => 35]);

        // the marketplace's own file: one order paid, one refunded, fees, a chargeback – then the bank line
        $file = \Closure::bind(function () { $this->dir = sys_get_temp_dir() . '/mo_wj_' . getmypid(); if (! is_dir($this->dir)) mkdir($this->dir); return $this->workbook(); }, new SettlementTest('x'), SettlementTest::class)();
        Settle::importTikTok(1, $c['shop'], $file, 'tt.xlsx'); $prop = DB::table('t_sale_refund_proposals')->where('status', 'PROPOSED')->first(); if ($prop) Settle::decideRefund(1, (int) $prop->id, true); Settle::postAll(1, $c['shop']);
        $this->at('payout file booked', ['1110' => 14.49, '5100' => 2, '5300' => 0.5, '5200' => -2.99, 'units' => 98]);
        $imp = Money::importStatement(1, $c['bank'], DB::table('bank_statement_profiles')->where('code', 'EX_BANK_SIGNED')->value('id'), "Date,Description,Reference,Amount,Balance,Transaction ID\n12/09/2026,TIKTOK PAYOUT,N1,14.49,,P1\n"); $this->assertSame(1, $imp['matched']);
        Money::addExpense(1, ['bank' => $c['bank'], 'category' => 'OFFICE', 'amount' => 1, 'date' => '2026-09-15']);
        $this->at('payout in the bank, one cost', ['bank' => 813.49, '1110' => 0]);
        $p = Close::check(1, $c['shop'], '2026-09');
        // 35.00 sold − 15.00 refunded − 6.00 chargeback − 2.50 fees + 2.99 shipping − 5.00 cost = 9.49; the office cost 1.00 leaves 8.49 to share, 40% of it is 3.40
        $this->assertSame([35.0, 5.0, 9.49, 8.49, 0], [(float) $p['figures']['sales'], (float) $p['figures']['cost_of_goods'], (float) $p['figures']['profit'], (float) $p['figures']['profit_to_share'], $p['red']]);
        $x = Close::lock(1, $c['shop'], '2026-09', 'The whole journey.'); $this->assertSame(3.4, (float) $x['to_partners']);
        $this->at('month closed', ['7000' => 3.4, '2100' => -3.4, 'bank' => 813.49]);
        try { Money::addExpense(1, ['bank' => $c['bank'], 'category' => 'OFFICE', 'amount' => 5, 'date' => '2026-09-20']); $this->fail('a cost in the closed month'); } catch (\RuntimeException $e) { $this->assertStringContainsString('is locked', $e->getMessage()); }
        // the partner takes his money out, with an approval
        $w = $this->postJson("/api/partners/$who/withdraw", ['amount' => 3.4, 'bank' => $c['bank'], 'note' => 'All of it'])->assertOk()->json();
        if (($w['status'] ?? '') === 'WAITING') { $mgr = $this->makeUser('MANAGER'); $this->actingAs($mgr)->postJson("/api/approvals/{$w['approval']}", ['approve' => true])->assertOk(); }
        $this->at('partner paid', ['2100' => 0, 'bank' => 810.09, 'units' => 98]);
        $this->actingAs($this->owner)->postJson("/api/partners/$who/withdraw", ['amount' => 1, 'bank' => $c['bank']])->assertStatus(422);
        $this->assertSame([0, 0, true], [Stock::selfCheck(1)['mismatch'], Stock::selfCheck(1)['negative_balances'], Stock::selfCheck(1)['value_matches_ledger']]);
    }
}
