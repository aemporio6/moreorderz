<?php

namespace Tests\Feature;

use App\Services\Customers;
use App\Services\RecordLink;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** MR-0072: every buyer becomes one customer by itself and has a page with all orders, refunds and cases. */
class CustomersTest extends TestCase
{
    public function test_buyers_become_customers_and_the_page_shows_everything(): void
    {
        $shop = (int) DB::table('t_branches')->insertGetId(RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'Cust Shop', 'f_active' => 1, 'fk_id_marketplace' => 1, 'iso_branch' => 'C' . random_int(100, 999)]));
        $sale = fn (string $order, string $name, string $pc, array $x = []) => (int) DB::table('t_sales')->insertGetId(RecordService::fillNotNull('t_sales', $x + ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'order_no' => $order, 'd_order' => '2026-11-0' . random_int(1, 9), 'sku' => 'CU-1', 'product_info' => 'Brush',
            'qty' => 1, 'total_amount' => 10, 'profit' => 3, 'status' => 'Pending', 'ship_to_name' => $name, 'ship_to_postcode' => $pc, 'ship_to_city' => 'Leeds']));
        $ids = [$sale('CU-1001', 'Jane  Buyer', 'LS1 4AB'), $sale('CU-1002', 'jane buyer', 'ls14ab', ['d_order' => '2026-11-20']), $sale('CU-1003', 'Other Person', 'M1 1AA'), $sale('CU-1004', '', '')];
        DB::table('t_sales')->whereIn('id', $ids)->update(['fk_id_customer' => null]); DB::table('t_sales')->where('id', $ids[1])->update(['refunded_at' => '2026-11-25 10:00:00', 'refund_reason' => 'Damaged', 'refund_loss_amount' => 4]);
        $old = [$sale('CU-2001', '', '', ['cust_name' => 'Old Tool Buyer', 'ship_to_address' => '12 High Street, Leeds, LS2 9JT, United Kingdom']), $sale('CU-2002', '', '', ['cust_name' => 'old tool buyer', 'ship_to_address' => 'Flat 2, 12 High Street LS29JT']), $sale('CU-2003', '', '', ['cust_name' => 'Phone Only', 'cust_contacts' => '+44 7700 900123'])];
        DB::table('t_sales')->whereIn('id', $old)->update(['fk_id_customer' => null, 'ship_to_name' => null, 'ship_to_postcode' => null]);
        $r = Customers::sync(1); $this->assertSame([6, 4], [$r['linked'], $r['made']]); $r2 = Customers::sync(1); $this->assertSame([0, 0], [$r2['linked'], $r2['made']], 'the second run has nothing to do');
        $this->assertSame((int) DB::table('t_sales')->where('id', $old[0])->value('fk_id_customer'), (int) DB::table('t_sales')->where('id', $old[1])->value('fk_id_customer'), 'old-tool lines: the postcode inside the address tells the buyer');
        $this->assertSame('phone only|c:7700900123', DB::table('crm_customers')->where('id', DB::table('t_sales')->where('id', $old[2])->value('fk_id_customer'))->value('buyer_ref'));
        $c = (int) DB::table('t_sales')->where('id', $ids[0])->value('fk_id_customer'); $this->assertSame($c, (int) DB::table('t_sales')->where('id', $ids[1])->value('fk_id_customer'), 'the same name and postcode is the same customer');
        $this->assertNull(DB::table('t_sales')->where('id', $ids[3])->value('fk_id_customer'), 'no name or postcode: nobody is made up');
        $row = DB::table('crm_customers')->where('id', $c)->first(); $this->assertSame(['Jane  Buyer', '2026-11-20'], [$row->display_name, substr((string) $row->last_order_date, 0, 10)]);

        $this->actingAs($this->owner); $p = $this->getJson("/api/customer/$c")->assertOk()->json();
        $this->assertSame([2, 20.0, 6.0, 1, 50, 4.0], [$p['stats']['orders'], (float) $p['stats']['spent'], (float) $p['stats']['profit'], $p['stats']['refunds'], $p['stats']['refund_rate'], (float) $p['stats']['refund_loss']]);
        $this->assertSame(['CU-1002', '2026-11-25'], [$p['orders'][0]['order'], $p['orders'][0]['refunded']]); $this->assertSame('Leeds, ls14ab', $p['customer']['place']);
        $this->postJson("/api/customer/$c/flag", ['on' => true, 'notes' => 'Claims every time'])->assertOk(); $this->assertTrue($this->getJson("/api/customer/$c")->json('customer.flagged'));
        $this->assertSame("#/customer/$c", RecordLink::resolve('customer', 'Jane  Buyer', $this->owner)['url']);
        $rec = $this->getJson('/api/page/' . RecordService::formOfTable('t_sales') . '/' . $ids[0])->assertOk()->json(); $this->assertContains("#/customer/$c", array_column($rec['parents'] ?? [], 'url'), 'the order opens its customer');
        $l = $this->getJson('/api/customers')->assertOk()->json(); $this->assertSame([$c, 2, 1, 50], [$l['rows'][0]['id'], $l['rows'][0]['orders'], $l['rows'][0]['refunds'], $l['rows'][0]['refund_rate']], 'flagged and repeat buyers come first');
        $this->assertSame([4, 2, 1], [$l['totals']['customers'], $l['totals']['repeat'], $l['totals']['flagged']]); $this->assertSame(2, $this->getJson('/api/customers?only=repeat')->json('count')); $this->assertSame(1, $this->getJson('/api/customers?q=other')->json('count'));
        $this->getJson('/api/customer/999999')->assertStatus(404);
        /* owner 09-12 23:46: more filters from the back end with counts */
        $fl = collect($l['filters'])->keyBy('key'); $n = fn ($k) => array_map(fn ($o) => [$o[0], $o[2]], $fl[$k]['options']);
        $this->assertSame([['1', 2], ['2-3', 2]], $n('orders'));
        $this->assertSame(2, $this->getJson('/api/customers?orders=2-3')->json('count'));
        $this->assertSame(1, $this->getJson('/api/customers?orders=2-3&q=jane')->json('count'));
        $this->assertSame([['2-3', 1]], array_map(fn ($o) => [$o[0], $o[2]], collect($this->getJson('/api/customers?q=jane&spent=10-50')->json('filters'))->firstWhere('key', 'orders')['options']), 'counts follow the search and the other filters');
    }
}
