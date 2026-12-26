<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccessDesk;
use App\Services\AccessWords;
use App\Services\CompanyJobs;
use App\Services\Perm;
use App\Services\RecordService;
use App\Services\ShopLevel;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 26-12 17:35: a level per shop, another job per company, the sentence that fills the form, why / not used, the leaver list, shop and task joined. */
class AccessPartsTest extends TestCase
{
    private function rec(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function shop(string $n, int $ent = 1): int { static $i = 0; $i++; $mp = DB::table('cat_marketplaces')->where('marketplace_short', 'eBay')->value('id') ?: $this->rec('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'eBay']); return $this->rec('t_branches', ['fk_id_ent' => $ent, 'fk_id_marketplace' => $mp, 'shop_no' => "Q$i", 'iso_branch' => "Q$i", 'shop_name' => $n, 'f_active' => 1]); }
    private function named(string $n, string $role): User { $u = $this->makeUser($role); DB::table('t_users')->where('id', $u->id)->update(['display_name' => $n]); return $u; }
    private function save(User $u, array $c, int $code = 200) { $this->actingAs($this->owner); return $this->postJson('/api/access/desk/save', ['changes' => [['id' => $u->id] + $c]])->assertStatus($code); }
    private function company(string $n = 'Second Trading'): int { return $this->rec('t_enterprise', ['fk_id_module' => 1, 'iso_ent' => 'S' . random_int(100, 999), 'ent_name' => $n, 'f_active' => 1]); }

    public function test_works_on_one_shop_only_looks_at_another_and_nothing_of_a_refused_request_stays(): void
    {
        $a = $this->shop('North Shop'); $b = $this->shop('South Shop'); $m = $this->makeUser('MANAGER'); $f = (string) RecordService::formOfTable('t_branches'); $this->save($m, ['look' => [$b]])->assertJsonPath('n', 1);
        $this->assertSame([$b], collect($this->getJson('/api/access/desk')->json('people'))->firstWhere('id', $m->id)['look']);
        $la = $this->rec('t_product_listings', ['fk_id_ent' => 1, 'fk_id_branch' => $a, 'marketplace_sku' => 'LA']); $lb = $this->rec('t_product_listings', ['fk_id_ent' => 1, 'fk_id_branch' => $b, 'marketplace_sku' => 'LB']);
        \Illuminate\Support\Facades\Route::middleware(['web', 'auth', \App\Http\Middleware\SetContext::class])->post('api/zz-try', function (\Illuminate\Http\Request $r) { DB::table('t_users')->where('id', (int) $r->input('me'))->update(['display_name' => 'Changed on the way']); DB::table('t_product_listings')->whereIn('id', $r->input('ids'))->update(['marketplace_sku' => 'NEW']); return ['ok' => 1]; });
        $this->actingAs($m); $this->postJson('/api/zz-try', ['me' => $m->id, 'ids' => [$la]])->assertOk(); $this->assertSame('NEW', DB::table('t_product_listings')->where('id', $la)->value('marketplace_sku'));
        DB::table('t_users')->where('id', $m->id)->update(['display_name' => 'Before']); $r = $this->postJson('/api/zz-try', ['me' => $m->id, 'ids' => [$la, $lb]])->assertStatus(403); $this->assertStringContainsString('only look at South Shop', $r->json('message'));
        $this->assertSame('LB', DB::table('t_product_listings')->where('id', $lb)->value('marketplace_sku')); $this->assertSame('Before', DB::table('t_users')->where('id', $m->id)->value('display_name'));      // everything of that request went back
        $this->getJson("/api/record/$f/$b")->assertOk();      // looking stays open
        $this->save($m, ['look' => []]); $this->actingAs($m); $this->postJson('/api/zz-try', ['me' => $m->id, 'ids' => [$lb]])->assertOk(); $this->assertSame('NEW', DB::table('t_product_listings')->where('id', $lb)->value('marketplace_sku'));
    }

    public function test_every_shape_of_a_write_names_its_shop(): void
    {
        $a = $this->shop('One'); $b = $this->shop('Two'); $x = $this->rec('t_product_listings', ['fk_id_ent' => 1, 'fk_id_branch' => $a, 'marketplace_sku' => 'A1']); $y = $this->rec('t_product_listings', ['fk_id_ent' => 1, 'fk_id_branch' => $b, 'marketplace_sku' => 'B1']); $s = $this->rec('t_sales', ['fk_id_branch' => $b, 'order_no' => 'O-9']);
        $seen = []; DB::connection()->beforeExecuting(function ($sql, $bind, $con) use (&$seen) { if (preg_match('/^\s*(insert|update|delete|replace)/i', $sql)) $seen[] = ShopLevel::shopsOf($sql, $bind, $con); }); $t = 't_product_listings'; $go = function (callable $f) use (&$seen) { $seen = []; $f(); sort($seen[0]); return $seen[0]; };
        $row = fn ($sh, $n) => RecordService::fillNotNull($t, ['fk_id_ent' => 1, 'fk_id_branch' => $sh, 'marketplace_sku' => $n]);
        $this->assertSame([$a, $b], $go(fn () => DB::table($t)->insert([$row($a, "it's (1), ?"), $row($b, 'n')]))); $this->assertSame([$b], $go(fn () => DB::table($t)->where('id', $y)->update(['marketplace_sku' => 'z']))); $this->assertSame([$a, $b], $go(fn () => DB::table($t)->where('id', $x)->update(['marketplace_sku' => 'q', 'fk_id_branch' => $b])));      // moved from one into the other
        $this->assertSame([$b], $go(fn () => DB::table($t . ' as l')->join('t_branches as b', 'b.id', '=', 'l.fk_id_branch')->where('b.shop_name', 'Two')->where('l.id', $y)->update(['l.marketplace_sku' => 'j']))); $this->assertSame([$b], $go(fn () => DB::update("UPDATE $t SET marketplace_sku = CONCAT('a where ', ?) WHERE id = ? ORDER BY id LIMIT 1", ['k', $y])));
        $this->assertSame([$b], $go(fn () => DB::table('mo_sale_fulfilment')->insert(RecordService::fillNotNull('mo_sale_fulfilment', ['fk_id_sale' => $s])))); $this->assertSame([$b], $go(fn () => DB::table('t_branches')->where('id', $b)->update(['shop_name' => 'Two b']))); $this->assertSame([], $go(fn () => DB::table('t_users')->where('id', 0)->update(['display_name' => 'x']))); $this->assertSame([$a, $b], $go(fn () => DB::table($t)->whereIn('fk_id_branch', [$a, $b])->delete()));
    }

    public function test_another_job_in_another_company_only_there_and_the_main_job_is_never_overwritten(): void
    {
        $c = $this->company(); $u = $this->makeUser('MANAGER'); Perm::setUser($u->id, 'admin.audit', 'GRANTED', 'x', null, $this->owner->id); $this->save($u, ['jobs' => [$c => 'VA']])->assertJsonPath('n', 1); $this->assertSame([$c => 'VA'], CompanyJobs::of($u->id)); $this->assertContains($c, Perm::companies(DB::table('t_users')->find($u->id)));
        \Illuminate\Support\Facades\Route::middleware(['web', 'auth', \App\Http\Middleware\SetContext::class])->get('api/zz-may', function () { $u = auth()->user(); $u->last_login_at = now(); $u->save(); return ['approve' => Perm::has($u, 'money.approve'), 'role' => $u->role_code, 'menu' => Perm::has($u, 'admin.audit'), 'all' => \App\Services\AllCompanies::may($u)]; });
        $this->actingAs($u); $h = $this->getJson('/api/zz-may')->assertOk()->json(); $this->assertTrue($h['approve']); $this->assertSame('MANAGER', $h['role']); $this->assertFalse($h['all']);
        $t = $this->rec('tasks', ['fk_id_ent' => 1, 'title' => 'Of company one', 'owner_user_id' => $u->id, 'status' => 'TODO']); $this->postJson('/api/company', ['ent' => $c])->assertOk(); $v = $this->getJson('/api/zz-may')->assertOk()->json(); $this->assertFalse($v['approve']); $this->assertSame('VA', $v['role']); $this->assertFalse($v['menu']);
        $this->postJson("/api/tasks/$t/comment", ['text' => 'x'])->assertStatus(404);      // in company B he does not act on A with his other job
        $this->assertSame('MANAGER', DB::table('t_users')->where('id', $u->id)->value('role_code')); $this->postJson('/api/company', ['ent' => 1])->assertOk(); $this->assertTrue($this->getJson('/api/zz-may')->json('approve'));
        $id = $this->save($u, ['scopes' => ['COMPANY' => []]])->json('undo.0'); $this->assertSame([], CompanyJobs::of($u->id)); $this->postJson("/api/access/desk/undo/$id")->assertOk(); $this->assertSame([$c => 'VA'], CompanyJobs::of($u->id));      // the company goes, its job goes – and both come back
        $this->save($u, ['jobs' => [1 => 'VA']], 422); $this->save($u, ['jobs' => [$c => 'OWNER']], 422);
    }

    public function test_a_risky_job_in_another_company_waits_for_the_second_yes(): void
    {
        DB::table('sys_settings')->updateOrInsert(['setting_key' => 'RISK_CONFIRM', 'fk_id_ent' => 0], ['setting_value' => 'ON']); \App\Services\Settings::flush(); $c = $this->company(); $u = $this->makeUser('VA'); $r = $this->save($u, ['jobs' => [$c => 'MANAGER']], 428); $this->assertStringContainsString('Second Trading', implode(' ', $r->json('items'))); $this->assertSame([], CompanyJobs::of($u->id));
    }

    public function test_the_sentence_fills_the_form_and_writes_nothing(): void
    {
        $n = $this->shop('Blue Harbour'); $o = $this->shop('Green Nook'); $sana = $this->named('Sana Malik', 'TL'); $bilal = $this->named('Bilal Raza', 'VA'); $a1 = $this->named('Ahmad Noor', 'VA'); $a2 = $this->named('Ahmad Tariq', 'VA'); $rows = DB::table('sys_audit_log')->count(); $this->actingAs($this->owner);
        $say = function (string $t) { return $this->postJson('/api/access/desk/words', ['text' => $t])->assertOk()->json(); }; $r = $say('make Sana VA of Blue Harbour'); $this->assertTrue($r['ok'], json_encode($r)); $this->assertSame(['role' => 'VA', 'add' => [$n]], $r['changes'][$sana->id]);
        foreach (['Sana ko Blue Harbour ka VA bana do', 'सना को ब्लू हार्बर का वीए बना दो'] as $t) $this->assertSame(['role' => 'VA', 'add' => [$n]], $say($t)['changes'][$sana->id] ?? null, $t . json_encode($say($t)));
        foreach (['Bilal only looks', 'Bilal sirf dekhe', 'बिलाल सिर्फ देखे'] as $t) $this->assertSame(['view_only' => true], $say($t)['changes'][$bilal->id] ?? null, $t . json_encode($say($t)));
        $r = $say('Bilal only looks at Green Nook'); $this->assertSame([$o], $r['changes'][$bilal->id]['look']); $r = $say('Bilal se export hata do'); $this->assertSame(['export' => false], $r['changes'][$bilal->id]['kind']); $r = $say('Bilal and Sana: money look'); $this->assertSame(collect([$bilal->id => ['levels' => ['money' => 1]], $sana->id => ['levels' => ['money' => 1]]])->sortKeys()->all(), collect($r['changes'])->sortKeys()->all());
        $r = $say('Bilal ko refund do'); $this->assertSame('right', $r['pick']['kind']); $this->assertGreaterThan(1, count($r['pick']['options'])); $r = $say('Sana manager for 3 days'); $this->assertSame(['what' => 'more', 'id' => $sana->id, 'kind' => 'ROLE', 'value' => 'MANAGER', 'hours' => 72], $r['open']);
        $z = $this->named('Shop 7', 'VA'); DB::table('t_users')->where('id', $z->id)->update(['display_name' => null, 'login_id' => 'Shop 7']); $this->shop('Shop 7'); $y = $this->shop('Old-Oak-Leaves'); $r = $say('Bilal ko Old-Oak-Leaves ka VA bana do'); $this->assertSame([$y], $r['changes'][$bilal->id]['add'] ?? null, json_encode($r)); $r = $say('Shop 7 ko 3 din ke liye manager bana do'); $this->assertSame([$z->id, 72], [$r['open']['id'] ?? 0, $r['open']['hours'] ?? 0], json_encode($r));      // a login called like a shop, a shop with "leaves" in its name
        foreach (['बिलाल से रिफंड हटा दो', 'Bilal se refund hata do'] as $t) $this->assertFalse($say($t)['pick']['on'] ?? true, $t); $this->assertSame(['export' => false], $say('बिलाल से एक्सपोर्ट हटा दो')['changes'][$bilal->id]['kind'] ?? null); $this->assertSame(168, $say('सना को एक हफ्ते के लिए मैनेजर बना दो')['open']['hours'] ?? 0); $this->assertSame('stop', $say('बिलाल को बंद कर दो')['open']['what'] ?? ''); $this->assertSame('leave', $say('बिलाल चला गया')['open']['what'] ?? '');
        $r = $say('Ahmad only looks'); $this->assertFalse($r['ok']); $this->assertSame([$a1->id, $a2->id], array_column($r['pick']['options'], 'id')); $r = $say('Bilal leaves'); $this->assertSame('leave', $r['open']['what']); $r = $say('stop Bilal'); $this->assertSame(['what' => 'stop', 'ids' => [$bilal->id]], $r['open']);
        $r = $say('add Zara Khan zara@example.test as VA of Blue Harbour'); $this->assertSame(['new', 'zara@example.test', 'VA', [$n], 'Zara Khan'], [$r['open']['what'], $r['open']['mail'], $r['open']['role'], $r['open']['shops'], $r['open']['name']]); $this->assertFalse($say('Nobodyhere may refund')['ok']); $this->assertFalse($say('Bilal')['ok']); $r = $say('Bilal until 31 March'); $this->assertSame('-03-31', substr($r['changes'][$bilal->id]['until'], 4));
        $this->assertSame($rows, DB::table('sys_audit_log')->count()); $this->assertSame('TL', DB::table('t_users')->where('id', $sana->id)->value('role_code')); $this->actingAs($bilal); $this->postJson('/api/access/desk/words', ['text' => 'make Bilal manager'])->assertStatus(403);
    }

    public function test_why_and_the_use_of_a_right(): void
    {
        $v = $this->makeUser('VA'); $this->makeUser('VA'); $this->actingAs($this->owner); Perm::setUser($v->id, 'buying.PAY', 'GRANTED', 'Pays on Fridays', null, $this->owner->id); $w = $this->getJson('/api/access/desk/why/' . $v->id . '?code=buying.PAY')->assertOk()->json(); $this->assertTrue($w['may']); $all = implode(' ', array_column($w['lines'], 1)); $this->assertStringContainsString('Pays on Fridays', $all); $this->assertStringContainsString('does not have it', $all);
        \App\Services\ViewOnly::set($v->id, true, $this->owner->id); $w = $this->getJson('/api/access/desk/why/' . $v->id . '?code=buying.PAY')->json(); $this->assertFalse($w['may']); $this->assertStringContainsString('only looks', implode(' ', array_column($w['lines'], 1)));
        foreach (array_keys(AccessDesk::functions()) as $c) { $x = AccessDesk::why($v->id, $c); $this->assertSame(Perm::has(DB::table('t_users')->find($v->id), $c), $x['may']); $this->assertNotSame([], $x['lines']); }
        $m = $this->makeUser('MANAGER'); $this->actingAs($m); $this->getJson('/api/users'); Perm::need($m, 'orders.SEE'); \App\Services\RightUse::write(); $this->assertSame(date('Y-m-d'), substr((string) DB::table('mo_right_use')->where('user_id', $m->id)->where('perm_code', 'orders.SEE')->value('last_on'), 0, 10));
    }

    public function test_the_leaver_list_the_shop_and_the_task(): void
    {
        $acc = $this->rec('t_account', ['fk_id_ent' => 1, 'first_name' => 'Lea', 'sur_name' => 'V', 'f_active' => 1]); $u = $this->makeUser('VA'); DB::table('t_users')->where('id', $u->id)->update(['fk_id_account' => $acc]); $s = $this->shop('Leaver Shop'); DB::table('t_branches')->where('id', $s)->update(['fk_id_seller' => $acc]);
        $t = $this->rec('tasks', ['fk_id_ent' => 1, 'title' => 'Match the bank', 'owner_user_id' => $u->id, 'status' => 'TODO', 'fix_url' => '#/bank']); $this->actingAs($this->owner); $this->postJson('/api/access/desk/outside/' . $u->id, ['place' => 'eBay, Leaver Shop'])->assertOk();
        $l = collect($this->getJson('/api/access/desk/person/' . $u->id)->json('left')); $this->assertFalse($l->firstWhere('k', 'login')['done']); $this->assertStringContainsString('open tasks: 1', $l->firstWhere('k', 'work')['sub']); $this->assertSame('eBay, Leaver Shop', $l->last()['title']);
        $p = collect($this->getJson("/api/access/desk/shop/$s")->assertOk()->json('people')); $this->assertNotNull($p->firstWhere('id', $u->id)); $this->assertFalse($p->firstWhere('id', $u->id)['look']);
        $c = $this->getJson("/api/access/desk/task/$t")->assertOk()->json('can'); $menu = DB::table('sidebar_modules')->where('url', '#/bank')->value('module_key'); if ($menu) { $this->assertFalse($c['ok']); $this->assertStringContainsString('cannot be done', json_encode($this->getJson('/api/access/desk/about/' . $u->id)->json('needs'))); $r = $this->postJson('/api/access/desk/act', ['what' => 'menu', 'id' => $u->id, 'x' => $c['btn'][1][3]])->assertOk()->json(); $this->assertTrue($this->getJson("/api/access/desk/task/$t")->json('can.btn') === []); $this->postJson('/api/access/desk/undo/' . $r['undo'][0])->assertOk(); $this->assertNotSame([], $this->getJson("/api/access/desk/task/$t")->json('can.btn')); }
        $this->postJson('/api/access/desk/stop', ['ids' => [$u->id]])->assertOk(); $line = collect($this->getJson('/api/access/desk')->json('look'))->first(fn ($x) => $x['id'] === $u->id && str_contains($x['title'], 'is stopped, but')); $this->assertNotNull($line); $this->assertSame('leave', $line['btn'][0][1]);
        $v = $this->makeUser('VA'); $this->actingAs($v); foreach (["shop/$s", "task/$t", "why/{$u->id}?code=buying.PAY"] as $x) $this->getJson('/api/access/desk/' . $x)->assertStatus(403);
    }

    public function test_a_request_is_answered_from_the_phone(): void
    {
        $v = $this->makeUser('VA'); $id = Perm::request($v, 'buying.PAY', 'Friday payments'); $n = DB::table('tm_notifications')->where('user_id', $this->owner->id)->where('url', '#/permissions?req=' . $id)->first(); $this->assertNotNull($n); $b = \App\Services\PushActions::for($n); $this->assertSame(['day', 'no'], array_column($b, 'action'));
        $r = \App\Services\PushActions::act(basename($b[0]['url'])); $this->assertTrue($r['ok'], $r['message']); Perm::flush(); $this->assertTrue(Perm::has(DB::table('t_users')->find($v->id), 'buying.PAY')); $this->assertSame('GRANTED', DB::table('mo_access_requests')->where('id', $id)->value('status')); $this->assertFalse(\App\Services\PushActions::act(basename($b[1]['url']))['ok']);
    }
}
