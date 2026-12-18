<?php

namespace Tests\Feature;

use App\Services\RecordService;
use App\Services\RefundProposals as RP;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** RULES_A_SALES R-A_SALES-86: refund kinds, one row per order + SKU + refund id, refunds without a matching line, To classify, Confirm blocked. */
class RefundProposalsTest extends TestCase
{
    private int $shop; private int $mp;

    private function world(): void
    {
        $this->actingAs($this->owner); $f = fn (string $t, array $d) => RecordService::fillNotNull($t, $d);
        $this->mp = DB::table('cat_marketplaces')->insertGetId($f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'Ebay', 'marketplace_descr' => 'eBay', 'f_active' => 1]));
        $this->shop = DB::table('t_branches')->insertGetId($f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $this->mp, 'shop_no' => '101A', 'shop_name' => 'Pets', 'iso_branch' => 'P1', 'f_active' => 1]));
    }

    private function sale(string $no, string $sku, float $total): int
    {
        return DB::table('t_sales')->insertGetId(RecordService::fillNotNull('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $this->shop, 'fk_id_marketplace' => $this->mp, 'order_no' => $no, 'd_order' => '2026-07-05', 'cust_name' => 'Jo', 'sku' => $sku, 'qty' => 1, 'sale_rate' => $total, 'total_amount' => $total, 'total_amount_gbp' => $total, 'status' => 'Pending', 'sale_source' => 'unmatched', 'created_at' => now()]));
    }

    private function refund(string $no, string $sku, float $amt, string $rid, ?float $reportSale = null): string { return RP::fromReport(1, ['shop' => $this->shop, 'order_no' => $no, 'sku' => $sku, 'refund_id' => $rid, 'amount' => $amt, 'date' => '2026-07-20', 'report_sale' => $reportSale]); }

    public function test_kinds_and_the_profile_band(): void
    {
        $this->assertSame(['FULL', 'FULL', 'HALF', 'HALF', 'PARTIAL', 'PARTIAL', 'TO_CLASSIFY'], [RP::kind(20, 20), RP::kind(20, 19.99), RP::kind(20, 10), RP::kind(20, 9.80), RP::kind(20, 9.70), RP::kind(20, 10.30), RP::kind(null, 5)]);
        $prof = DB::table('mp_profiles')->insertGetId(RecordService::fillNotNull('mp_profiles', ['fk_id_ent' => 1, 'code' => 'T_' . uniqid(), 'name' => 'Test', 'f_active' => 1, 'created_at' => now()]));
        DB::table('mp_profile_refund_kinds')->insert(['fk_id_mp_profile' => $prof, 'kind_code' => 'HALF', 'label' => 'Half', 'pct_from' => 45, 'pct_to' => 55, 'f_active' => 1]); $this->assertSame('HALF', RP::kind(20, 9.20, $prof));      // another profile, another band
        DB::table('mp_profile_refund_kinds')->where('fk_id_mp_profile', $prof)->update(['kind_code' => 'FULL']); $this->assertSame('PARTIAL', RP::kind(20, 10, $prof));      // a profile without a Half kind
    }

    public function test_proposals_dedupe_unknown_sku_and_the_confirm_block(): void
    {
        $this->world(); $a = $this->sale('E-1', 'A1', 20); $this->sale('E-2', 'A2', 20); $this->sale('E-3', 'A3', 20); $this->sale('E-4', 'A4', 20);
        $this->assertSame(['proposal', 'proposal', 'proposal', 'proposal'], [$this->refund('E-1', 'A1', 20, 'R1'), $this->refund('E-2', 'A2', 10, 'R2'), $this->refund('E-3', 'A3', 9.80, 'R3'), $this->refund('E-4', 'A4', 9.70, 'R4')]);
        $this->assertSame(['FULL', 'HALF', 'HALF', 'PARTIAL'], DB::table('t_sale_refund_proposals')->orderBy('id')->pluck('refund_kind')->all());
        $this->assertSame('unknown', $this->refund('E-1', 'ZZ-9', 5, 'R5')); $u = DB::table('t_sale_refund_proposals')->where('refund_id', 'R5')->first(); $this->assertSame(['UNKNOWN', 1, null], [$u->status, (int) $u->f_sku_unknown, $u->fk_id_sale]);
        $rows = DB::table('t_sale_charges')->count(); foreach ([['E-1', 'A1', 20, 'R1'], ['E-1', 'ZZ-9', 5, 'R5']] as $x) $this->assertSame('duplicate', $this->refund(...$x)); $this->assertSame([$rows, 5], [DB::table('t_sale_charges')->count(), DB::table('t_sale_refund_proposals')->count()]);      // the same money report twice: no new rows
        $this->assertSame(20.0, (float) DB::table('t_sales')->where('id', $a)->value('total_amount'));
        $p = RP::page($this->owner); $this->assertSame('Sold £20.00 → Refund £10.00 (Half)', $p['rows'][1]['text']); $this->assertSame(['ZZ-9', 5.0], [$p['unknown'][0]['sku'], $p['unknown'][0]['amount']]);
        $block = fn () => RP::confirmBlock($this->shop, '2026-07'); $this->assertStringContainsString('4 refund proposal(s) of this month wait', $block()); $this->assertStringContainsString('1 refund(s) have no matching sale line', $block());
        foreach (DB::table('t_sale_refund_proposals')->where('status', 'PROPOSED')->pluck('id') as $id) \App\Services\SettlementService::decideRefund(1, (int) $id, false, 'buyer kept it');
        $this->assertStringContainsString('link or reject', $block());      // Confirm stays blocked until the unknown refund is linked or rejected
        try { \App\Services\SettlementService::decideRefund(1, (int) $u->id, true); $this->fail(); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('has no sale line yet', $e->getMessage()); }
        $this->assertStringContainsString('E-1', RP::candidates((int) $u->id, '', $this->owner)['rows'][0]['label']);
        try { RP::link((int) $u->id, null, 'NOPE', $this->owner); $this->fail(); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('has no line with SKU NOPE', $e->getMessage()); }
        RP::link((int) $u->id, $a, null, $this->owner); $l = DB::table('t_sale_refund_proposals')->where('id', $u->id)->first(); $this->assertSame(['PROPOSED', $a, 'PARTIAL'], [$l->status, (int) $l->fk_id_sale, $l->refund_kind]);
        $this->assertSame('OUTSIDE', RP::markOutside((int) $u->id, true, $this->owner)['kind']); $this->assertSame('PARTIAL', RP::markOutside((int) $u->id, false, $this->owner)['kind']);
        \App\Services\SettlementService::decideRefund(1, (int) $u->id, false, 'wrong order'); $this->assertNull($block());
        $this->assertSame('unknown', $this->refund('E-9', 'Q', 3, 'R9')); $q = (int) DB::table('t_sale_refund_proposals')->where('refund_id', 'R9')->value('id'); try { RP::rejectUnknown($q, ' ', $this->owner); $this->fail(); } catch (\InvalidArgumentException $e) { $this->assertSame('Give the reason for rejecting.', $e->getMessage()); }
        RP::rejectUnknown($q, 'not ours', $this->owner); $this->assertNull($block());
    }

    /** A refund of a confirmed line is an adjustment of the next open month, never a proposal on the locked line (Choice REFUND_ON_CONFIRMED); two SKUs of one order are two refunds. */
    public function test_r86_confirmed_line_becomes_an_adjustment_and_refunds_are_per_sku(): void
    {
        $this->world(); $c = $this->sale('C-1', 'C1', 20); DB::table('t_sales')->where('id', $c)->update(['status' => 'Confirmed', 'sale_source' => 'active', 'f_locked' => 1]);
        $this->assertSame('adjusted', $this->refund('C-1', 'C1', 10, 'RC1'));
        $p = DB::table('t_sale_refund_proposals')->where('refund_id', 'RC1')->first(); $this->assertSame(['ADJUSTED', 'HALF'], [$p->status, $p->refund_kind]);
        $this->assertEquals(-10.0, DB::table('t_sale_charges')->where('fk_id_sale', $c)->where('kind', 'REFUND_ADJ')->value('amount')); $this->assertSame('Confirmed', DB::table('t_sales')->where('id', $c)->value('status'));
        $this->assertNull(RP::confirmBlock($this->shop, '2026-07'));
        \App\Services\Choices::set('REFUND_ON_CONFIRMED', 'PROPOSE', 1); $this->assertSame('proposal', $this->refund('C-1', 'C1', 2, 'RC2'));      // ask a person first
        $this->sale('M-1', 'M1', 10); $this->sale('M-1', 'M2', 30);
        $this->assertSame(['proposal', 'proposal'], [$this->refund('M-1', 'M1', 10, 'RM'), $this->refund('M-1', 'M2', 15, 'RM')]);
        $this->assertSame(['FULL', 'HALF'], DB::table('t_sale_refund_proposals')->where('refund_id', 'RM')->orderBy('id')->pluck('refund_kind')->all());
        // the grid on the batch view: only the refunds of the batch's lines and the unknown refunds of its shop + month
        $bid = DB::table('t_sale_imports')->insertGetId(RecordService::fillNotNull('t_sale_imports', ['fk_id_ent' => 1, 'fk_id_branch' => $this->shop, 'fk_id_marketplace' => $this->mp, 'period_month' => 7, 'period_year' => 2026, 'status' => 'Pending', 'import_nature' => 'Normal']));
        DB::table('t_sales')->where('order_no', 'M-1')->update(['fk_id_import' => $bid]); $this->assertSame('unknown', $this->refund('M-1', 'ZZ', 1, 'RZ'));
        $g = RP::page($this->owner, $bid); $this->assertSame(['M-1', 'M-1'], array_column($g['rows'], 'order_no')); $this->assertSame(['ZZ'], array_column($g['unknown'], 'sku'));
        $this->getJson('/api/refunds?batch=' . $bid)->assertOk()->assertJsonCount(2, 'rows'); $this->getJson('/api/refunds?batch=999999')->assertStatus(404);
    }

    /** R-A_SALES-86 / R-FIN-70: a refund paid outside the marketplace is matched from the bank line – Outside, booked once, the line paid from the bank. */
    public function test_r86_outside_refund_matched_from_a_bank_line(): void
    {
        $this->world(); \App\Services\Choices::set('REFUND_ON_CONFIRMED', 'PROPOSE', 1);
        $c = $this->sale('O-1', 'O1', 20); DB::table('t_sales')->where('id', $c)->update(['status' => 'Confirmed', 'sale_source' => 'active']);
        $this->assertSame('proposal', $this->refund('O-1', 'O1', 6, 'RO1')); $pid = (int) DB::table('t_sale_refund_proposals')->where('refund_id', 'RO1')->value('id');
        $bank = \App\Services\MoneyService::createBank(1, ['bank_name' => 'Bank One', 'account_label' => 'Main', 'currency' => 'GBP', 'opening_balance' => 100, 'opening_date' => '2026-07-01']);
        $mk = fn ($a) => DB::table('fin_bank_transactions')->insertGetId(RecordService::fillNotNull('fin_bank_transactions', ['batch_id' => 0, 'bank_txn_id' => uniqid('T'), 'bank_account_id' => $bank, 'company_id' => 1, 'txn_date' => '2026-07-22', 'amount' => $a, 'currency' => 'GBP', 'amount_gbp' => $a, 'description' => 'REFUND JO', 'match_status' => 'UNMATCHED']));
        $in = $mk(6.0); $out = $mk(-6.0);
        $this->assertSame([], $this->getJson("/api/bank-lines/$in/targets")->json('refunds')); $this->assertSame([$pid], array_column($this->getJson("/api/bank-lines/$out/targets")->json('refunds'), 'id'));
        $this->postJson("/api/bank-lines/$in/match", ['kind' => 'REFUND', 'target' => $pid])->assertStatus(422)->assertJsonPath('message', 'A refund paid to a buyer is money going out.');
        $this->postJson("/api/bank-lines/$out/match", ['kind' => 'REFUND', 'target' => $pid])->assertOk();
        $p = DB::table('t_sale_refund_proposals')->where('id', $pid)->first(); $this->assertSame(['ACCEPTED', 'OUTSIDE'], [$p->status, $p->refund_kind]);
        $this->assertEqualsWithDelta(6.0, \App\Services\Ledger::balance(1, '5400'), 0.001); $this->assertEqualsWithDelta(0.0, \App\Services\Ledger::balance(1, '1100', null, $this->shop), 0.001, 'the shop owes nothing more: the bank paid it');
        $this->assertSame('REFUND', DB::table('fin_bank_transactions')->where('id', $out)->value('matched_to_type'));
        $this->postJson("/api/bank-lines/$out/match", ['kind' => 'REFUND', 'target' => $pid])->assertStatus(422);      // a second match is refused
    }

    public function test_a_line_without_price_uses_the_reports_sale_amount_or_waits_to_be_classified(): void
    {
        $this->world(); $d = $this->sale('T-1', 'D1', 0); $w = $this->sale('T-2', 'D2', 0);
        $this->refund('T-1', 'D1', 15, 'RA', 30.0); $this->refund('T-2', 'D2', 15, 'RB');      // daily-only lines: no price yet
        $pa = DB::table('t_sale_refund_proposals')->where('refund_id', 'RA')->first(); $pb = DB::table('t_sale_refund_proposals')->where('refund_id', 'RB')->first();
        $this->assertSame(['HALF', 'REPORT', 'TO_CLASSIFY'], [$pa->refund_kind, $pa->kind_source, $pb->refund_kind]); $this->assertSame([0.0, 0.0], [(float) DB::table('t_sales')->where('id', $d)->value('total_amount'), (float) DB::table('t_sales')->where('id', $w)->value('sale_rate')]);      // the price stays empty
        $row = collect(RP::page($this->owner)['rows'])->firstWhere('id', (int) $pb->id); $this->assertFalse($row['can_accept']);
        DB::table('t_sales')->where('id', $w)->update(['total_amount' => 15, 'sale_rate' => 15]); $row = collect(RP::page($this->owner)['rows'])->firstWhere('id', (int) $pb->id); $this->assertSame(['FULL', true], [$row['refund_kind'], $row['can_accept']]);      // gets its kind when the line gets its price
        $this->getJson('/api/refunds')->assertOk()->assertJsonPath('rows.0.kind_label', 'Half');
        /* owner 09-12 23:46: the screen's own filters from the back end */
        $all = $this->getJson('/api/refunds')->json(); $kinds = collect($all['filters'])->firstWhere('key', 'kind')['options'];
        $this->assertContains('Half', array_column($kinds, 1));
        $half = $this->getJson('/api/refunds?kind=' . collect($kinds)->firstWhere(1, 'Half')[0])->json('rows');
        $this->assertSame(['Half'], array_values(array_unique(array_column($half, 'kind_label'))));
        $no = $all['rows'][0]['order_no']; $hit = $this->getJson('/api/refunds?q=' . urlencode($no))->json('rows');
        $this->assertNotEmpty($hit); $this->assertSame([$no], array_values(array_unique(array_column($hit, 'order_no'))), 'search by order number');
    }

    /** Owner 19-12: a refund no longer blocks Confirm for ever – no price → the order's sale in the money file (or the whole line); a part refund of a line not confirmed is accepted now and booked at Confirm. */
    public function test_a_refund_without_price_or_before_confirm_no_longer_blocks(): void
    {
        $this->world(); $x1 = $this->sale('X-1', 'S1', 0); $x2 = $this->sale('X-2', 'S2', 20); $x3 = $this->sale('X-3', 'S3', 0);
        DB::table('t_sales')->whereIn('id', [$x1, $x2, $x3])->update(['sale_source' => 'active']);
        DB::table('fin_settlement_lines')->insert(RecordService::fillNotNull('fin_settlement_lines', ['company_id' => 1, 'branch_id' => $this->shop, 'settlement_id' => 'ST-X', 'order_id' => 'X-1', 'amount_type' => 'NET_SALES', 'amount' => 40, 'row_hash' => md5('x1')]));
        $this->refund('X-1', 'S1', 10, 'RX1'); $this->refund('X-2', 'S2', 5, 'RX2'); $this->refund('X-3', 'S3', 7, 'RX3');
        $id = fn (string $r) => (int) DB::table('t_sale_refund_proposals')->where('refund_id', $r)->value('id');
        $this->assertSame('TO_CLASSIFY', DB::table('t_sale_refund_proposals')->where('id', $id('RX1'))->value('refund_kind'));
        foreach (['RX1', 'RX2', 'RX3'] as $r) \App\Services\SettlementService::decideRefund(1, $id($r), true);
        $st = fn (string $r) => DB::table('t_sale_refund_proposals')->where('id', $id($r))->first(['status', 'refund_kind', 'line_total']);
        $this->assertSame(['AT_CONFIRM', 'PARTIAL', 40.0], [$st('RX1')->status, $st('RX1')->refund_kind, (float) $st('RX1')->line_total], 'the money file says the order sold for 40: 10 of it is a part refund');
        $this->assertSame(['AT_CONFIRM', 'PARTIAL'], [$st('RX2')->status, $st('RX2')->refund_kind]);
        $this->assertSame(['ACCEPTED', 'FULL', 'Cancelled'], [$st('RX3')->status, $st('RX3')->refund_kind, DB::table('t_sales')->where('id', $x3)->value('status')], 'no price anywhere: the whole line');
        $this->assertNull(RP::confirmBlock($this->shop, '2026-07'), 'nothing blocks Confirm any more');
        $r = \App\Services\SalesService::confirmMonth($this->shop, '2026-07', true);
        $this->assertSame(1, $r['refunds_booked'] ?? 0); $this->assertSame('ACCEPTED', $st('RX2')->status); $this->assertSame(-5.0, (float) DB::table('t_sale_charges')->where('fk_id_sale', $x2)->where('kind', 'REFUND_ADJ')->sum('amount_gbp'));
        $back = DB::table('t_sale_refund_proposals')->where('id', $id('RX1'))->first(); $this->assertSame('PROPOSED', $back->status); $this->assertStringContainsString('Not booked at Confirm', (string) $back->reject_reason, 'a line confirmed at 0 cannot give back 10 – a person looks');
    }
}
