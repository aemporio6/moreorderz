<?php

namespace Tests\Feature;

use App\Services\Alarms;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 3.3: alarms – each found once, on the Today of who fixes it, gone when fixed, never again after "Not a problem". */
class AlarmsTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function open(string $code): \Illuminate\Support\Collection { return DB::table('sys_alarms')->where('code', $code)->where('status', 'OPEN')->get(); }

    public function test_each_alarm_is_found_once_and_goes_when_fixed(): void
    {
        $this->actingAs($this->owner); $today = date('Y-m-d');
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'AL-1', 'product_name_vendor' => 'Alarm lamp', 'f_active' => 1]);
        $a = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '51', 'shop_name' => 'Shop A', 'iso_branch' => 'A51', 'f_active' => 1, 'fk_id_marketplace' => 1]);
        $b = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '52', 'shop_name' => 'Shop B', 'iso_branch' => 'B52', 'f_active' => 1, 'fk_id_marketplace' => 1]);
        // a sale that lost money · the same order in two shops
        $loss = $this->f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $a, 'fk_id_marketplace' => 1, 'fk_product_id' => $p, 'order_no' => 'AL-ORD-1', 'sku' => 'AL-1', 'sale_source' => 'active', 'd_order' => $today, 'total_amount' => 10, 'cost_gbp' => 13.5, 'profit' => -3.5]);
        $this->f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $b, 'fk_id_marketplace' => 1, 'fk_product_id' => $p, 'order_no' => 'AL-ORD-1', 'sku' => 'AL-1', 'sale_source' => 'active', 'd_order' => $today, 'total_amount' => 10, 'profit' => 2]);
        // a price typed wrong (10 → 1) and a normal one (10 → 11)
        DB::table('sys_audit_log')->insert(['fk_id_ent' => 1, 'table_name' => 't_product_marketplace_prices', 'record_id' => 7, 'action' => 'UPDATE', 'changes_json' => json_encode(['sale_price' => [10, 1]]), 'user_id' => $this->owner->id, 'created_at' => now()]);
        DB::table('sys_audit_log')->insert(['fk_id_ent' => 1, 'table_name' => 't_product_marketplace_prices', 'record_id' => 8, 'action' => 'UPDATE', 'changes_json' => json_encode(['sale_price' => [10, 11]]), 'user_id' => $this->owner->id, 'created_at' => now()]);
        // two payments of one supplier, same amount, 2 days apart
        $sup = (int) RecordService::save('t_src_suppliers', ['supplier_name' => 'Alarm Supplier'])['id'];
        foreach (['2026-11-20', '2026-11-22'] as $i => $d) $this->f('t_src_payments', ['fk_id_ent' => 1, 'fk_id_supplier' => $sup, 'payment_code' => 'AL-PAY-' . $i, 'payment_date' => date('Y-m-d', strtotime("-" . (3 - $i) . " days")), 'base_amount' => 500, 'status' => 'PAID', 'f_active' => 1]);

        $f = $this->postJson('/api/alarms/scan')->assertOk()->json('found');
        $this->assertSame(['NEG_MARGIN' => 1, 'PRICE_JUMP' => 1, 'BUY_PRICE_JUMP' => 0, 'DUP_ORDER' => 1, 'DUP_PAYMENT' => 1], $f);
        $this->assertStringContainsString('lost 3.50', $this->open('NEG_MARGIN')[0]->title);
        $this->assertStringContainsString('10.00 → 1.00 (-90 %)', $this->open('PRICE_JUMP')[0]->title);
        $this->assertStringContainsString('is in 2 shops', $this->open('DUP_ORDER')[0]->title);
        $this->assertStringContainsString('Paid twice? AL-PAY-0 and AL-PAY-1', $this->open('DUP_PAYMENT')[0]->title);
        Alarms::scan(1); $this->assertSame(4, DB::table('sys_alarms')->count(), 'never twice for the same thing');

        // on the Today of who fixes it
        $own = collect($this->getJson('/api/today')->json('lines'))->where('kind', 'alarm');
        $this->assertCount(4, $own);
        $fin = $this->makeUser('FINANCE'); $fl = collect($this->actingAs($fin)->getJson('/api/today')->json('lines'))->where('kind', 'alarm')->pluck('url')->all();
        $this->assertEqualsCanonicalizing(['#/alarms?code=DUP_ORDER', '#/alarms?code=DUP_PAYMENT'], $fl, 'finance gets the money ones, not prices');
        $this->assertEmpty(collect($this->actingAs($this->makeUser('VA'))->getJson('/api/today')->json('lines'))->where('kind', 'alarm'));

        // fixed → gone by itself; "Not a problem" → never again
        DB::table('t_sales')->where('id', $loss)->update(['profit' => 1.2]);
        $this->actingAs($this->owner); Alarms::scan(1);
        $this->assertCount(0, $this->open('NEG_MARGIN')); $this->assertSame('CLEARED', DB::table('sys_alarms')->where('code', 'NEG_MARGIN')->value('status'));
        $id = (int) $this->open('PRICE_JUMP')[0]->id;
        $this->actingAs($fin)->postJson("/api/alarms/$id/dismiss")->assertStatus(422);      // prices are fixed by the Owner / Manager
        $this->actingAs($this->owner)->postJson("/api/alarms/$id/dismiss")->assertOk();
        Alarms::scan(1); $this->assertSame('DISMISSED', DB::table('sys_alarms')->where('id', $id)->value('status'));
        $pg = $this->getJson('/api/alarms')->assertOk()->json();
        $this->assertCount(2, $pg['rows']); $this->assertCount(4, $pg['watched']);
        $this->actingAs($this->makeUser('VA'))->getJson('/api/alarms')->assertStatus(403);
    }

    public function test_a_product_bought_much_dearer_than_before_is_shown_even_when_the_sale_shows_a_profit(): void
    {
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'JUMP-1', 'product_name_vendor' => 'Jump mug', 'f_active' => 1]); $d = fn (int $ago) => date('Y-m-d', strtotime("-$ago days"));
        foreach ([[60, 5.0], [50, 5.2], [40, 4.9]] as $i => [$ago, $r]) $this->f('t_sales', ['fk_id_ent' => 1, 'fk_product_id' => $p, 'sku' => 'JUMP-1', 'order_no' => "J-OLD-$i", 'qty' => 1, 'bought_rate' => $r, 'bought_date' => $d($ago), 'sale_rate' => 9, 'total_amount_gbp' => 9]);
        $new = $this->f('t_sales', ['fk_id_ent' => 1, 'fk_product_id' => $p, 'sku' => 'JUMP-1', 'order_no' => 'J-NEW', 'qty' => 1, 'bought_rate' => 15, 'bought_date' => $d(2), 'sale_rate' => 20, 'total_amount_gbp' => 20]);
        $ok = $this->f('t_sales', ['fk_id_ent' => 1, 'fk_product_id' => $p, 'sku' => 'JUMP-1', 'order_no' => 'J-OK', 'qty' => 1, 'bought_rate' => 5.5, 'bought_date' => $d(1), 'sale_rate' => 9, 'total_amount_gbp' => 9]);
        Alarms::scan(1); $a = $this->open("BUY_PRICE_JUMP")->keyBy("ref_key");
        $this->assertTrue($a->has("buy:$new"), 'bought for 15, it used to cost about 5 – shown although it sold for 20'); $this->assertFalse($a->has("buy:$ok"), 'a normal price is not shown');
        $this->assertStringContainsString('it used to cost 5.00', $a["buy:$new"]->title); $this->assertStringContainsString('sold for 20.00', $a["buy:$new"]->detail);
    }
}
