<?php

namespace Tests\Feature;

use App\Services\Decisions;
use App\Services\Forecasts;
use App\Services\RecordService;
use App\Services\Today;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 5.2: demand per product and cash for 13 weeks – on the page, Today, the decisions and Ask; reads only. */
class ForecastsTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    public function test_demand_and_cash_for_13_weeks_reach_today_the_decisions_and_ask_without_writing(): void
    {
        $this->actingAs($this->owner);
        $shop = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '81', 'shop_name' => 'Forecast shop', 'iso_branch' => 'FC81', 'f_active' => 1, 'fk_id_marketplace' => 1]);
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'FC-1', 'product_name_vendor' => 'Forecast lamp', 'f_active' => 1, 'raw_price' => 4, 'landing_price' => 5]);
        for ($i = 1; $i <= 30; $i++) $this->f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'fk_id_marketplace' => 1, 'fk_product_id' => $p, 'order_no' => 'FC-O' . $i, 'sku' => 'FC-1', 'sale_source' => 'active', 'status' => 'Confirmed',
            'd_order' => date('Y-m-d', strtotime('-' . ($i * 3) . ' days')), 'qty' => 3, 'total_amount' => 30, 'total_amount_gbp' => 30]);
        $icc = DB::table('icc_results')->count();

        $d = $this->getJson('/api/forecasts?fresh=1')->assertOk()->json();
        $row = collect($d['demand']['rows'])->firstWhere('sku', 'FC-1');
        $this->assertNotNull($row);
        $this->assertSame(30, $row['monthly'], '90 units in 90 days = 30 a month');
        $this->assertGreaterThan(80, $row['demand_13w']);
        $this->assertSame(0, $row['available']); $this->assertSame('RED', $row['status']); $this->assertGreaterThan(0, $row['order_qty']);
        $this->assertFalse($row['board'], 'the order board has not run on it');
        $this->assertCount(Forecasts::WEEKS + 1, $d['cash']['rows'], '13 weeks + later');
        $this->assertNotEmpty($d['cash']['planned'], 'the order the demand says to place is planned cash out');
        foreach ($d['cash']['rows'] as $r) $this->assertLessThanOrEqual($r['balance'] + 0.001, $r['with_orders']);
        $this->assertArrayHasKey('short_with_orders', $d['cash']); $this->assertArrayHasKey('lowest_with_orders', $d['cash']);

        $this->assertSame($icc, DB::table('icc_results')->count(), 'a forecast never writes the order board');
        $this->assertNull(DB::table('t_product_vendors')->where('id', $p)->value('icc_run_at'));

        $lines = collect(Today::for($this->owner, 1)['lines'])->where('kind', 'forecast');
        $this->assertTrue($lines->contains(fn ($l) => str_contains($l['title'], 'to order in the next 14 days (forecast)') && str_contains($l['why'], 'FC-1')));
        $this->assertTrue(collect(Decisions::all(1)['items'])->contains(fn ($x) => $x['code'] === 'ORDER_NOW' && str_contains($x['title'], 'FC-1') && str_contains($x['why'], 'demand forecast')));

        $a = $this->postJson('/api/ask', ['q' => 'how much cash in the next weeks?'])->assertOk()->json();
        $this->assertStringContainsString('lowest in 13 weeks', $a['title']);
        $this->assertTrue(collect($a['figures'])->contains('label', 'With the planned orders'));
        $o = $this->postJson('/api/ask', ['q' => 'what should I order?'])->json();
        $this->assertStringContainsString('FC-1', collect($o['lines'])->pluck('text')->implode(' '));
    }

    public function test_who_may_see_it(): void
    {
        $this->actingAs($this->makeUser('WAREHOUSE'));
        $this->getJson('/api/forecasts')->assertForbidden();
        $this->assertSame([], Forecasts::todayLines($this->makeUser('WAREHOUSE'), 1));
    }
}
