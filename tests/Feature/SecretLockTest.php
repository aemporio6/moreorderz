<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\RecordService;
use App\Services\SecretLock;
use App\Services\Vault;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 9.3: secrets open only for the real Owner and the logins he names one by one – each with his own second step; the Owner is told; no value is ever logged. */
class SecretLockTest extends TestCase
{
    protected function setUp(): void { parent::setUp(); \App\Services\Choices::set('SECURE_2FA', 'IF_SET_UP', 1); }      // the sensitive zone (9.4) is its own test

    private function bank(): int
    {
        Context::set(1, $this->owner->id);
        $p = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'account_code' => 'SL1', 'first_name' => 'Secret', 'sur_name' => 'Holder', 'f_active' => 1]));
        $this->actingAs($this->owner);
        $id = (int) $this->postJson('/api/record/t_account_bank', ['values' => ['fk_id_account' => $p, 'account_no' => 'GB-55443322', 'memorable_word' => 'redkite']])->assertOk()->json('id');
        return $id;
    }

    private function reveal(object $u, int $id, bool $stepDone = false)
    {
        $this->flushSession(); $t = $this->actingAs($u); if ($stepDone) $t = $t->withSession(['secure_ok_at' => time(), 'secure_seen' => time()]);
        return $t->postJson("/api/reveal/t_account_bank/$id", ['field' => 'memorable_word']);
    }

    public function test_a_role_is_never_enough_only_the_named_with_their_own_step(): void
    {
        $id = $this->bank();
        DB::table('t_users')->where('id', $this->owner->id)->update(['totp_secret' => 'x']); $this->owner->refresh(); $this->reveal($this->owner, $id, true)->assertOk()->assertJsonPath('value', 'redkite');      // the real Owner, with his step, as before (two-step is required for everybody by default – SECURE_2FA)
        $mgr = $this->makeUser('MANAGER'); DB::table('t_users')->where('id', $mgr->id)->update(['totp_secret' => 'x']); $mgr->refresh();
        $this->reveal($mgr, $id, true)->assertForbidden()->assertJsonMissing(['value' => 'redkite']);
        $likeOwner = $this->makeUser('OWNER'); DB::table('t_users')->where('id', $likeOwner->id)->update(['custom_role' => 'Co-owner', 'totp_secret' => 'x']); $likeOwner->refresh();
        $this->assertFalse(SecretLock::may($likeOwner), 'an Owner-like custom role is not enough');
        $this->reveal($likeOwner, $id, true)->assertForbidden();
        $this->assertSame(2, DB::table('sys_audit_log')->where(['table_name' => 't_account_banks', 'record_id' => $id, 'action' => 'REVEAL'])->where('changes_json', 'like', '%DENIED%')->count(), 'each refusal logged');

        SecretLock::set((int) $mgr->id, true, $this->owner); $mgr->refresh();
        $this->reveal($mgr, $id)->assertStatus(428)->assertJsonPath('need', 'CODE');      // named – but his own step first
        $before = DB::table('tm_notifications')->where('user_id', $this->owner->id)->count();
        $this->reveal($mgr, $id, true)->assertOk()->assertJsonPath('value', 'redkite');
        $note = DB::table('tm_notifications')->where('user_id', $this->owner->id)->orderByDesc('id')->first();
        $this->assertSame($before + 1, DB::table('tm_notifications')->where('user_id', $this->owner->id)->count(), 'the Owner is told at once');
        $this->assertStringContainsString('looked at', $note->text); $this->assertStringNotContainsString('redkite', $note->text);
        $this->assertSame(0, DB::table('sys_audit_log')->where('changes_json', 'like', '%redkite%')->count(), 'the value is never logged');
        $this->assertSame(0, DB::table('tm_notifications')->where('text', 'like', '%redkite%')->count());

        $named = $this->makeUser('VA'); SecretLock::set((int) $named->id, true, $this->owner); $named->refresh();
        if (\App\Services\Rights::can('VA', 'VIEW', 't_account_bank')) $this->reveal($named, $id, true)->assertStatus(428)->assertJsonPath('need', 'SETUP');      // no two-step → cannot
        $this->assertSame('SETUP', SecretLock::step(request(), $named)['need'] ?? null, 'without two-step a named person cannot open secrets');
        \App\Services\ViewOnly::set((int) $mgr->id, true, (int) $this->owner->id); $mgr->refresh();
        $this->assertFalse(SecretLock::may($mgr), 'a view-only login never opens secrets');
    }

    public function test_only_the_owner_himself_names_who_may_and_the_card_shows_it(): void
    {
        $mgr = $this->makeUser('MANAGER'); $boss = $this->makeUser('OWNER'); DB::table('t_users')->where('id', $boss->id)->update(['custom_role' => 'Co-owner']); $boss->refresh();
        $this->actingAs($this->owner);
        $card = collect($this->getJson('/api/access-cards')->json('cards'))->firstWhere('id', $mgr->id); $this->assertFalse($card['may_reveal']); $this->assertFalse($card['two_step']);
        $r = $this->postJson('/api/access-cards/' . $mgr->id, ['may_reveal' => true])->assertOk()->json('card'); $this->assertTrue($r['may_reveal']);
        $this->assertTrue(DB::table('sys_audit_log')->where('table_name', 't_users')->where('record_id', $mgr->id)->where('reason', 'like', '%may open secrets%')->exists());
        if (\App\Services\Perm::has($boss, 'admin.permissions')) $this->actingAs($boss)->postJson('/api/access-cards/' . $mgr->id, ['may_reveal' => false])->assertForbidden();
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class); SecretLock::set((int) $mgr->id, false, $boss);
    }

    public function test_hub_can_reveal_alone_is_not_enough(): void
    {
        $u = $this->makeUser('ACCOUNTANT');
        $this->assertFalse(\App\Services\AccHubAdmin::canReveal($u), 'not named → no UTR / NI even as a hub member');
        $this->assertTrue(\App\Services\AccHubAdmin::canReveal($this->owner));
        $this->assertStringContainsString('data-mr', (string) file_get_contents(public_path('app/app.js')));
        $this->assertFalse(Vault::mayReveal(null));
    }
}
