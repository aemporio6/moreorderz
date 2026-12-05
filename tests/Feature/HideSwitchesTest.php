<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\Hide;
use App\Services\Perm;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 9.1 (owner 05-12 04:08): "what each person may see" – a switch off on the access card takes the thing away at the source.
 * A Manager (sees nearly everything) with one switch off: the thing is in no answer; with the switch on again it is back.
 */
class HideSwitchesTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function hide(object $u, array $see): void { Hide::save((int) $u->id, $see, (int) $this->owner->id); Hide::flush(); Perm::flush(); }
    private function form(string $table): string { return (string) RecordService::formOfTable($table); }

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp(); \App\Services\Choices::set('SECURE_2FA', 'IF_SET_UP', 1);      // the sensitive zone (9.4) is its own test – here a login without two-step goes on
        $p = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => 'HS1', 'first_name' => 'Hidey', 'sur_name' => 'Person', 'current_passport_no' => 'LEAKPASS99', 'emergency_number' => '07000LEAK', 'f_active' => 1, 'l_party_type' => 'P']);
        $this->f('t_account_banks', ['fk_id_account' => $p, 'account_no' => '99887766', 'f_active' => 1]);
        $this->f('t_account_mobiles', ['fk_id_account' => $p, 'mobile_no' => '07111LEAKMOB', 'f_active' => 1]);
        $mpA = (int) DB::table('cat_marketplaces')->insertGetId(RecordService::fillNotNull('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'LeakBay', 'f_active' => 1]));
        $mpB = (int) DB::table('cat_marketplaces')->insertGetId(RecordService::fillNotNull('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'KeepZon', 'f_active' => 1]));
        $sA = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '81', 'shop_name' => 'Leakshop Bay', 'iso_branch' => 'LB81', 'f_active' => 1, 'fk_id_marketplace' => $mpA]);
        $sB = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '82', 'shop_name' => 'Keepshop Zon', 'iso_branch' => 'KZ82', 'f_active' => 1, 'fk_id_marketplace' => $mpB]);
        $pv = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'HIDE-SKU', 'product_name_vendor' => 'Hide lamp', 'sale_price' => 77.77, 'f_active' => 1]);
        foreach ([[$sA, $mpA, 'LEAKORD-BAY'], [$sB, $mpB, 'KEEPORD-ZON']] as [$s, $m, $no]) $this->f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $s, 'fk_id_marketplace' => $m, 'fk_product_id' => $pv, 'order_no' => $no, 'sku' => 'HIDE-SKU', 'sale_source' => 'active', 'status' => 'Confirmed', 'd_order' => date('Y-m-d'), 'qty' => 1, 'total_amount' => 555.55, 'total_amount_gbp' => 555.55]);
        $this->ids = compact('p', 'mpA', 'mpB', 'sA', 'sB', 'pv');
    }

    /** the answer without the words the person typed himself (a search echoes its own question) */
    private function body(string $url): string { $j = $this->getJson($url)->json(); if (is_array($j)) unset($j['q'], $j['query'], $j['hint']); return (string) json_encode($j); }

    public function test_bank_details_off_closes_the_bank_lists_and_the_numbers(): void
    {
        $m = $this->makeUser('MANAGER'); $this->actingAs($m); Context::set(1, $m->id); $bf = $this->form('t_account_banks');
        $this->assertTrue(Perm::has($m, "form:$bf:VIEW"), 'a Manager opens the bank accounts by his role');
        $this->hide($m, ['bank' => false]);
        $this->getJson("/api/list/$bf")->assertForbidden();
        $this->assertStringNotContainsString('99887766', $this->body('/api/people/' . $this->ids['p'] . '/header'));
        $hub = $this->getJson('/api/people-hub')->assertOk()->json();
        $this->assertNull(collect($hub['accounts'])->firstWhere('table', 't_account_banks'), 'not even counted in the People & Accounts bar');
        $this->assertStringNotContainsString('7766', $this->body('/api/find?q=99887766'));
        $this->hide($m, ['bank' => true]);
        $this->getJson("/api/list/$bf")->assertStatus(in_array($this->getJson("/api/list/$bf")->status(), [200, 428], true) ? $this->getJson("/api/list/$bf")->status() : 200);      // open again (200, or the two-step door 428)
    }

    public function test_personal_details_off_takes_id_numbers_and_the_personal_lists_away(): void
    {
        $m = $this->makeUser('MANAGER'); $this->actingAs($m); Context::set(1, $m->id); $pf = $this->form('t_account'); $p = $this->ids['p'];
        $this->hide($m, ['personal' => false]);
        $this->getJson('/api/list/' . $this->form('t_account_mobiles'))->assertForbidden();
        foreach (["/api/list/$pf?q=Hidey", "/api/page/$pf/$p", "/api/record/$pf/$p", "/api/people/$p/header"] as $url) { $b = $this->body($url);
            foreach (['LEAKPASS99', '07000LEAK', '07111LEAKMOB'] as $leak) $this->assertStringNotContainsString($leak, $b, "$url must not carry $leak"); }
        $this->assertStringContainsString('Hidey', $this->body("/api/list/$pf?q=Hidey"), 'the person himself is still there');
    }

    public function test_selling_prices_and_sales_figures_off(): void
    {
        $m = $this->makeUser('MANAGER'); $this->actingAs($m); Context::set(1, $m->id); $prodF = $this->form('t_product_vendors'); $saleF = $this->form('t_sales');
        $pv = $this->ids['pv']; $cols = '&cols=SKU_VENDOR,sale_price';
        $this->assertStringContainsString('77.77', $this->body("/api/record/$prodF/$pv"), 'before: the price is there');
        $this->assertStringContainsString('77.77', $this->body("/api/list/$prodF?q=HIDE-SKU$cols"), 'before: the price column can be shown');
        $this->hide($m, ['prices' => false]);
        foreach (["/api/page/$prodF/$pv", "/api/record/$prodF/$pv", "/api/list/$prodF?q=HIDE-SKU$cols", "/api/list/$prodF?q=HIDE-SKU&per_page=250"] as $url) $this->assertStringNotContainsString('77.77', $this->body($url), $url);
        $this->assertStringNotContainsString('77.77', $this->body('/api/inventory?q=HIDE-SKU'));
        $this->assertNotContains('sale_price', collect($this->getJson("/api/form/$prodF")->assertOk()->json('sections'))->flatMap(fn ($x) => array_column($x['fields'], 'col'))->all(), 'not a box on his form');
        $this->assertNotContains('sale_price', array_column($this->getJson("/api/list/$prodF?q=HIDE-SKU")->json('all_columns'), 'name'), 'not even a column he can add');
        $this->postJson("/api/record/$prodF/$pv", ['values' => ['sku_vendor' => 'HIDE-SKU', 'product_name_vendor' => 'Hide lamp 2', 'price' => '']])->assertOk();
        $this->assertSame(77.77, (float) DB::table('t_product_vendors')->where('id', $pv)->value('sale_price'), 'his save never wipes the price he can not see');
        $this->assertSame('Hide lamp 2', DB::table('t_product_vendors')->where('id', $pv)->value('product_name_vendor'), 'the rest of his save goes in');
        $this->hide($m, ['prices' => true, 'sales' => false]);
        $b = $this->body("/api/list/$saleF?q=KEEPORD-ZON"); $this->assertStringContainsString('KEEPORD-ZON', $b, 'the order itself stays – it is the work'); $this->assertStringNotContainsString('555.55', $b);
        $this->assertSame('Sales figures are not shown to you', $this->postJson('/api/ask', ['q' => 'sales this month'])->json('title'));
        $this->assertFalse(Perm::has($m, 'report:sales_by_shop') && Perm::has($m, 'report:sales_daily'), 'sales reports closed');
    }

    public function test_a_marketplace_off_takes_its_shops_orders_and_figures_away(): void
    {
        $m = $this->makeUser('MANAGER'); $this->actingAs($m); Context::set(1, $m->id); $saleF = $this->form('t_sales');
        $this->assertStringContainsString('LEAKORD-BAY', $this->body("/api/list/$saleF?q=LEAKORD"));
        $this->hide($m, ['mp:' . $this->ids['mpA'] => false]);
        foreach (["/api/list/$saleF?per_page=250", '/api/list/' . $this->form('t_branches') . '?per_page=250', '/api/find?q=LEAKORD-BAY', '/api/find?q=Leakshop', '/api/search?q=LEAKORD'] as $url) { $b = $this->body($url);
            $this->assertStringNotContainsString('LEAKORD-BAY', $b, $url); $this->assertStringNotContainsString('Leakshop Bay', $b, $url); }
        $this->assertStringContainsString('KEEPORD-ZON', $this->body("/api/list/$saleF?q=KEEPORD"), 'the other marketplace stays');
        $this->getJson('/api/list/' . $saleF . '?shop=' . $this->ids['sA'])->assertForbidden();
    }

    public function test_cost_and_partners_off_and_the_owner_is_never_limited(): void
    {
        $m = $this->makeUser('MANAGER'); $this->actingAs($m); Context::set(1, $m->id);
        $this->hide($m, ['cost' => false, 'partners' => false]);
        $this->assertFalse(\App\Services\Mask::money($m)); $this->assertFalse(Perm::has($m, 'partners.SEE'));
        $boot = $this->getJson('/api/boot')->assertOk()->json();      // the whole menu is worked out with the switches off (found by the browser sweep: it broke once)
        $this->assertNotEmpty($boot['menu']);
        $this->assertStringNotContainsString('#/partners', json_encode($boot['menu']), 'no partners line in his menu');
        $af = $this->form('fin_investor_agreements'); if ($af !== '') $this->getJson("/api/list/$af")->assertForbidden();
        Hide::save((int) $this->owner->id, ['bank' => false, 'cost' => false], (int) $this->owner->id); Hide::flush();
        $this->assertSame([], Hide::of($this->owner), 'the real Owner sees everything, whatever is stored');
    }

    public function test_the_switches_are_on_the_access_card_and_saved_with_history(): void
    {
        $m = $this->makeUser('VA'); $this->actingAs($this->owner);
        $card = collect($this->getJson('/api/access-cards')->assertOk()->json('cards'))->firstWhere('id', $m->id);
        $this->assertSame(['bank', 'personal', 'cost', 'prices', 'sales', 'partners'], array_slice(array_column($card['see'], 'key'), 0, 6));
        $this->assertTrue(collect($card['see'])->contains(fn ($x) => ! empty($x['marketplace']) && $x['label'] === 'LeakBay'));
        $r = $this->postJson('/api/access-cards/' . $m->id, ['see' => ['prices' => false]])->assertOk()->json();
        $this->assertFalse(collect($r['card']['see'])->firstWhere('key', 'prices')['see']);
        $this->assertTrue(DB::table('sys_audit_log')->where('table_name', 't_users')->where('record_id', $m->id)->where('reason', 'like', '%may see%')->exists());
        $this->actingAs($m); $this->postJson('/api/access-cards/' . $m->id, ['see' => ['prices' => true]])->assertForbidden();
    }
}
