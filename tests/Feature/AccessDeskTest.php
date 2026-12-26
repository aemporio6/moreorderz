<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccessDesk;
use App\Services\Perm;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 26-12 16:21: people and access on one page – one Save for one or many, the second yes once, undo also later, what a person did / has / needs. */
class AccessDeskTest extends TestCase
{
    private function rec(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function fresh(User $u): object { Perm::flush(); return DB::table('t_users')->find($u->id); }
    private function area(string $a, callable $on): array { $o = []; foreach (AccessDesk::functions() as $c => $f) if ($f[0] === $a) $o[$c] = $on($f[2]); return $o; }
    /** every right of a person, as the engine answers */
    private function all(User $u): array { $x = $this->fresh($u); $o = []; foreach (array_keys(Perm::catalogue()) as $c) $o[$c] = Perm::has($x, $c); return $o; }

    public function test_the_board_shows_exactly_what_the_engine_answers_and_changes_nothing(): void
    {
        $us = array_map(fn ($r) => $this->makeUser($r), ['VA', 'MANAGER', 'FINANCE', 'WAREHOUSE', 'TL', 'PARTNER', 'SOURCING', 'ACCOUNTANT']); Perm::setUser($us[0]->id, 'money.EXPENSE', 'GRANTED', 'x', null, $this->owner->id);
        $before = array_map(fn ($u) => $this->all($u), $us); $rows = DB::table('mo_user_perms')->count() + DB::table('mo_user_scopes')->count() + DB::table('sys_audit_log')->count();
        $this->actingAs($this->owner); $b = $this->getJson('/api/access/desk')->assertOk()->json(); $codes = array_column($b['fns'], 0); $this->assertGreaterThan(200, count($codes));
        foreach ($us as $i => $u) { $p = collect($b['people'])->firstWhere('id', $u->id); foreach ($codes as $k => $c) $this->assertSame($before[$i][$c], $p['has'][$k] === '1', "$c of {$u->role_code}"); $this->getJson('/api/access/desk/person/' . $u->id)->assertOk(); }
        foreach ($us as $i => $u) $this->assertSame($before[$i], $this->all($u));      // looking changes no right of anybody
        $this->assertSame($rows, DB::table('mo_user_perms')->count() + DB::table('mo_user_scopes')->count() + DB::table('sys_audit_log')->count());
        $this->actingAs($us[1]); $this->getJson('/api/access/desk')->assertStatus(403); $this->getJson('/api/access/desk/did/' . $us[0]->id)->assertStatus(403); $this->postJson('/api/access/desk/save', ['changes' => [['id' => $us[1]->id, 'view_only' => false]]])->assertStatus(403);
    }

    public function test_one_save_for_two_people_only_what_was_asked_the_person_is_told_and_it_goes_back_weeks_later(): void
    {
        $a = $this->makeUser('VA'); $c = $this->makeUser('VA'); $x = $this->makeUser('VA'); $was = [$this->all($a), $this->all($c), $this->all($x)]; $this->actingAs($this->owner);
        $work = $this->area('stock', fn ($k) => in_array($k, ['see', 'do'], true)); $st = fn ($u) => AccessDesk::stamp($u->id);
        $r = $this->postJson('/api/access/desk/save', ['changes' => [['id' => $a->id, 'stamp' => $st($a), 'rights' => $work], ['id' => $c->id, 'stamp' => $st($c), 'rights' => $work, 'until' => date('Y-m-d', strtotime('+20 days'))]]])->assertOk()->json(); $this->assertSame(2, $r['n']);
        foreach ([[$a, 0], [$c, 1]] as [$u, $i]) { $now = $this->all($u); foreach ($now as $code => $on) $this->assertSame(array_key_exists($code, $work) ? $work[$code] : $was[$i][$code], $on, $code); }
        $this->assertSame($was[2], $this->all($x));      // the third VA is as he was
        $p = collect($this->getJson('/api/access/desk')->json('people'))->firstWhere('id', $a->id); $this->assertSame(2, $p['lv']['stock']); $this->assertFalse($p['part']['stock']);
        $this->assertStringContainsString('Stock', (string) DB::table('tm_notifications')->where('user_id', $a->id)->orderByDesc('id')->value('text')); $this->assertSame(0, DB::table('tm_notifications')->where('user_id', $x->id)->count());
        // weeks later: back, but what was changed again meanwhile stays
        DB::table('mo_access_changes')->update(['created_at' => now()->subDays(40)]); $k = array_key_first(array_filter($work, fn ($on, $c) => $on && ! $was[1][$c], ARRAY_FILTER_USE_BOTH));
        $this->postJson('/api/access/desk/save', ['changes' => [['id' => $c->id, 'rights' => [$k => false]]]])->assertOk();
        $this->postJson('/api/access/desk/undo/' . $r['undo'][0])->assertOk(); $this->assertSame($was[0], $this->all($a)); $this->postJson('/api/access/desk/undo/' . $r['undo'][0])->assertStatus(422);
        $this->postJson('/api/access/desk/undo/' . $r['undo'][1])->assertOk(); $this->assertNull(DB::table('t_users')->where('id', $c->id)->value('access_until')); $this->assertSame($was[1], $this->all($c));
        $h = $this->getJson('/api/access/desk/person/' . $a->id)->json('changes'); $this->assertCount(2, $h); $this->assertNotNull($h[1]['undone']);
    }

    public function test_two_owners_at_once_the_second_is_warned_and_nothing_is_half_saved(): void
    {
        $a = $this->makeUser('VA'); $b = $this->makeUser('VA'); $o2 = $this->makeUser('OWNER'); $sa = AccessDesk::stamp($a->id); $sb = AccessDesk::stamp($b->id);
        $this->actingAs($o2); $this->postJson('/api/access/desk/save', ['changes' => [['id' => $a->id, 'stamp' => $sa, 'rights' => ['stock.SEE' => true, 'stock.bins' => true]]]])->assertOk(); $was = $this->all($b);
        $this->actingAs($this->owner); $r = $this->postJson('/api/access/desk/save', ['changes' => [['id' => $b->id, 'stamp' => $sb, 'rights' => ['stock.bins' => true]], ['id' => $a->id, 'stamp' => $sa, 'rights' => ['stock.check' => true]]]])->assertStatus(409)->json(); $this->assertTrue($r['moved']);
        $this->assertSame($was, $this->all($b)); $this->assertFalse($this->all($a)['stock.check']);      // the first person of that save was not written either
        $this->postJson('/api/access/desk/save', ['changes' => [['id' => $this->owner->id, 'view_only' => true]]])->assertStatus(422); $this->postJson('/api/access/desk/save', ['changes' => [['id' => $a->id, 'rights' => ['admin.permissions' => true]]]])->assertStatus(422);
    }

    public function test_high_risk_waits_for_the_second_yes_and_the_approving_can_be_taken_away(): void
    {
        DB::table('sys_settings')->updateOrInsert(['setting_key' => 'RISK_CONFIRM', 'fk_id_ent' => 0], ['setting_value' => 'ON']); \App\Services\Settings::flush(); $f = $this->makeUser('VA'); $was = $this->all($f); $this->actingAs($this->owner); $body = ['changes' => [['id' => $f->id, 'rights' => ['money.EXPENSE' => true, 'money.approve' => true]]]];
        $r = $this->postJson('/api/access/desk/save', $body)->assertStatus(428)->json(); $this->assertSame('RISK_CONFIRM', $r['need']); $this->assertStringContainsString('both sides', implode(' ', $r['items'])); $this->assertSame($was, $this->all($f)); $this->assertSame(0, DB::table('mo_access_changes')->count());
        $this->postJson('/api/access/desk/save', $body + ['risk_confirm' => $r['token']])->assertOk(); $this->assertTrue($this->all($f)['money.approve']);
        $l = collect($this->getJson('/api/access/desk')->json('look'))->first(fn ($x) => $x['id'] === $f->id && $x['btn'][0][1] === 'cut'); $this->assertNotNull($l);
        $this->postJson('/api/access/desk/act', ['what' => 'cut', 'id' => $l['btn'][0][2], 'x' => $l['btn'][0][3]])->assertOk(); $n = $this->all($f); $this->assertFalse($n['money.approve']); $this->assertTrue($n['money.EXPENSE']);
    }

    public function test_job_shops_and_the_assigned_shop_stays(): void
    {
        $mp = $this->rec('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'eBay']); $s = array_map(fn ($n) => $this->rec('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => $n, 'iso_branch' => $n, 'shop_name' => 'Shop ' . $n, 'f_active' => 1]), ['A', 'B', 'C']);
        $acc = $this->rec('t_account', ['fk_id_ent' => 1, 'first_name' => 'Vee', 'sur_name' => 'A', 'f_active' => 1]); $v = $this->makeUser('VA'); DB::table('t_users')->where('id', $v->id)->update(['fk_id_account' => $acc]); DB::table('t_branches')->where('id', $s[0])->update(['fk_id_seller' => $acc]);
        $this->actingAs($this->owner); $this->postJson('/api/access/desk/save', ['changes' => [['id' => $v->id, 'scopes' => ['SHOP' => [$s[1]]]]]])->assertOk(); $this->assertEqualsCanonicalizing([$s[0], $s[1]], Perm::shops($this->fresh($v)));
        $d = $this->getJson('/api/access/desk/person/' . $v->id)->json(); $this->assertSame([$s[0]], $d['p']['assigned']); $this->assertSame('sells on this shop', $d['shop_from'][$s[0]]); $this->assertSame([$s[1]], $d['p']['ticked']);
        $this->postJson('/api/access/desk/save', ['changes' => [['id' => $v->id, 'role' => 'WAREHOUSE']]])->assertOk(); $w = $this->makeUser('WAREHOUSE'); $this->assertSame($this->all($w), $this->all($v)); $this->assertEqualsCanonicalizing([$s[0], $s[1]], Perm::shops($this->fresh($v)));
    }

    public function test_a_new_person_in_one_go_like_somebody_and_from_outside_with_an_end(): void
    {
        $a = $this->makeUser('VA'); $this->actingAs($this->owner); $this->postJson('/api/access/desk/save', ['changes' => [['id' => $a->id, 'rights' => ['stock.bins' => true], 'see' => ['cost' => false]]]])->assertOk();
        $id = $this->postJson('/api/access/desk/new', ['name' => 'New One', 'login' => 'new.one@example.com', 'role' => 'VA', 'company' => 1, 'like' => $a->id])->assertOk()->json('id'); $n = User::find($id); $this->assertSame($this->all($a), $this->all($n)); $this->assertSame(1, DB::table('mo_user_hide')->where('user_id', $id)->where('hide_key', 'cost')->count());
        $this->postJson('/api/access/desk/new', ['name' => 'Twice', 'login' => 'new.one@example.com', 'role' => 'VA', 'company' => 1])->assertStatus(422);
        $this->postJson('/api/access/desk/new', ['name' => 'Agency', 'login' => 'agency@example.com', 'role' => 'VA', 'company' => 1, 'outside' => true])->assertStatus(422); $this->assertSame(0, DB::table('t_users')->where('login_id', 'agency@example.com')->count());
        $o = $this->postJson('/api/access/desk/new', ['name' => 'Agency', 'login' => 'agency@example.com', 'role' => 'VA', 'company' => 1, 'outside' => true, 'view_only' => true, 'until' => date('Y-m-d', strtotime('+30 days'))])->assertOk()->json('id'); $p = collect($this->getJson('/api/access/desk')->json('people'))->firstWhere('id', $o); $this->assertTrue($p['outside']); $this->assertTrue($p['view_only']); $this->assertSame('INVITED', $p['step']['k']);
        DB::table('sys_settings')->updateOrInsert(['setting_key' => 'RISK_CONFIRM', 'fk_id_ent' => 0], ['setting_value' => 'ON']); \App\Services\Settings::flush(); $r = $this->postJson('/api/access/desk/new', ['name' => 'Boss', 'login' => 'boss@example.com', 'role' => 'MANAGER', 'company' => 1])->assertStatus(428)->json(); $this->assertSame(0, DB::table('t_users')->where('login_id', 'boss@example.com')->count()); $this->postJson('/api/access/desk/new', ['name' => 'Boss', 'login' => 'boss@example.com', 'role' => 'MANAGER', 'company' => 1, 'risk_confirm' => $r['token']])->assertOk();
    }

    public function test_stop_open_and_the_list_of_access_outside_the_tool(): void
    {
        $a = $this->makeUser('VA'); $was = $this->all($a); $this->actingAs($this->owner); $r = $this->postJson('/api/access/desk/stop', ['ids' => [$a->id]])->assertOk()->json(); $this->assertSame(0, (int) $this->fresh($a)->f_active);
        $this->postJson('/api/access/desk/undo/' . $r['undo'][0])->assertOk(); $this->assertSame(1, (int) $this->fresh($a)->f_active); $this->assertNull($this->fresh($a)->access_stopped_at); $this->assertSame($was, $this->all($a));
        $this->postJson('/api/access/desk/stop', ['ids' => [$a->id]])->assertOk(); $this->postJson('/api/access/desk/open/' . $a->id)->assertOk(); $this->assertSame($was, $this->all($a)); $this->postJson('/api/access/desk/stop', ['ids' => [$this->owner->id]])->assertStatus(422);
        $l = $this->postJson('/api/access/desk/outside/' . $a->id, ['place' => 'Amazon, Shop A', 'may' => 'orders'])->assertOk()->json('list'); $this->postJson('/api/access/desk/outside/' . $a->id, ['place' => 'Mail', 'may' => 'password: abc'])->assertStatus(422);
        $this->assertNotNull($this->postJson('/api/access/desk/outside-back/' . $l[0]['id'], ['back' => true])->assertOk()->json('list.0.back'));
    }

    public function test_what_a_person_did_has_and_needs_with_the_evidence(): void
    {
        $acc = $this->rec('t_account', ['fk_id_ent' => 1, 'first_name' => 'Dee', 'sur_name' => 'B', 'f_active' => 1]); $v = $this->makeUser('VA'); DB::table('t_users')->where('id', $v->id)->update(['fk_id_account' => $acc]); $other = $this->makeUser('VA'); $mp = $this->rec('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'eBay']); $shop = $this->rec('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => 'Z9', 'iso_branch' => 'Z9', 'shop_name' => 'Zed Shop', 'f_active' => 1]);
        $log = fn ($uid, $act, $t, $id, $ch, $at, $why = null) => DB::table('sys_audit_log')->insertGetId(['fk_id_ent' => 1, 'table_name' => $t, 'record_id' => $id, 'action' => $act, 'changes_json' => json_encode($ch), 'reason' => $why, 'user_id' => $uid, 'ip' => '10.0.0.7', 'created_at' => $at]); $t = now()->subDays(2)->setTime(9, 0); $at = fn ($m) => $t->copy()->addMinutes($m)->format('Y-m-d H:i:s');
        DB::table('sys_user_sessions')->insert(['user_id' => $v->id, 'fk_id_ent' => 1, 'session_hash' => str_repeat('a', 64), 'ip' => '10.0.0.7', 'device_label' => 'Chrome on Windows', 'started_at' => $at(0), 'last_seen_at' => $at(400)]);
        $log($v->id, 'LOGIN', 't_users', $v->id, [], $at(0)); $log($v->id, 'UPDATE', 't_branches', $shop, ['shop_name' => ['Zed', 'Zed Shop']], $at(30), 'Typed wrong before'); $log($v->id, 'DELETE', 't_branches', 999, [], $at(60)); $log($other->id, 'UPDATE', 't_branches', $shop, ['shop_name' => ['No', 'Not his']], $at(61));
        for ($i = 0; $i < 5; $i++) $log($v->id, 'UPDATE', 't_branches', $shop, ['shop_no' => ["Z$i", 'Z' . ($i + 1)]], $at(120)); foreach ([200, 201, 202] as $m) $log($v->id, 'DENIED', 'sys_permissions', 0, ['right' => [null, Perm::label('buying.PAY')], 'page' => [null, 'GET api/x']], $at($m));
        DB::table('sys_exports')->insert(['fk_id_ent' => 1, 'user_id' => $v->id, 'kind' => 'LIST', 'is_data' => 1, 'what' => 'List of shops', 'path' => 'x', 'file_name' => 'shops.csv', 'format' => 'CSV', 'row_count' => 12, 'device' => 'Chrome on Windows', 'ip' => '10.0.0.7', 'unusual' => 'first file', 'created_at' => $at(300)]); $log($v->id, 'EXPORT', 't_branches', 0, ['rows' => 12], $at(300));
        DB::table('sys_risk_evidence')->insert(['user_id' => $v->id, 'fk_id_ent' => 1, 'route' => '#/x', 'form_key' => RecordService::formOfTable('t_branches'), 'record_id' => $shop, 'file' => 'risk-evidence/x.jpg', 'bytes' => 10, 'ip' => '10.0.0.7', 'created_at' => $at(30)]);
        $this->actingAs($this->owner); $rows = DB::table('sys_audit_log')->count(); $d = $this->getJson('/api/access/desk/did/' . $v->id)->assertOk()->json(); $this->assertCount(1, $d['days']); $day = $d['days'][0]; $lines = collect($day['lines']); $this->assertSame($rows, DB::table('sys_audit_log')->count());
        $ed = $lines->first(fn ($l) => str_contains($l['title'], 'Zed Shop') && $l['n'] === 1); $this->assertSame(['Zed', 'Zed Shop'], array_slice($ed['ch'][0], 1)); $this->assertSame('Typed wrong before', $ed['why']); $this->assertSame('Chrome on Windows', $ed['device']); $this->assertSame('10.0.0.7', $ed['ip']); $this->assertStringStartsWith('/api/risk/evidence/', $ed['pic']); $this->assertStringStartsWith('#/rec/', $ed['url']);
        $this->assertSame(1, $lines->where('kind', 'out')->count()); $this->assertTrue($lines->firstWhere('kind', 'out')['flag']); $this->assertSame(5, $lines->first(fn ($l) => $l['kind'] === 'changed' && $l['n'] > 1)['n']); $this->assertStringNotContainsString('Not his', json_encode($d));
        $this->assertSame(['changed' => 6, 'deleted' => 1, 'out' => 1, 'in' => 1, 'refused' => 3], array_filter(array_intersect_key($d['sum']['n'], array_flip(['changed', 'new', 'deleted', 'out', 'in', 'refused'])))); $this->assertSame(1, $d['sum']['days']); $this->assertSame(12, $day['n']);
        $this->assertSame(['deleted'], collect($this->getJson('/api/access/desk/did/' . $v->id . '?kind=deleted')->json('days'))->flatMap(fn ($x) => array_column($x['lines'], 'kind'))->unique()->values()->all()); $this->assertSame([], $this->getJson('/api/access/desk/did/' . $v->id . '?from=' . date('Y-m-d'))->json('days')); $this->assertCount(1, $this->getJson('/api/access/desk/did/' . $v->id . '?q=typed+wrong')->json('days.0.lines'));
        $n = collect($this->getJson('/api/access/desk/about/' . $v->id)->assertOk()->json('needs')); $r = $n->first(fn ($x) => str_contains($x['title'], 'Tried 3 times')); $this->assertSame('buying.PAY', $r['btn'][0][3]); $this->assertNotNull($n->first(fn ($x) => str_contains($x['title'], 'Has no shop')));
        $this->postJson('/api/access/desk/act', ['what' => 'give', 'id' => $v->id, 'x' => 'buying.PAY'])->assertOk(); $this->assertTrue($this->all($v)['buying.PAY']); $this->assertNull(collect($this->getJson('/api/access/desk/about/' . $v->id)->json('needs'))->first(fn ($x) => str_contains($x['title'], 'Tried 3 times')));
    }

    public function test_every_line_is_reached_page_by_page(): void
    {
        $v = $this->makeUser('VA'); $ins = []; $tables = ['t_branches', 't_account', 'cat_marketplaces', 't_src_po']; for ($i = 0; $i < 1300; $i++) $ins[] = ['fk_id_ent' => 1, 'table_name' => $tables[$i % 4], 'record_id' => 9000000 + $i /* nobody's number: the names are remembered for the whole test run */, 'action' => 'UPDATE', 'changes_json' => json_encode(['n' => [$i, $i + 1]]), 'user_id' => $v->id, 'ip' => '1.1.1.1', 'created_at' => date('Y-m-d H:i:s', time() - 1000 - intdiv($i, 3) * 60)];
        foreach (array_chunk($ins, 400) as $c) DB::table('sys_audit_log')->insert($c); $this->actingAs($this->owner); $seen = 0; $before = null; $pages = 0;
        do { $d = $this->getJson('/api/access/desk/did/' . $v->id . ($before ? '?before=' . urlencode($before) : ''))->assertOk()->json(); foreach ($d['days'] as $x) foreach ($x['lines'] as $l) $seen += $l['n']; $before = $d['next']; $pages++; } while ($before && $pages < 60);
        $this->assertNull($before); $this->assertSame(1300, $seen);
    }

    public function test_one_line_per_person_and_the_history_in_the_words_of_the_tool(): void
    {
        $m = $this->makeUser('MANAGER'); $this->actingAs($this->owner); $l = collect($this->getJson('/api/access/desk')->json('look'))->where('id', $m->id)->filter(fn ($x) => $x['btn'][0][1] === 'cut')->values(); $this->assertCount(1, $l); $this->assertStringContainsString(',', $l[0]['btn'][0][3]);      // several things on both sides = one line, one button
        $this->postJson('/api/access/desk/act', ['what' => 'cut', 'id' => $m->id, 'x' => $l[0]['btn'][0][3]])->assertOk(); $this->assertSame([], \App\Services\Duties::conflicts($this->fresh($m))); $this->postJson('/api/access/desk/act', ['what' => 'cut', 'id' => $m->id, 'x' => 'nothing,like,this'])->assertStatus(422);
        $shop = $this->rec('t_branches', ['fk_id_ent' => 1, 'shop_no' => 'Z8', 'iso_branch' => 'Z8', 'shop_name' => 'Yellow Shop', 'f_active' => 1]); $row = ['fk_id_ent' => 1, 'user_id' => $m->id, 'action' => 'UPDATE', 'reason' => null];
        foreach ([['mo_user_scopes', $m->id, ['kind' => 'SHOP', 'ids' => [$shop]], '10.0.0.7', 40], ['t_audit_main', 5, ['note' => json_encode(['shop' => 'A', 'skus' => 32])], '127.0.0.1', 90]] as [$t, $id, $ch, $ip, $min]) DB::table('sys_audit_log')->insert($row + ['table_name' => $t, 'record_id' => $id, 'changes_json' => json_encode($ch), 'ip' => $ip, 'created_at' => now()->subMinutes($min)]);
        $all = collect($this->getJson('/api/access/desk/did/' . $m->id)->assertOk()->json('days'))->flatMap(fn ($d) => $d['lines']); $a = $all->first(fn ($x) => str_contains($x['title'], 'Shops and accounts seen · ' . $m->display_name)); $this->assertNotNull($a, json_encode($all->pluck('title'))); $this->assertStringContainsString('Yellow Shop', json_encode($a['ch']));
        $b = $all->first(fn ($x) => str_contains($x['title'], 'Marketplace audit files')); $this->assertSame('', $b['ip']); $this->assertStringContainsString('not by hand', $b['device']); $this->assertStringContainsString('shop: A, skus: 32', json_encode($b['ch']));
    }
}
