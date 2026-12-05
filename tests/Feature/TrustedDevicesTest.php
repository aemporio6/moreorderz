<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TrustedDevices;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Phase 9.5: sign in once per device – 30 days renewed by use, the second step once per device, a new device asks + the Owner told, sign out one, a new password ends all. */
class TrustedDevicesTest extends TestCase
{
    private string $secret;

    private function person(): User
    {
        $g = new Google2FA(); $this->secret = $g->generateSecretKey(32);
        $u = User::create(['login_id' => 'td' . uniqid() . '@test', 'password_hash' => bcrypt('Right-pass-1'), 'role_code' => 'MANAGER', 'display_name' => 'Tara', 'fk_id_ent' => 1, 'f_active' => 1]);
        DB::table('t_users')->where('id', $u->id)->update(['totp_secret' => encrypt($this->secret)]);
        return $u->fresh();
    }

    /** a different browser: no cookies of the last one */
    private function newBrowser(): void { $this->defaultCookies = []; $this->flushSession(); \Illuminate\Support\Facades\Auth::logout(); }

    private function signIn(User $u, ?string $cookie = null, bool $remember = true)
    {
        $t = $cookie ? $this->withCookie(TrustedDevices::COOKIE, $cookie) : $this;
        return $t->post('/login', ['login' => $u->login_id, 'password' => 'Right-pass-1'] + ($remember ? ['remember' => '1'] : []));
    }

    public function test_the_second_step_is_asked_once_per_device_and_a_new_device_asks_again(): void
    {
        $u = $this->person(); $bell = DB::table('tm_notifications')->where('user_id', $this->owner->id)->count();
        $this->signIn($u)->assertRedirect('/login/code');
        $r = $this->post('/login/code', ['code' => (new Google2FA())->getCurrentOtp($this->secret)])->assertRedirect('/');
        $tok = $r->getCookie(TrustedDevices::COOKIE)?->getValue(); $this->assertNotEmpty($tok);
        $c = $r->getCookie(TrustedDevices::COOKIE, false); $this->assertTrue($c->isHttpOnly()); $this->assertSame('lax', $c->getSameSite());
        $this->assertEqualsWithDelta(time() + 30 * 86400, $c->getExpiresTime(), 120, '30 days');
        $this->assertSame($bell + 1, DB::table('tm_notifications')->where('user_id', $this->owner->id)->count(), 'the Owner is told about the new device');
        $this->assertSame(0, DB::table('sys_trusted_devices')->where('token_hash', $tok)->count(), 'only a hash is kept'); $this->assertSame(1, DB::table('sys_trusted_devices')->where('token_hash', hash('sha256', $tok))->count());
        $this->assertSame(0, DB::table('sys_audit_log')->where('changes_json', 'like', '%' . substr($tok, 0, 20) . '%')->count());
        // sign out, sign in again on the same device: password only, no code
        $this->post('/logout'); $this->flushSession();
        $this->signIn($u, $tok)->assertRedirect('/');
        // another device (no key): asked again
        $this->post('/logout'); $this->newBrowser();
        $this->signIn($u)->assertRedirect('/login/code');
        // the same device from another country (when the server is told the country): asked again, the Owner told
        $this->newBrowser(); DB::table('sys_trusted_devices')->update(['country' => 'GB']);
        $this->withHeader('CF-IPCountry', 'NG')->withCookie(TrustedDevices::COOKIE, $tok)->post('/login', ['login' => $u->login_id, 'password' => 'Right-pass-1', 'remember' => '1'])->assertRedirect('/login/code');
        $this->assertStringContainsString('another country', (string) DB::table('tm_notifications')->where('user_id', $this->owner->id)->orderByDesc('id')->value('text'));
    }

    public function test_a_trusted_device_stays_signed_in_30_days_renewed_by_use_and_ends_with_a_new_password(): void
    {
        $u = $this->person(); $this->signIn($u); $tok = $this->post('/login/code', ['code' => (new Google2FA())->getCurrentOtp($this->secret)])->getCookie(TrustedDevices::COOKIE)->getValue();
        // a new session (the browser was closed): signed in by the device itself
        \Illuminate\Support\Facades\Auth::logout(); $this->flushSession();
        $this->withCredentials()->withCookie(TrustedDevices::COOKIE, $tok)->getJson('/api/boot')->assertOk()->assertJsonPath('user.id', $u->id);
        // 29 days later still in, and use renews; 31 days without use: out
        DB::table('sys_trusted_devices')->update(['last_used_at' => now()->subDays(29), 'expires_at' => now()->addDay()]);
        \Illuminate\Support\Facades\Auth::logout(); $this->flushSession();
        $this->withCredentials()->withCookie(TrustedDevices::COOKIE, $tok)->getJson('/api/boot')->assertOk();
        $this->assertGreaterThan(now()->addDays(29), new \DateTime((string) DB::table('sys_trusted_devices')->value('expires_at')), 'renewed by use');
        DB::table('sys_trusted_devices')->update(['expires_at' => now()->subMinute()]);
        \Illuminate\Support\Facades\Auth::logout(); $this->flushSession();
        $this->withCredentials()->withCookie(TrustedDevices::COOKIE, $tok)->getJson('/api/boot')->assertUnauthorized();
        // a new password ends every trusted device
        DB::table('sys_trusted_devices')->update(['expires_at' => now()->addDays(10)]);
        DB::table('t_users')->where('id', $u->id)->update(['password_hash' => bcrypt('New-pass-2')]);
        \Illuminate\Support\Facades\Auth::logout(); $this->flushSession();
        $this->withCredentials()->withCookie(TrustedDevices::COOKIE, $tok)->getJson('/api/boot')->assertUnauthorized();
        $this->assertSame('PASSWORD', DB::table('sys_trusted_devices')->value('end_reason'));
    }

    public function test_devices_are_listed_and_signed_out_one_by_one_the_owner_sees_all(): void
    {
        $u = $this->person(); $this->signIn($u); $tok = $this->post('/login/code', ['code' => (new Google2FA())->getCurrentOtp($this->secret)])->getCookie(TrustedDevices::COOKIE)->getValue();
        $list = $this->getJson('/api/trusted-devices')->assertOk()->json('devices'); $this->assertCount(1, $list); $this->assertTrue($list[0]['mine']);
        $this->assertStringNotContainsString($tok, json_encode($list));
        $other = $this->makeUser('VA'); $this->actingAs($other); $this->postJson('/api/trusted-devices/' . $list[0]['id'] . '/end')->assertForbidden();
        $this->actingAs($this->owner); $this->assertCount(1, collect($this->getJson('/api/trusted-devices?all=1')->json('devices'))->where('who', 'Tara'));
        $this->postJson('/api/trusted-devices/' . $list[0]['id'] . '/end')->assertOk();
        $this->assertSame('BY_OWNER', DB::table('sys_trusted_devices')->value('end_reason'));
        \Illuminate\Support\Facades\Auth::logout(); $this->flushSession();
        $this->withCredentials()->withCookie(TrustedDevices::COOKIE, $tok)->getJson('/api/boot')->assertUnauthorized();
        $this->signIn($u, $tok)->assertRedirect('/login/code');      // signed out device: the code again
        $this->assertStringContainsString('Devices & sign-ins', (string) file_get_contents(public_path('app/app.js')));
    }

    public function test_untick_keep_me_signed_in_on_a_strange_computer(): void
    {
        $u = $this->person(); $this->signIn($u, null, false);
        $r = $this->post('/login/code', ['code' => (new Google2FA())->getCurrentOtp($this->secret)])->assertRedirect('/');
        $this->assertNull($r->getCookie(TrustedDevices::COOKIE, false)); $this->assertSame(0, DB::table('sys_trusted_devices')->count());
    }
}
