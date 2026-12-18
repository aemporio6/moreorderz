<?php

namespace Tests\Feature;

use App\Services\PracticeData;
use App\Services\RecordService;
use App\Services\SalesImport;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Owner 19-12: Audit Desk's test files (fake seller, every answer known to the penny – tests/fixtures/golden_ad, from the audit-desk repo)
 * go through OUR pipeline (eBay orders → sales, transaction report → settlements, AliExpress export → buys, buys linked by order number),
 * and what we get is put next to the known answers.
 */
class GoldenAuditTest extends TestCase
{
    private function clean(): void { $d = storage_path('app/practice_in'); if (is_dir($d)) { foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $x) $x->isDir() ? rmdir($x->getPathname()) : unlink($x->getPathname()); rmdir($d); } }
    protected function tearDown(): void { $this->clean(); parent::tearDown(); }

    public function test_audit_desk_golden_files_through_our_pipeline(): void
    {
        config(['app.practice' => true]); $this->clean(); $this->actingAs($this->owner); $f = fn (string $t, array $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $mp = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'eBay', 'marketplace_descr' => 'eBay', 'f_active' => 1]);
        $shop = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => '999', 'shop_name' => 'Golden', 'iso_branch' => 'GD', 'f_active' => 1, 'fulfilment_channel' => 'OTHER']);
        DB::table('t_branches')->where('id', $shop)->update(['fk_id_mp_profile' => \App\Services\Profiles::ensureForMarketplace($mp)]);
        SalesImport::saveColumns($mp, 'SALE', ['order_no' => 'Order number', 'order_date' => 'Sale date', 'cust_name' => 'Buyer name', 'cust_contacts' => 'Buyer email', 'sku' => 'Custom label', 'product_info' => 'Item title', 'qty' => 'Quantity', 'sale_rate' => 'Sold for', 'total_amount' => 'Total price']);
        SalesImport::saveColumns($mp, 'MATCH', ['ship_name' => 'Post to name', 'ship_address' => 'Post to address 1,Post to address 2', 'ship_city' => 'Post to city', 'ship_postcode' => 'Post to postcode', 'ship_phone' => 'Post to phone']);      // as the real tool has them for eBay
        $dir = storage_path('app/practice_in/golden'); @mkdir($dir, 0775, true);
        foreach (['Orders report Aug-Oct 2026.csv', 'Transaction report Aug-Oct 2026.csv', 'AliExpress orders export.xlsx'] as $n) copy(base_path("tests/fixtures/golden_ad/$n"), "$dir/BAY-999 $n");
        $u = $this->owner; $log = [];
        $log['ebay'] = array_count_values(array_column(PracticeData::loadEbayOrders($u, true), 'state'));
        $log['money'] = array_map(fn ($l) => [$l['state'] ?? '', mb_substr((string) ($l['message'] ?? ''), 0, 160)], PracticeData::loadMoney($u, true, [], [], 0));
        $log['supplier'] = array_map(fn ($l) => [$l['state'] ?? '', $l['month'] ?? '', $l['new'] ?? null, mb_substr((string) ($l['message'] ?? ''), 0, 160)], PracticeData::loadSupplier($u, true));
        $log['link'] = PracticeData::linkBuys($u, true);
        foreach ([8, 9, 10] as $mo) $log['match'][$mo] = \App\Services\DsMatch::afterDsBatch($shop, $mo, 2026);
        $exp = json_decode((string) file_get_contents(base_path('tests/fixtures/golden_ad/expected.json')), true); $ours = [];
        foreach (DB::table('t_sales')->where('fk_id_branch', $shop)->get() as $s) { $m = substr((string) $s->d_order, 0, 7); $o = &$ours[$m]; $o ??= ['orders' => [], 'units' => 0, 'gross' => 0, 'cost' => 0, 'linked' => 0]; $o['orders'][$s->order_no] = 1; $o['units'] += (int) $s->qty; $o['gross'] += (float) $s->total_amount; $o['cost'] += (float) $s->bought_total + ($s->fk_drp_item ? (float) DB::table('drp_items')->where('id', $s->fk_drp_item)->value('total_cost') : 0); if ($s->fk_drp_item) $o['ds'][] = $s->order_no; elseif (! $s->bought_ref) $o['nocost'][] = $s->order_no; if ($s->bought_ref) $o['linked']++; unset($o); }
        $mon = []; foreach (DB::table('fin_settlement_lines')->where('branch_id', $shop)->get() as $l) { $m = substr((string) ($l->posted_date ?: $l->deposit_date), 0, 7); $mon[$m][$l->amount_type] = round(($mon[$m][$l->amount_type] ?? 0) + (float) $l->amount, 2); }
        $cmp = []; foreach ($exp['months'] as $m => $e) { $o = $ours[$m] ?? ['orders' => [], 'units' => 0, 'gross' => 0, 'cost' => 0, 'linked' => 0];
            $cmp[$m] = ['orders' => [$e['orders'], count($o['orders'])], 'units' => [$e['units'], $o['units']], 'gross' => [$e['gross'] / 100, round($o['gross'], 2)], 'cogs' => [-$e['cogs'] / 100, round($o['cost'], 2)], 'linked_buys' => $o['linked'], 'no_cost' => [$e['noCost'], array_values(array_unique($o['nocost'] ?? []))], 'money' => $mon[$m] ?? []]; }
        $ds = DB::table('t_sales')->where('fk_id_branch', $shop)->selectRaw('SUM(fk_drp_item IS NOT NULL) linked, SUM(cost_gbp) cost, SUM(bought_total) bt')->first(); $drp = DB::table('drp_items')->selectRaw('COUNT(*) n, SUM(total_cost) c')->first();
        $log['ds'] = [$ds, $drp, DB::table('drp_items')->first(['order_no','d_order','ship_name','ship_postcode','total_cost','item_title'])];
        $aeRef = 0.0; foreach (DB::table('t_sales as t')->join('drp_items as i', 'i.id', '=', 't.fk_drp_item')->where('t.fk_id_branch', $shop)->get(['i.*']) as $it) $aeRef += \App\Services\DsMatch::supplierRefund($it);
        $this->assertEquals($exp['total']['aeRef'] / 100, round($aeRef, 2), 'money AliExpress gave back on the matched orders');
        foreach ($cmp as $m => $c) {      // to the penny, month by month (sale month)
            foreach (['orders', 'units', 'gross', 'cogs'] as $k) $this->assertEquals($c[$k][0], $c[$k][1], "$m $k");
            $a = $c['no_cost'][0]; $b = $c['no_cost'][1]; sort($a); sort($b); $this->assertSame($a, $b, "$m orders without a cost");
        }
        // sale-month profit (Audit Desk "saleProfit"): every money line of an order in the month of the order (shop costs of no order on their date), less the buy cost, plus what AliExpress gave back;
        // the lines still waiting for their payout belong to October orders. Audit Desk keeps an ad-fee CREDIT on its posting date (0.54, a September refund of an August order) – ours keeps it with its order.
        $om = DB::table('t_sales')->where('fk_id_branch', $shop)->pluck('d_order', 'order_no'); $sp = [];
        foreach (DB::table('fin_settlement_lines')->where('branch_id', $shop)->where('amount_type', '<>', 'MP_HOLD')->get() as $l) { $m = isset($om[$l->order_id]) ? substr((string) $om[$l->order_id], 0, 7) : substr((string) ($l->posted_date ?: $l->deposit_date), 0, 7); $sp[$m] = ($sp[$m] ?? 0) + (float) $l->amount; }
        foreach (DB::table('t_sales as t')->join('drp_items as i', 'i.id', '=', 't.fk_drp_item')->where('t.fk_id_branch', $shop)->get(['i.*', 't.d_order as sd']) as $it) $sp[substr((string) $it->sd, 0, 7)] += \App\Services\DsMatch::supplierRefund($it);
        foreach ($ours as $m => $o) $sp[$m] -= $o['cost'];
        $sp['2026-10'] += (float) \App\Services\MarketplaceFiles::readEbay(base_path('tests/fixtures/golden_ad/Transaction report Aug-Oct 2026.csv'))['skipped']['amount'];
        $adCredit = ['2026-08' => -0.54, '2026-09' => 0.54, '2026-10' => 0];
        foreach ($exp['months'] as $m => $e) $this->assertEquals($e['saleProfit'] / 100, round($sp[$m] + $adCredit[$m], 2), "$m profit by sale month");
        $this->assertEquals($exp['total']['saleProfit'] / 100, round(array_sum($sp), 2), 'three months together: equal to the penny, no adjustment');
        // the money: our settlements count by payout; with the lines still waiting for their payout and the money held, the net is Audit Desk's to the penny
        $all = DB::table('fin_settlement_lines')->where('branch_id', $shop)->sum('amount'); $held = DB::table('fin_settlement_lines')->where('branch_id', $shop)->where('amount_type', 'MP_HOLD')->sum('amount');
        $wait = \App\Services\MarketplaceFiles::readEbay(base_path('tests/fixtures/golden_ad/Transaction report Aug-Oct 2026.csv'))['skipped']['amount'];
        $this->assertEquals($exp['total']['net'] / 100, round((float) $all - (float) $held + (float) $wait, 2), 'net of the three months');
    }
}
