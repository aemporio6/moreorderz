<?php

namespace Tests\Feature;

use App\Services\Mask;
use App\Services\Perm;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 1.2: each person sees only what is his – a VA only his shops and no cost / profit; warehouse no money; the Owner everything. */
class RoleScopeTest extends TestCase
{
    public function test_a_va_sees_his_shop_only_and_no_cost_or_profit_and_warehouse_no_money(): void
    {
        $f = fn ($t, $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $mine = $f('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'Mine Shop', 'iso_branch' => 'MN1', 'f_active' => 1]);
        $other = $f('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'Hidden Shop', 'iso_branch' => 'HD1', 'f_active' => 1]);
        $p = $f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'RS-SKU', 'product_name_vendor' => 'Role scope bowl', 'f_active' => 1, 'raw_price' => 4.44, 'landing_price' => 5.55, 'sale_price' => 9.99]);
        DB::table('t_product_visibility')->insert(['fk_id_product' => $p, 'fk_id_marketplace' => 1, 'visibility_mode' => 'POOL', 'created_at' => now()]);      // a pool product: every shop may sell it
        $va = $this->makeUser('VA'); Perm::setScope($va->id, 'SHOP', [$mine], $this->owner->id); $wh = $this->makeUser('WAREHOUSE'); $mg = $this->makeUser('MANAGER');

        // money: what a thing cost / earned never reaches a VA or the warehouse; a selling price does; the manager and the Owner see it
        foreach ([$va, $wh] as $u) { $hid = Mask::hidden('product', $u); $this->assertContains('landing_price', $hid); $this->assertNotContains('sale_price', $hid); }
        $this->assertNotContains('landing_price', Mask::hidden('product', $mg)); $this->assertNotContains('landing_price', Mask::hidden('product', $this->owner));
        $row = collect($this->actingAs($va)->getJson('/api/list/product?per_page=100')->assertOk()->json('rows'))->firstWhere('id', $p);
        if ($row) { $this->assertArrayNotHasKey('landing_price', $row); $this->assertArrayNotHasKey('raw_price', $row); }
        $labels = collect($this->actingAs($va)->getJson("/api/page/product/$p")->assertOk()->json('sections'))->flatten(1)->pluck('label')->all();
        $this->assertNotContains('Expected unit cost', $labels, 'the record page hides the cost too'); $this->assertContains('Sale price', $labels);
        $inv = $this->actingAs($wh)->getJson('/api/inventory')->assertOk()->json(); $this->assertTrue($inv['no_money']);
        foreach ($inv['rows'] as $x) { $this->assertArrayNotHasKey('value', $x); $this->assertArrayNotHasKey('cost', $x); }
        $this->assertArrayNotHasKey('value', $inv['summary'] ?? []);
        $this->assertArrayHasKey('value', $this->actingAs($this->owner)->getJson('/api/inventory')->assertOk()->json('summary'));

        // shops: the VA's filters and lists never name a shop that is not his
        $this->assertSame([$mine], Perm::shops($va));
        $names = array_column($this->actingAs($va)->getJson('/api/tasks?scope=all')->assertOk()->json('shops') ?? [], 'name');
        $this->assertNotContains('HD1 Hidden Shop', $names); $this->assertNotContains('Hidden Shop', array_map(fn ($n) => trim(preg_replace('/^\S+\s/', '', $n)), $names));
        $shops = array_column($this->getJson('/api/list/shop?per_page=100')->json('rows') ?? [], 'id');
        $this->assertNotContains($other, $shops);
    }
}
