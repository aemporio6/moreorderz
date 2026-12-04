<?php

namespace Tests\Feature;

use App\Services\Handover;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 8.1f (owner 04-12 12:53): a person's code is never deleted or given again; "Hand over" moves what is still running to the person who takes his place; Undo. */
class HandoverTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    public function test_hand_over_moves_what_is_running_keeps_the_past_and_undoes(): void
    {
        $this->actingAs($this->owner); $date = date('Y-m-d');
        $a = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => '901', 'first_name' => 'Ali', 'sur_name' => 'Left', 'f_active' => 1, 'l_party_type' => 'P']);
        $b = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => '902', 'first_name' => 'Bilal', 'sur_name' => 'New', 'f_active' => 1, 'l_party_type' => 'P']);
        $ua = $this->makeUser('MANAGER'); DB::table('t_users')->where('id', $ua->id)->update(['fk_id_account' => $a]);
        $ub = $this->makeUser('MANAGER'); DB::table('t_users')->where('id', $ub->id)->update(['fk_id_account' => $b]);
        $co = $this->f('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Ali Trading Ltd', 'company_code' => '901-C1', 'fk_director_1' => $a, 'director_1_share' => 100]);
        $ag = $this->f('fin_investor_agreements', ['investor_id' => $a, 'company_id' => 1, 'partner_type' => 'SLEEPING', 'scope' => 'POOL', 'effective_from' => '2026-01-01', 'profit_share_pct' => 25, 'status' => 'ACTIVE']);
        $lotOn = $this->f('fin_lots', ['company_id' => 1, 'lot_code' => 'L-HO-1', 'sku' => 'HO-1', 'qty_left' => 5, 'fk_id_owner' => $a]);
        $lotSold = $this->f('fin_lots', ['company_id' => 1, 'lot_code' => 'L-HO-2', 'sku' => 'HO-1', 'qty_left' => 0, 'fk_id_owner' => $a]);
        $shop = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '91', 'shop_name' => 'Ali shop', 'iso_branch' => 'HO91', 'f_active' => 1, 'fk_id_marketplace' => 1, 'fk_id_owner' => $a]);
        $acc = $this->f('t_account_branches', ['fk_id_branch' => $shop, 'fk_id_account' => $a, 'f_active' => 1, 'role_code' => 'VA', 'd_from' => '2026-01-01']);
        $bank = $this->f('t_account_banks', ['fk_id_account' => $a, 'bank_code' => '901-HSBC1']);
        $link = $this->f('t_account_bank_links', ['fk_id_bank' => $bank, 'kind' => 'PERSON', 'ref_id' => $a]);
        $cyOpen = $this->f('t_src_cycles', ['fk_id_ent' => 1, 'cycle_code' => 'CY-HO-1', 'status' => 'OPEN', 'f_active' => 1, 'fk_id_owner' => $a]);
        $cyDone = $this->f('t_src_cycles', ['fk_id_ent' => 1, 'cycle_code' => 'CY-HO-2', 'status' => 'Completed', 'f_active' => 1, 'fk_id_owner' => $a]);
        $tOpen = $this->f('tasks', ['fk_id_ent' => 1, 'title' => 'Ali open task', 'owner_user_id' => $ua->id, 'status' => 'TODO']);
        $tDone = $this->f('tasks', ['fk_id_ent' => 1, 'title' => 'Ali done task', 'owner_user_id' => $ua->id, 'status' => 'DONE']);
        $past = $this->f('fin_investor_ledger', ['investor_id' => $a, 'company_id' => 1, 'amount' => 100]);

        $p = $this->getJson("/api/people/$a/handover?to=$b&date=$date")->assertOk()->json();
        $n = collect($p['groups'])->pluck('n', 'key');
        $this->assertSame(['agreements' => 1, 'lots' => 1, 'products' => 0, 'shops' => 1, 'shop_work' => 1, 'companies' => 1, 'banks' => 1, 'cycles' => 1, 'research' => 0, 'tasks' => 1], $n->all());
        $this->assertStringContainsString('never deleted or given to anybody else', $p['stays']);
        $this->postJson("/api/people/$a/handover", ['to' => $b, 'date' => $date])->assertStatus(422);      // a reason is needed

        $r = $this->postJson("/api/people/$a/handover", ['to' => $b, 'date' => $date, 'reason' => 'Ali left – Bilal takes his place', 'switch_off' => true])->assertOk()->json();
        $this->assertSame(8, array_sum($r['moved']));
        // moved
        $this->assertSame($b, (int) DB::table('fin_lots')->where('id', $lotOn)->value('fk_id_owner'));
        $this->assertSame($b, (int) DB::table('t_branches')->where('id', $shop)->value('fk_id_owner'));
        $this->assertSame($b, (int) DB::table('cat_company_house')->where('id', $co)->value('fk_director_1'));
        $this->assertSame($b, (int) DB::table('t_account_bank_links')->where('id', $link)->value('ref_id'));
        $this->assertSame($b, (int) DB::table('t_src_cycles')->where('id', $cyOpen)->value('fk_id_owner'));
        $this->assertSame($ub->id, (int) DB::table('tasks')->where('id', $tOpen)->value('owner_user_id'));
        $old = DB::table('fin_investor_agreements')->where('id', $ag)->first();
        $this->assertSame('ENDED', $old->status); $this->assertSame(date('Y-m-d', strtotime("$date -1 day")), $old->effective_to);
        $new = DB::table('fin_investor_agreements')->where('investor_id', $b)->first(); $this->assertEquals(25, $new->profit_share_pct); $this->assertSame($date, $new->effective_from);
        $this->assertSame(1, DB::table('t_account_branches')->where('fk_id_account', $b)->where('fk_id_branch', $shop)->count());
        // the past stays with the old code
        $this->assertSame($a, (int) DB::table('fin_lots')->where('id', $lotSold)->value('fk_id_owner'));
        $this->assertSame($a, (int) DB::table('t_src_cycles')->where('id', $cyDone)->value('fk_id_owner'));
        $this->assertSame($ua->id, (int) DB::table('tasks')->where('id', $tDone)->value('owner_user_id'));
        $this->assertSame($a, (int) DB::table('fin_investor_ledger')->where('id', $past)->value('investor_id'));
        $this->assertSame($a, (int) DB::table('t_account_banks')->where('id', $bank)->value('fk_id_account'), 'his own bank account stays his');
        // the code stays, never given again; it points to the new person
        $acct = DB::table('t_account')->where('id', $a)->first(); $this->assertSame('901', $acct->account_code); $this->assertSame(0, (int) $acct->f_active);
        $this->assertStringStartsWith('Left – taken over by 902 · Bilal New from ' . $date, Handover::of(1, $a)['left']['text']);
        $this->assertSame($a, Handover::of(1, $b)['took_over'][0]['from']);
        $this->assertSame($b, $this->getJson("/api/person-tree/$a")->assertOk()->json('handover.left.to'));
        $found = collect($this->getJson('/api/find?q=901')->json('groups'))->flatMap(fn ($g) => $g['items'])->pluck('title')->implode(' | ');
        $this->assertStringContainsString('901 left – now 902 · Bilal New', $found);
        $this->postJson("/api/people/$a/handover", ['to' => $b, 'date' => $date, 'reason' => 'again'])->assertStatus(422);

        // undo: everything back
        $this->postJson('/api/handovers/' . $r['id'] . '/undo')->assertOk();
        $this->assertSame($a, (int) DB::table('fin_lots')->where('id', $lotOn)->value('fk_id_owner'));
        $this->assertSame($a, (int) DB::table('cat_company_house')->where('id', $co)->value('fk_director_1'));
        $this->assertSame($ua->id, (int) DB::table('tasks')->where('id', $tOpen)->value('owner_user_id'));
        $this->assertSame('ACTIVE', DB::table('fin_investor_agreements')->where('id', $ag)->value('status'));
        $this->assertSame(0, DB::table('fin_investor_agreements')->where('investor_id', $b)->count());
        $this->assertSame(0, DB::table('t_account_branches')->where('fk_id_account', $b)->count());
        $this->assertSame(1, (int) DB::table('t_account')->where('id', $a)->value('f_active'));
        $this->assertSame([], Handover::of(1, $a));
    }

    public function test_only_who_may_merge_may_hand_over(): void
    {
        $a = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => '903', 'first_name' => 'X', 'f_active' => 1]);
        $b = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => '904', 'first_name' => 'Y', 'f_active' => 1]);
        $this->actingAs($this->makeUser('WAREHOUSE'));
        $this->postJson("/api/people/$a/handover", ['to' => $b, 'date' => date('Y-m-d'), 'reason' => 'x'])->assertForbidden();
    }
}
