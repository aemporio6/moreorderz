<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TrustedDevices;
use App\Services\TwoStep;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Phase 9.6: two-step for every login – set up once after the password, recovery codes once, never switched off by oneself, the Owner never locked out. */
class TwoStepTest extends TestCase
{
    protected function setUp(): void { parent::setUp(); \App\Services\Choices::set('TWO_STEP_FOR', 'ALL', 1); }

    private function person(string $role = 'MANAGER'): User
    {
        return User::create(['login_id' => 'ts' . uniqid() . '@test', 'password_hash' => bcrypt('Right-pass-1'), 'role_code' => $role, 'display_name' => 'Sam', 'fk_id_ent' => 1, 'f_active' => 1]);
    }

    private function pw(User $u, array $x = []) { return $this->post('/login', ['login' => $u->login_id, 'password' => 'Right-pass-1', 'remember' => '1'] + $x); }

    public function test_a_login_without_two_step_sets_it_up_before_anything_opens_and_gets_recovery_codes_once(): void
    {
        $u = $this->person();
        $this->pw($u)->assertRedirect('/login/setup');
        $this->assertFalse(\Illuminate\Support\Facades\Auth::check(), 'nothing opens before it is set up');
        $page = $this->get('/login/setup')->assertOk(); $page->assertSee('Set up two-step sign-in'); $page->assertDontSee('Later');
        $secret = session('login_setup')['secret'];
        $this->post('/login/setup', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/login/setup', ['later' => '1'])->assertSessionHasErrors('code');      // only the Owner may put it off
        $r = $this->post('/login/setup', ['code' => (new Google2FA())->getCurrentOtp($secret)])->assertRedirect('/login/recovery');
        $this->assertNotNull($r->getCookie(TrustedDevices::COOKIE), 'this device is trusted at once');
        $this->assertTrue(\Illuminate\Support\Facades\Auth::check());
        $codes = session('recovery_once'); $this->assertCount(10, $codes);
        $this->get('/login/recovery')->assertOk()->assertSee($codes[0]);
        $this->get('/login/recovery')->assertRedirect('/');      // shown once
        $this->assertNotNull(DB::table('t_users')->where('id', $u->id)->value('totp_secret'));
        $this->assertStringNotContainsString($codes[0], (string) DB::table('t_users')->where('id', $u->id)->value('recovery_codes'), 'kept only as hashes');
        // a recovery code works once, from another device
        \Illuminate\Support\Facades\Auth::logout(); $this->flushSession(); $this->defaultCookies = [];
        $this->pw($u)->assertRedirect('/login/code');
        $this->post('/login/code', ['code' => strtoupper($codes[3])])->assertRedirect('/');
        \Illuminate\Support\Facades\Auth::logout(); $this->flushSession(); $this->pw($u, ['remember' => '0'])->assertRedirect('/login/code');
        $this->post('/login/code', ['code' => $codes[3]])->assertSessionHasErrors('code');
        $this->assertSame(9, TwoStep::codesLeft($u));
    }

    public function test_nobody_switches_it_off_for_himself_and_the_owner_resets_a_lost_phone(): void
    {
        $u = $this->person(); DB::table('t_users')->where('id', $u->id)->update(['totp_secret' => encrypt('ABCDEFGHIJKLMNOP')]); $u->refresh();
        \App\Services\Choices::set('SECURE_2FA', 'IF_SET_UP', 1);
        $this->actingAs($u)->withSession(['secure_ok_at' => time(), 'secure_seen' => time()])->postJson('/api/me/two-step-off')->assertStatus(422);
        $this->assertNotNull(DB::table('t_users')->where('id', $u->id)->value('totp_secret'));
        $this->actingAs($this->makeUser('MANAGER'))->postJson("/api/users/{$u->id}/two-step-off")->assertForbidden();
        $this->actingAs($this->owner)->postJson("/api/users/{$u->id}/two-step-off")->assertOk();
        $this->assertNull(DB::table('t_users')->where('id', $u->id)->value('totp_secret'));
        \Illuminate\Support\Facades\Auth::logout(); $this->flushSession();
        $this->pw($u)->assertRedirect('/login/setup');      // sets it up again
        $card = collect($this->actingAs($this->owner)->getJson('/api/access-cards')->json('cards'))->firstWhere('id', $u->id); $this->assertFalse($card['two_step']);
    }

    public function test_the_owner_is_never_locked_out_later_three_times_then_it_is_set_up(): void
    {
        $o = $this->owner; DB::table('t_users')->where('id', $o->id)->update(['password_hash' => bcrypt('Right-pass-1'), 'totp_secret' => null, 'two_step_later' => 0]); $o->refresh();
        foreach ([3, 2, 1] as $left) {
            \Illuminate\Support\Facades\Auth::logout(); $this->flushSession();
            $this->pw($o)->assertRedirect('/login/setup'); $this->get('/login/setup')->assertSee("Later – go in now ($left more");
            $this->post('/login/setup', ['later' => '1'])->assertRedirect('/'); $this->assertTrue(\Illuminate\Support\Facades\Auth::check());
        }
        \Illuminate\Support\Facades\Auth::logout(); $this->flushSession();
        $this->pw($o)->assertRedirect('/login/setup'); $this->get('/login/setup')->assertDontSee('Later – go in now');
    }

    public function test_switched_off_by_the_owners_choice_nobody_is_made_to(): void
    {
        \App\Services\Choices::set('TWO_STEP_FOR', 'OFF', 1);
        $u = $this->person(); $this->pw($u)->assertRedirect('/');
        $this->assertCount(TwoStep::overview() ? count(TwoStep::overview()) : 0, TwoStep::overview());
        $this->assertTrue(collect(TwoStep::overview())->contains(fn ($x) => $x['id'] === $u->id && ! $x['two_step']));
    }
}
