<?php

namespace Tests\Feature;

use App\Services\Perm;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 1.4: each role's own Home – his work, his shops, never the Owner's money. */
class RoleDashboardTest extends TestCase
{
    public function test_each_role_gets_his_own_tiles_and_never_the_owners_numbers(): void
    {
        $f = fn ($t, $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $mine = $f('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'Dash Mine', 'iso_branch' => 'DM1', 'f_active' => 1]);
        $other = $f('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'Dash Other', 'iso_branch' => 'DO1', 'f_active' => 1]);
        foreach ([[$mine, 'D-MINE-1'], [$mine, 'D-MINE-2'], [$other, 'D-OTHER-1']] as [$b, $o]) $f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $b, 'order_no' => $o, 'd_order' => date('Y-m-d'), 'qty' => 1, 'status' => 'Pending', 'wh_status' => 'RESERVED', 'dispatch_by' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
        $va = $this->makeUser('VA'); Perm::setScope($va->id, 'SHOP', [$mine], $this->owner->id);
        $cards = fn ($u) => collect($this->actingAs($u)->getJson('/api/home')->assertOk()->json('cards'))->keyBy('label');
        $v = $cards($va);
        $this->assertSame(2, (int) $v['Orders of my shops to send']['value'], 'only the orders of his own shop'); $this->assertSame('err', $v['Orders of my shops to send']['tone'], 'late orders show red');
        foreach (['Stock value (at cost)', 'Sales this month', 'What to do next', 'Supplier payments due', 'Ledger', 'System health', 'Needs action (everyone)'] as $owner) $this->assertArrayNotHasKey($owner, $v->all(), "a VA never sees \"$owner\"");
        $w = $cards($this->makeUser('WAREHOUSE'));
        foreach (['Orders to send', 'Units to put away', 'Stock counts open', 'Held units'] as $k) $this->assertArrayHasKey($k, $w->all());
        $this->assertArrayNotHasKey('Stock value (at cost)', $w->all()); $this->assertSame('#/work', $w['Orders to send']['go']);
        $fi = $cards($this->makeUser('FINANCE')); foreach (['Statements to book', 'Payouts not on the bank yet', 'Months to lock'] as $k) $this->assertArrayHasKey($k, $fi->all());
        $o = $cards($this->owner); $this->assertArrayHasKey('Stock value (at cost)', $o->all()); $this->assertArrayNotHasKey('Orders of my shops to send', $o->all());
    }
}
