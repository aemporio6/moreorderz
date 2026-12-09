<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 13.3: Marketplace operations – one tab per marketplace, dropdowns Company → Marketplace → Account → Month, everything of the accounts. */
class MarketplaceOpsTest extends TestCase
{
    public function test_tabs_filters_numbers_and_a_persons_own_shops(): void
    {
        $f = fn ($t, $d) => DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $eb = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'EBAY']); $am = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'AMAZON']);
        $s1 = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $eb, 'shop_no' => 'E1', 'iso_branch' => 'E1', 'shop_name' => 'Ebay One', 'f_active' => 1]);
        $s2 = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $am, 'shop_no' => 'A1', 'iso_branch' => 'A1', 'shop_name' => 'Amazon One', 'f_active' => 1]);
        $m = date('Y-m');
        $f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $s1, 'order_no' => 'O1', 'd_order' => $m . '-02', 'status' => 'Confirmed', 'total_amount_gbp' => 25, 'sale_source' => 'active']);
        $f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $s1, 'order_no' => 'O2', 'd_order' => $m . '-03', 'status' => 'Confirmed', 'total_amount_gbp' => 15, 'sale_source' => 'active']);
        DB::table('fin_settlement_lines')->insert(RecordService::fillNotNull('fin_settlement_lines', ['company_id' => 1, 'branch_id' => $s1, 'settlement_id' => 'S', 'order_id' => 'O1', 'transaction_type' => 'Refund', 'amount_type' => 'X', 'bucket' => 'REFUND', 'amount' => -5, 'currency' => 'GBP', 'posted_date' => $m . '-04', 'row_hash' => md5('r1')]));
        $this->actingAs($this->owner);
        $d = $this->getJson('/api/marketplace-ops')->assertOk()->json(); $this->assertArrayHasKey('filters', $d, json_encode($d));
        $this->assertContains('EBAY', array_column($d['filters']['marketplaces'], 'key')); $this->assertContains('AMAZON', array_column($d['filters']['marketplaces'], 'key'));
        $e = $this->getJson('/api/marketplace-ops?marketplace=EBAY')->assertOk()->json();
        $this->assertSame(['Ebay One'], array_column($e['rows'], 'shop')); $this->assertSame(2, $e['kpis']['orders']); $this->assertEquals(40, $e['kpis']['sales']); $this->assertEquals(-5, $e['kpis']['refunds']);
        $this->assertSame(['Ebay One'], array_column($e['filters']['shops'], 'name'));      // the account dropdown follows the marketplace
        $this->assertSame([], $this->getJson("/api/marketplace-ops?marketplace=EBAY&shop=$s2")->json('rows'));
        $this->assertSame(['Amazon One'], array_column($this->getJson('/api/marketplace-ops?q=amazon')->assertOk()->json('rows'), 'shop'));
        // 13.6: several choices with ticks, and search anything (an order number finds its account and the line)
        $both = $this->getJson('/api/marketplace-ops?marketplace=EBAY,AMAZON')->assertOk()->json('rows'); $this->assertEqualsCanonicalizing(['Ebay One', 'Amazon One'], array_column($both, 'shop'));
        $this->assertCount(2, $this->getJson("/api/marketplace-ops?shop[]=$s1&shop[]=$s2")->json('rows'));
        $o = $this->getJson('/api/marketplace-ops?q=O2')->assertOk()->json();
        $this->assertSame(['Ebay One'], array_column($o['rows'], 'shop')); $this->assertSame('Order', $o['found'][0]['kind']); $this->assertStringContainsString('O2', $o['found'][0]['what']);
        $this->assertStringContainsString('function apMulti(', (string) file_get_contents(public_path('app/app.js')));
        // any words, any order: the shop's order by part of its number and the account name
        $w = $this->getJson('/api/marketplace-ops?q=' . rawurlencode('O1 Refund'))->json('found'); $this->assertContains('Money line', array_column($w, 'kind'));
        $this->assertStringContainsString('function apMatch(', (string) file_get_contents(public_path('app/app.js')));
        // a VA sees only his own accounts
        $va = $this->makeUser('VA'); \App\Services\Perm::setScope($va->id, 'SHOP', [$s2], $this->owner->id); \App\Services\Perm::setUser($va->id, 'connect.hubs', 'GRANTED', 'test', null, $this->owner->id); \App\Services\Perm::flush();
        $this->actingAs(\App\Models\User::find($va->id));
        $this->assertSame(['Amazon One'], array_column($this->getJson('/api/marketplace-ops')->assertOk()->json('rows'), 'shop'));
        $this->assertSame('#/hubs', DB::table('sidebar_modules')->where('module_name', 'Marketplace operations')->value('url'));
        $this->assertStringContainsString('pageMarketOps(', (string) file_get_contents(public_path('app/app.js')));
    }
}
