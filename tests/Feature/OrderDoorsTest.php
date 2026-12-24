<?php

namespace Tests\Feature;

use App\Services\DispatchService as Dispatch;
use App\Services\RecordService;
use App\Services\SaleLines;
use App\Services\SalesService as Sales;
use App\Services\StockService as Stock;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Audit 24-12, part 3: an order off the straight road (changed, sent again in a file, cancelled half way, refunded, deleted) never leaves units in the wrong place. */
class OrderDoorsTest extends TestCase
{
    private int $p; private int $bin; private int $car; private int $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $f = fn ($t, $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        \App\Services\Settings::set('WH_SCAN_CONFIRM_PACK', 'N', 1); $this->actingAs($this->owner);
        $mp = $f('cat_marketplaces', ['fk_id_ent' => 1]);
        $this->p = $f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'CUP-1', 'product_name_vendor' => 'Cup', 'stock' => 0, 'f_active' => 1, 'e_product_type' => 'pool']);
        $this->bin = $f('cat_inventory_locations', ['location_name' => 'A-1', 'kind' => 'BIN', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1, 'pick_seq' => 1]);
        $this->car = $f('t_carriers', ['fk_id_ent' => 1, 'carrier_name' => 'Carrier A', 'f_active' => 1]);
        $this->shop = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => 'S1', 'iso_branch' => 'S1', 'shop_name' => 'Shop A', 'f_active' => 1, 'fk_id_main_location' => $this->bin, 'fk_id_default_carrier' => $this->car, 'fulfilment_channel' => 'SELF']);
        Stock::receive(1, [['product' => $this->p, 'qty' => 10, 'location' => $this->bin, 'unit_cost' => 4]], 'GRN', 1);
    }

    protected function tearDown(): void
    {
        $c = Stock::selfCheck(1); $this->assertSame([0, 0, true], [$c['mismatch'], $c['negative_balances'], $c['value_matches_ledger']], 'stock, lots, movements and the books agree');
        parent::tearDown();
    }

    private function order(int $qty, string $no = 'O1'): int { return Sales::intake($this->shop, [['order_no' => $no, 'd_order' => date('Y-m-d'), 'sku' => 'CUP-1', 'qty' => $qty, 'sale_rate' => 10]])['ids'][0]; }
    private function pick(int $sale): void { Dispatch::buildPickList(1, [$sale]); foreach (DB::table('wh_pick_task_lines')->where('fk_id_sale', $sale)->where('line_status', 'OPEN')->pluck('id') as $l) Dispatch::pick((int) $l); }
    private function pack(string $no = 'O1'): int { return Dispatch::pack(['order_no' => $no, 'branch' => $this->shop, 'tracking_no' => "T-$no", 'weight_g' => 100]); }
    private function ship(string $no = 'O1'): array { $h = Dispatch::openHandover($this->car); Dispatch::scan($h, "T-$no"); return Dispatch::closeHandover($h); }
    private function at(string $kind): int { return Stock::balance($this->p, Stock::systemLocation(1, $kind)); }
    private function refused(callable $f, string $words): void { try { $f(); $this->fail("not refused: $words"); } catch (\InvalidArgumentException|\RuntimeException $e) { $this->assertStringContainsString($words, $e->getMessage()); } }
    private function step(int $s): string { return (string) DB::table('t_sales')->where('id', $s)->value('wh_status'); }

    public function test_a_changed_quantity_is_picked_again_or_refused(): void
    {
        $s = $this->order(1); $this->pick($s); SaleLines::edit($s, ['qty' => 3]);
        $this->assertSame(['RESERVED', 7], [$this->step($s), Stock::available($this->p)]);
        $this->refused(fn () => $this->pack(), 'not fully picked');
        $this->pick($s); $this->pack(); $this->assertSame(1, $this->ship()['shipped']); $this->assertSame([0, 3], [$this->at('DISPATCH'), $this->at('SHIPPED')]);
        $this->refused(fn () => SaleLines::edit($s, ['qty' => 5]), 'already sent');
        $b = $this->order(2, 'O2'); Dispatch::buildPickList(1, [$b]); SaleLines::edit($b, ['qty' => 4]); $this->pick($b); $this->assertSame(4, $this->at('DISPATCH'), 'on a list and changed: the new quantity is picked, once');
        $this->refused(fn () => SaleLines::edit($b, ['qty' => 1]), 'already picked');
    }

    public function test_the_same_order_in_the_file_again_keeps_its_step(): void
    {
        $s = $this->order(2); $this->pick($s); $this->order(2); $this->assertSame('PICKED', $this->step($s));
        $this->pack(); $this->order(2); $this->assertSame('PACKED', $this->step($s));
        $this->assertSame(0, Sales::intake($this->shop, [['order_no' => 'O1', 'd_order' => date('Y-m-d'), 'sku' => 'CUP-1', 'qty' => 5, 'sale_rate' => 10]])['updated'], 'packed: the quantity of the file is not taken'); $this->assertSame(2, (int) DB::table('t_sales')->where('id', $s)->value('qty'));
        $this->ship(); $this->order(2); $this->assertSame(['SHIPPED', 1, 8], [$this->step($s), DB::table('wh_reservations')->where('fk_id_sale', $s)->count(), Stock::available($this->p)]);
        $this->postJson('/api/orders', ['branch' => $this->shop, 'order_no' => 'O1', 'd_order' => date('Y-m-d'), 'sku' => 'CUP-1', 'qty' => 9, 'sale_rate' => 10])->assertStatus(422)->assertJsonPath('message', 'This order is already picked, packed or sent, so its quantity stays as it is. Cancel the line and put the units back first.');
    }

    public function test_cancel_half_way_and_after_packing_brings_every_unit_home(): void
    {
        $s = $this->order(3); Dispatch::buildPickList(1, [$s]); Dispatch::pick((int) DB::table('wh_pick_task_lines')->where('fk_id_sale', $s)->value('id'), 1);
        $this->assertSame('PUTBACK', Dispatch::release($s, 'buyer')); $this->assertSame(1, Dispatch::putback($s)['units']); $this->assertSame([0, 10], [$this->at('DISPATCH'), Stock::available($this->p)]);
        $b = $this->order(2, 'O2'); $this->pick($b); $p = $this->pack('O2'); $this->refused(fn () => Dispatch::release($b, 'buyer'), 'Void its label');
        Dispatch::voidLabel($p, 'cancelled'); $this->assertSame('PUTBACK', Dispatch::release($b, 'buyer')); Dispatch::putback($b);
        $this->assertSame(['CANCELLED', 0, 10], [DB::table('wh_parcels')->where('id', $p)->value('status'), $this->at('DISPATCH'), Stock::available($this->p)]);
    }

    public function test_a_line_whose_units_are_out_cannot_be_deleted(): void
    {
        $s = $this->order(2); $this->pick($s); $this->refused(fn () => SaleLines::deleteLine($s), 'already picked');
        $this->pack(); $this->ship(); $this->refused(fn () => SaleLines::deleteLine($s), 'sent through the tool'); $this->refused(fn () => SaleLines::deleteMonth($this->shop, date('Y-m')), 'sent through the tool');
        $this->assertTrue(DB::table('t_sales')->where('id', $s)->exists());
    }

    public function test_refunds_before_the_month_is_confirmed(): void
    {
        $full = ['sale_rate' => '0', 'total_amount' => '0', 'nature' => 'Carrier', 'loss_amount' => '0', 'reason' => 'x'];
        $s = $this->order(2); $this->pick($s); $this->pack(); $this->ship(); SaleLines::refund($s, $full);
        Dispatch::receiveReturn(['sale' => $s, 'qty' => 2]); $this->assertSame([0, 10], [$this->at('SHIPPED'), Stock::balance($this->p)], 'sent, refunded, back');
        $this->refused(fn () => Dispatch::receiveReturn(['sale' => $s, 'qty' => 1, 'grade' => 'MISSING_ITEM', 'more' => 1]), 'Only 0 unit(s)');
        $b = $this->order(1, 'O2'); SaleLines::refund($b, ['sale_rate' => '8', 'total_amount' => '8'] + $full); $this->pick($b); $this->pack('O2'); $this->assertSame(1, $this->ship('O2')['shipped'], 'a part refund is still sent');
    }

    public function test_a_label_voided_after_the_scan_stays_here_and_short_orders_wait(): void
    {
        $s = $this->order(1); $this->pick($s); $p = $this->pack(); $h = Dispatch::openHandover($this->car); Dispatch::scan($h, 'T-O1'); Dispatch::voidLabel($p, 'wrong address');
        $x = Dispatch::closeHandover($h); $this->assertSame([0, 1, 1], [$x['shipped'], count($x['kept_back']), $this->at('DISPATCH')]);
        $b = $this->order(12, 'O2'); $this->pick($b); $this->refused(fn () => $this->pack('O2'), 'not fully picked');
        Stock::receive(1, [['product' => $this->p, 'qty' => 5, 'location' => $this->bin, 'unit_cost' => 4]], 'GRN', 2); Dispatch::fillShorts($this->p); $this->pick($b); $this->pack('O2'); $this->assertSame(1, $this->ship('O2')['shipped']); $this->assertSame(12, $this->at('SHIPPED'));
    }

    public function test_confirm_twice_and_numbers_that_are_too_big(): void
    {
        $this->order(1); Sales::confirmMonth($this->shop, date('Y-m'), true); $this->refused(fn () => Sales::confirmMonth($this->shop, date('Y-m'), true), 'already confirmed');
        $this->postJson('/api/stock/adjust', ['product' => $this->p, 'location' => $this->bin, 'qty' => 99999999999, 'reason' => 'typing'])->assertStatus(422);
        $this->postJson('/api/orders', ['branch' => $this->shop, 'order_no' => 'W', 'd_order' => '1900-01-01', 'sku' => 'CUP-1', 'qty' => 1, 'sale_rate' => 1])->assertStatus(422);
    }

    public function test_stock_alerts_shows_the_same_numbers_as_one_product_alone(): void
    {
        DB::table('t_product_vendors')->where('id', $this->p)->update(['f_alert_min_level' => 1, 'min_level' => 9]); $s = $this->order(2); $this->pick($s);
        $r = collect(\App\Services\StockAlerts::rows(1))->firstWhere('id', $this->p);
        $this->assertSame([8, 10, $this->bin], [$r['stock'], $r['on_hand'], $r['location']]); $this->assertSame([Stock::available($this->p), Stock::balance($this->p)], [$r['stock'], $r['on_hand']]);
    }
}
