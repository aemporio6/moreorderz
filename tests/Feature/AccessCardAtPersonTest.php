<?php

namespace Tests\Feature;

use App\Services\AccessCards;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 9.6c (owner 05-12 11:27 / 11:30): the person's permissions and limits right where he is added – the SAME access card as Settings › Roles and rights › Access cards (one save, one history). */
class AccessCardAtPersonTest extends TestCase
{
    private function person(string $first = 'Bilal', string $sur = 'Rana'): int
    {
        return (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => $first, 'sur_name' => $sur, 'f_active' => 1]));
    }

    public function test_a_person_without_a_login_is_offered_one_with_the_login_id_filled_in(): void
    {
        $this->actingAs($this->owner); $p = $this->person();
        $d = $this->getJson("/api/people/$p/access")->assertOk()->json();
        $this->assertNull($d['user']); $this->assertTrue($d['may_card']); $this->assertSame('Bilal', $d['first']); $this->assertSame('bilalrana', $d['suggest_login']);
        DB::table('t_users')->insert(['login_id' => 'bilalrana', 'role_code' => 'VA', 'display_name' => 'x', 'fk_id_ent' => 1, 'f_active' => 0]);
        $this->assertSame('bilalrana1', $this->getJson("/api/people/$p/access")->json('suggest_login'), 'a used id is never offered');
        $r = $this->postJson("/api/people/$p/access", ['login_id' => 'bilalrana1', 'role_code' => 'VA'])->assertOk()->json();
        $this->assertNull($r['suggest_login'], 'once he has a login nothing is suggested');
        $this->assertNull(DB::table('t_users')->where('id', $r['user']['id'])->value('password_hash'), 'the Owner typed nothing secret');
    }

    public function test_the_person_page_carries_the_same_card_and_saving_there_is_saving_on_the_access_cards_page(): void
    {
        $this->actingAs($this->owner); $p = $this->person('Sana', 'Ali');
        $uid = $this->postJson("/api/people/$p/access", ['login_id' => 'sana.ali', 'role_code' => 'VA'])->assertOk()->json('user.id');
        $one = $this->getJson("/api/access-cards/$uid")->assertOk()->json();
        $list = collect($this->getJson('/api/access-cards')->json('cards'))->firstWhere('id', $uid);
        $this->assertSame($list, $one['card'], 'one card – not a copy'); $this->assertSame($p, $one['card']['person']);
        $this->assertSame($this->getJson('/api/access-cards')->json('roles'), $one['roles']);
        $before = DB::table('sys_audit_log')->where('table_name', 't_users')->where('record_id', $uid)->count();
        $r = $this->postJson("/api/access-cards/$uid", ['approve_limit' => 250])->assertOk()->json('card');      // from the person's page
        $this->assertEquals(250, $r['approve_limit']);
        $this->assertEquals(250, collect($this->getJson('/api/access-cards')->json('cards'))->firstWhere('id', $uid)['approve_limit'], 'the Access cards page shows it');
        $this->assertSame($before + 1, DB::table('sys_audit_log')->where('table_name', 't_users')->where('record_id', $uid)->count(), 'one history line');
        // and the other way round: a change on the Access cards page is what the person page draws
        $this->postJson("/api/access-cards/$uid", ['view_only' => true])->assertOk();
        $this->assertTrue($this->getJson("/api/access-cards/$uid")->json('card.view_only'));
        // a switched-off login keeps its card on the person page
        $this->postJson("/api/people/$p/access", ['login_id' => 'sana.ali', 'can_login' => false])->assertOk();
        $this->assertFalse($this->getJson("/api/access-cards/$uid")->assertOk()->json('card.active'));
    }

    public function test_a_new_role_anywhere_clears_his_own_ticks_by_the_same_rule(): void
    {
        $this->actingAs($this->owner); $p = $this->person('Omar', 'Zaid');
        $uid = $this->postJson("/api/people/$p/access", ['login_id' => 'omar.z', 'role_code' => 'VA'])->assertOk()->json('user.id');
        $tick = collect($this->getJson("/api/access-cards/$uid")->json('card.ticks'))->first(fn ($t) => $t['state'] === 'off');
        $this->postJson("/api/access-cards/$uid", ['ticks' => [$tick['key'] => true]])->assertOk();
        $this->assertGreaterThan(0, DB::table('mo_user_perms')->where('user_id', $uid)->count());
        $this->postJson("/api/people/$p/access", ['login_id' => 'omar.z', 'role_code' => 'MANAGER'])->assertOk();      // the role in the person's Access section
        $this->assertSame(0, DB::table('mo_user_perms')->where('user_id', $uid)->count(), 'the ticks come from the new role – as on the card');
        $this->postJson("/api/access-cards/$uid", ['ticks' => [$tick['key'] => ! collect($this->getJson("/api/access-cards/$uid")->json('card.ticks'))->firstWhere('key', $tick['key'])['state'] === 'on']])->assertOk();
        $this->postJson("/api/users/$uid", ['login_id' => 'omar.z', 'display_name' => 'Omar Zaid', 'role_code' => 'VA', 'fk_id_ent' => 1, 'f_active' => 1])->assertOk();      // the Users page
        $this->assertSame(0, DB::table('mo_user_perms')->where('user_id', $uid)->count());
        $this->postJson("/api/users/$uid", ['login_id' => 'omar.z', 'display_name' => 'Omar Z', 'role_code' => 'VA', 'fk_id_ent' => 1, 'f_active' => 1])->assertOk();
        $this->assertSame('VA', AccessCards::card($uid)['role'], 'a save without a new role keeps everything');
    }

    public function test_only_who_may_change_permissions_gets_the_card_and_the_screens_use_one_component(): void
    {
        $this->actingAs($this->owner); $p = $this->person('Hira', 'Noor');
        $uid = $this->postJson("/api/people/$p/access", ['login_id' => 'hira.n', 'role_code' => 'VA'])->assertOk()->json('user.id');
        $va = $this->makeUser('VA'); $this->actingAs($va)->getJson("/api/access-cards/$uid")->assertForbidden();
        $this->actingAs($this->owner)->getJson('/api/access-cards/999999')->assertNotFound();
        $this->postJson('/api/access-cards/' . $this->owner->id, ['approve_limit' => 5])->assertStatus(422);      // the Owner's card never changes
        $js = (string) file_get_contents(public_path('app/app.js'));
        $this->assertSame(1, substr_count($js, 'function acCardHtml('), 'one card component');
        foreach (["ac.cards.map(c => acCardHtml(c, ac.roles))", "box.innerHTML = acCardHtml(r.card, r.roles)", "acModal(+b.dataset.ucard"] as $use) $this->assertStringContainsString($use, $js);
        $this->assertSame(1, substr_count($js, "act('access-cards/' + id"), 'one save');
    }
}
