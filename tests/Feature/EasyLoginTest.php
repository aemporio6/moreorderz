<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Choices;
use App\Services\EasyLogin;
use App\Services\RecordService;
use App\Services\SecretLock;
use App\Services\TrustedDevices;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 9.6b (owner 05-12 11:27 / 11:34): the Owner and a Partner sign in once – no codes after; the Owner's quick fingerprint only where a mistake can break things. */
class EasyLoginTest extends TestCase
{
    protected function setUp(): void { parent::setUp(); Choices::set('TWO_STEP_FOR', 'ALL', 1); Choices::set('SECURE_2FA', 'REQUIRE', 1); }

    public function test_the_owner_is_never_asked_a_code_after_the_sign_in(): void
    {
        DB::table('t_users')->where('id', $this->owner->id)->update(['totp_secret' => encrypt('ABCDEFGHIJKLMNOP')]); $this->owner->refresh();
        $this->actingAs($this->owner); $m = $this->makeUser('MANAGER');
        foreach (['t_account_banks', 't_account_paypal', 'fin_investor_agreements'] as $t) if ($f = RecordService::formOfTable($t)) $this->assertNotSame(428, $this->getJson("/api/list/$f")->status(), "$t opens without a code");
        $this->postJson('/api/access-cards/' . $m->id, ['view_only' => true])->assertOk();      // giving roles / access: no code
        $this->getJson('/api/backups')->assertOk();
        $r = $this->getJson('/api/list/' . RecordService::formOfTable('t_product_vendors')); $this->assertSame('none', $r->headers->get('X-Zone'), 'no zone chip for the Owner');
        // without two-step set up he is not stopped either (he set it up at the sign-in or pressed Later)
        DB::table('t_users')->where('id', $this->owner->id)->update(['totp_secret' => null]); $this->owner->refresh(); $this->actingAs($this->owner);
        $this->assertNotSame(428, $this->getJson('/api/list/' . RecordService::formOfTable('t_account_banks'))->status());
    }

    public function test_a_partner_signs_in_easy_but_opens_only_what_the_owner_gave_him(): void
    {
        $p = User::create(['login_id' => 'pt' . uniqid() . '@test', 'password_hash' => bcrypt('x-Pass-12'), 'role_code' => 'PARTNER', 'display_name' => 'Pat', 'fk_id_ent' => 1, 'f_active' => 1]);
        $this->assertTrue(EasyLogin::is($p)); $this->assertFalse(SecretLock::may($p), 'not named → no secrets, however easy his sign-in');
        $this->assertNull(\App\Services\SecureStep::needed(request(), $p));
        SecretLock::set((int) $p->id, true, $this->owner); $p->refresh();
        $this->assertTrue(SecretLock::may($p)); $this->assertNull(SecretLock::step(request(), $p), 'named by the Owner → opens without a code');
        $this->assertSame(400, TrustedDevices::days($p));
        $m = $this->makeUser('MANAGER'); $this->assertFalse(EasyLogin::is($m)); $this->assertSame(30, TrustedDevices::days($m), 'everybody else as before');
        $co = $this->makeUser('OWNER'); DB::table('t_users')->where('id', $co->id)->update(['custom_role' => 'Co-owner']); $this->assertFalse(EasyLogin::is($co->fresh()), 'an Owner-like custom role is not the Owner');
        $this->assertSame('SETUP', \App\Services\SecureStep::needed(request(), $m)['need'] ?? null, 'a Manager is still asked');
    }

    public function test_the_owners_trusted_device_does_not_run_out(): void
    {
        DB::table('t_users')->where('id', $this->owner->id)->update(['password_hash' => bcrypt('Right-pass-1'), 'totp_secret' => null, 'two_step_later' => 0]); $this->owner->refresh();
        $this->post('/login', ['login' => 'owner@test', 'password' => 'Right-pass-1', 'remember' => '1'])->assertRedirect('/login/setup');
        $r = $this->post('/login/setup', ['later' => '1'])->assertRedirect('/');
        $c = $r->getCookie(TrustedDevices::COOKIE); $this->assertEqualsWithDelta(time() + 400 * 86400, $c->getExpiresTime(), 120, '400 days, renewed by use');
        $this->assertGreaterThan(now()->addDays(390), new \DateTime((string) DB::table('sys_trusted_devices')->where('user_id', $this->owner->id)->value('expires_at')));
    }

    public function test_a_can_break_action_asks_the_owners_fingerprint_only_when_he_has_one(): void
    {
        $this->actingAs($this->owner); $m = $this->makeUser('MANAGER'); DB::table('t_users')->where('id', $m->id)->update(['totp_secret' => encrypt('ABCDEFGHIJKLMNOP')]);
        $this->postJson("/api/users/{$m->id}/two-step-off")->assertOk();      // no fingerprint on his login → the page's own confirm is the step
        DB::table('t_users')->where('id', $m->id)->update(['totp_secret' => encrypt('ABCDEFGHIJKLMNOP')]);
        DB::table('sys_passkeys')->insert(['user_id' => $this->owner->id, 'credential_id' => 'abc', 'public_key' => 'x', 'alg' => -7, 'sign_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->postJson("/api/users/{$m->id}/two-step-off")->assertStatus(428)->json(); $this->assertSame('CONFIRM', $r['need']); $this->assertSame("Reset somebody's two-step", $r['what']);
        $this->assertNotNull(DB::table('t_users')->where('id', $m->id)->value('totp_secret'), 'nothing done before the fingerprint');
        EasyLogin::confirmed(request(), $r['path']); $this->withSession(['owner_confirm' => [$r['path'] => time()]])->postJson("/api/users/{$m->id}/two-step-off")->assertOk();
        $this->assertNull(DB::table('t_users')->where('id', $m->id)->value('totp_secret'));
        $this->postJson('/api/access-cards/' . $m->id, ['view_only' => true])->assertOk();      // an ordinary change never asks
        $this->assertStringContainsString("data.need === 'CONFIRM'", (string) file_get_contents(public_path('app/app.js')));
    }
}
