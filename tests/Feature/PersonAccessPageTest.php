<?php

namespace Tests\Feature;

use App\Services\MoneyService as Money;
use App\Services\Perm;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 13.1 / 13.2 (owner 07-12 02:49): each person his own access – companies, shops, bank accounts – on one page; the people list with filters. */
class PersonAccessPageTest extends TestCase
{
    public function test_two_vas_get_different_shops_banks_and_companies_on_their_own_pages(): void
    {
        $f = fn ($t, $d) => DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $mp = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'eBay']);
        $s1 = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => 'A1', 'iso_branch' => 'A1', 'shop_name' => 'Shop One', 'f_active' => 1]);
        $s2 = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => 'A2', 'iso_branch' => 'A2', 'shop_name' => 'Shop Two', 'f_active' => 1]);
        $b1 = Money::createBank(1, ['bank_name' => 'Bank A', 'account_label' => 'Main', 'currency' => 'GBP', 'opening_balance' => 0, 'opening_date' => date('Y-m-01')]);
        $b2 = Money::createBank(1, ['bank_name' => 'Bank B', 'account_label' => 'Second', 'currency' => 'GBP', 'opening_balance' => 0, 'opening_date' => date('Y-m-01')]);
        $e2 = (int) DB::table('t_enterprise')->insertGetId(RecordService::fillNotNull('t_enterprise', ['ent_name' => 'Second Co', 'f_active' => 1]));
        $va1 = $this->makeUser('VA'); $va2 = $this->makeUser('VA');
        $this->actingAs($this->owner);
        $this->postJson("/api/access/person/{$va1->id}/scope", ['kind' => 'SHOP', 'ids' => [$s1]])->assertOk();
        $this->postJson("/api/access/person/{$va2->id}/scope", ['kind' => 'SHOP', 'ids' => [$s1, $s2]])->assertOk();
        $this->postJson("/api/access/person/{$va1->id}/scope", ['kind' => 'BANK', 'ids' => [$b2]])->assertOk();
        $this->postJson("/api/access/person/{$va2->id}/scope", ['kind' => 'COMPANY', 'ids' => [$e2]])->assertOk();
        $u1 = DB::table('t_users')->find($va1->id); $u2 = DB::table('t_users')->find($va2->id); Perm::flush();
        $this->assertSame([$s1], Perm::shops($u1)); $this->assertEqualsCanonicalizing([$s1, $s2], Perm::shops($u2));
        $this->assertSame([$b2], Perm::banks($u1)); $this->assertNull(Perm::banks($u2));
        $this->assertContains($e2, Perm::companies($u2)); $this->assertNotContains($e2, Perm::companies($u1));
        $p = $this->getJson("/api/access/person/{$va1->id}")->assertOk()->json();
        $this->assertTrue(collect($p['shops'])->firstWhere('id', $s1)['on']); $this->assertFalse(collect($p['shops'])->firstWhere('id', $s2)['on']);
        $this->assertTrue(collect($p['banks'])->firstWhere('id', $b2)['on']); $this->assertFalse(collect($p['banks'])->firstWhere('id', $b1)['on']);
        $this->assertNotEmpty($p['history']); $this->assertArrayHasKey('ticks', $p['card']);
        // his bank list shows only his bank; another bank is refused
        $this->actingAs(\App\Models\User::find($va1->id));
        $this->assertSame([$b2], array_map(fn ($b) => (int) $b['id'], Money::banks(1)));
        // VA 2 may switch to the second company, VA 1 may not
        $this->actingAs(\App\Models\User::find($va2->id)); $this->postJson('/api/company', ['ent' => $e2])->assertOk();
        $this->actingAs(\App\Models\User::find($va1->id)); $this->postJson('/api/company', ['ent' => $e2])->assertStatus(403);
        // the list with filters
        $this->actingAs($this->owner); $l = $this->getJson('/api/access/people')->assertOk()->json();
        $r1 = collect($l['rows'])->firstWhere('id', $va1->id); $this->assertSame(['Shop One'], array_column($r1['shops'], 'name')); $this->assertSame(['eBay'], $r1['marketplaces']);
        $this->assertContains('VA', $l['filters']['roles']); $this->assertContains('eBay', $l['filters']['marketplaces']);
        $this->actingAs(\App\Models\User::find($va1->id)); $this->getJson('/api/access/people')->assertStatus(403);
        $js = (string) file_get_contents(public_path('app/app.js')); $this->assertStringContainsString('pageAccessPerson(', $js); $this->assertStringContainsString('paListHtml(', $js);
    }
}
