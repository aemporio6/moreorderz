<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 09-12 20:58: the Focus – tick shops / marketplaces / companies / people / brands, every screen shows only that; it never widens. */
class FocusTest extends TestCase
{
    public function test_focus_narrows_every_screen(): void
    {
        $f = fn ($t, $d) => DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $eb = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'FEBAY']); $am = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'FAMZ']);
        $va = $f('t_account', ['fk_id_ent' => 1, 'account_code' => 'F' . random_int(100, 999), 'first_name' => 'Focus', 'sur_name' => 'Seller', 'f_active' => 1]);
        $s1 = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $eb, 'shop_no' => 'F1', 'iso_branch' => 'F1', 'shop_name' => 'Focus Ebay', 'f_active' => 1, 'fk_id_seller' => $va]);
        $s2 = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $am, 'shop_no' => 'F2', 'iso_branch' => 'F2', 'shop_name' => 'Focus Amazon', 'f_active' => 1]);
        $this->actingAs($this->owner);
        $o = $this->getJson('/api/focus')->assertOk()->json(); $this->assertContains($s1, array_column($o['shops'], 'id')); $this->assertContains($va, array_column($o['people'], 'id'));
        $this->postJson('/api/focus', ['people' => [$va]])->assertOk();
        $rows = array_column($this->getJson('/api/marketplace-ops')->json('rows'), 'shop'); $this->assertContains('Focus Ebay', $rows); $this->assertNotContains('Focus Amazon', $rows);
        $this->postJson('/api/focus', ['marketplaces' => [$am], 'people' => [$va]])->assertOk();      // Amazon AND that person → nothing
        $this->assertSame([], $this->getJson('/api/marketplace-ops')->json('rows'));
        $this->assertTrue(\App\Services\Perm::shopAllowed(\App\Models\User::find($this->owner->id), $s2), 'opening a shop is not decided by the focus');
        $this->postJson('/api/focus', [])->assertOk();
        $this->assertContains('Focus Amazon', array_column($this->getJson('/api/marketplace-ops')->json('rows'), 'shop'));
        // a person limited to one shop can not widen by the focus
        $u = $this->makeUser('VA'); \App\Services\Perm::setScope($u->id, 'SHOP', [$s1], $this->owner->id); \App\Services\Perm::setUser($u->id, 'connect.hubs', 'GRANTED', 'test', null, $this->owner->id); \App\Services\Perm::flush();
        $this->actingAs(\App\Models\User::find($u->id));
        $this->assertNotContains($s2, array_column($this->getJson('/api/focus')->json('shops'), 'id'));
        $this->postJson('/api/focus', ['shops' => [$s2]])->assertOk(); $this->assertSame(['Focus Ebay'], array_column($this->getJson('/api/marketplace-ops')->json('rows'), 'shop'));
        $this->assertStringContainsString('async function focusPick(', (string) file_get_contents(public_path('app/app.js')));
    }
}
