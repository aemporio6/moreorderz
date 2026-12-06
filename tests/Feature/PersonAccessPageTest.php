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

    public function test_each_function_partner_stock_owner_and_bank_option_is_his_alone(): void
    {
        $va = $this->makeUser('VA'); $va2 = $this->makeUser('VA'); $this->actingAs($this->owner);
        $p = $this->getJson("/api/access/person/{$va->id}")->assertOk()->json();
        $money = collect($p['functions'])->firstWhere('key', 'money'); $f = collect($money['rows'])->firstWhere('on', false); $this->assertNotNull($f);
        $this->postJson("/api/access/person/{$va->id}/right", ['codes' => [$f['code']], 'on' => true])->assertOk();
        Perm::flush(); $this->assertTrue(Perm::has(DB::table('t_users')->find($va->id), $f['code'])); $this->assertFalse(Perm::has(DB::table('t_users')->find($va2->id), $f['code']));      // the other VA stays as he was
        $this->assertTrue(collect(collect($this->getJson("/api/access/person/{$va->id}")->json('functions'))->firstWhere('key', 'money')['rows'])->firstWhere('code', $f['code'])['changed']);
        $this->postJson("/api/access/person/{$va->id}/right", ['codes' => [$f['code']], 'on' => false])->assertOk();
        $this->assertSame(0, DB::table('mo_user_perms')->where('user_id', $va->id)->where('perm_code', $f['code'])->count());      // back to the role: no own row left
        // bank: transactions none, no balance, numbers hidden
        $b = Money::createBank(1, ['bank_name' => 'Bank A', 'account_label' => 'Main', 'currency' => 'GBP', 'opening_balance' => 10, 'opening_date' => date('Y-m-01')]);
        foreach ([['bank.txn', 'none'], ['bank.balance', '0'], ['bank.numbers', '0']] as [$k, $v]) $this->postJson("/api/access/person/{$va->id}/option", ['key' => $k, 'value' => $v])->assertOk();
        $this->postJson("/api/access/person/{$va->id}/option", ['key' => 'bank.txn', 'value' => 'drop table'])->assertStatus(422);
        $u = DB::table('t_users')->find($va->id); $this->assertSame('none', Perm::opt($u, 'bank.txn', 'all')); $this->assertTrue(\App\Services\Hide::has($u, 'bank'));
        $this->actingAs(\App\Models\User::find($va->id)); $row = collect(Money::banks(1))->firstWhere('id', $b); $this->assertTrue($row['balance_hidden']); $this->assertNull($row['statement_balance']);
        $q = DB::table('fin_bank_transactions'); Perm::bankScope($q, 'fin_bank_transactions', $u); $this->assertStringContainsString('1 = 0', $q->toSql());
        // partners and whose stock
        $this->actingAs($this->owner);
        $this->postJson("/api/access/person/{$va->id}/scope", ['kind' => 'PARTNER', 'ids' => [77]])->assertOk();
        $this->postJson("/api/access/person/{$va->id}/scope", ['kind' => 'STOCK_OWNER', 'ids' => [0, 5]])->assertOk();
        $u = DB::table('t_users')->find($va->id); Perm::flush(); $this->assertSame([77], Perm::scopeIds($u, 'PARTNER'));
        $q = DB::table('fin_lots'); Perm::scopeQuery($q, 'fin_lots', $u); $this->assertStringContainsString('fk_id_owner', $q->toSql());
        $q = DB::table('fin_investor_ledger'); Perm::scopeQuery($q, 'fin_investor_ledger', $u); $this->assertStringContainsString('investor_id', $q->toSql());
        $this->assertNull(Perm::scopeIds(DB::table('t_users')->find($va2->id), 'PARTNER'));
    }
}
