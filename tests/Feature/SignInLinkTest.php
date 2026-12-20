<?php

namespace Tests\Feature;

use App\Services\SignInLink;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 20-12 13:08 – sign-in without a password, part 2: a one-time link by e-mail; every other sign-in check still runs. */
class SignInLinkTest extends TestCase
{
    protected function setUp(): void { parent::setUp(); \App\Services\EasyLogin::$off = true; }

    public function test_a_one_time_link_signs_in_like_the_password_and_works_once(): void
    {
        $u = $this->makeUser('VA'); $u->login_id = 'pat' . uniqid() . '@example.test'; $u->save();
        $before = DB::table('tm_messages')->count();
        // same answer for an unknown e-mail; nothing sent
        $t = null; $this->assertSame(SignInLink::ANSWER, SignInLink::request('nobody@nowhere.test', '1.2.3.4', true, $t));
        $this->assertNull($t); $this->assertSame($before, DB::table('tm_messages')->count());
        $this->post('/login/link', ['login' => 'nobody@nowhere.test'])->assertRedirect('/login')->assertSessionHas('status', SignInLink::ANSWER);
        // the person's own e-mail (here the login is an e-mail) gets the link
        $this->assertSame(SignInLink::ANSWER, SignInLink::request($u->login_id, '1.2.3.4', true, $t));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $t);
        $mail = DB::table('tm_messages')->where('channel', 'EMAIL')->orderByDesc('id')->first();
        $this->assertSame([$u->login_id, 'Your MoreOrderz sign-in link'], [$mail->to_address, $mail->subject]); $this->assertStringContainsString('/login/link/' . $t, $mail->text);
        $this->assertSame(hash('sha256', $t), DB::table('sys_signin_links')->where('user_id', $u->id)->value('token_hash'), 'only the hash is kept');
        // a newer link makes the older one stop working
        $old = $t; SignInLink::request($u->login_id, null, true, $t);
        $this->get("/login/link/$old")->assertRedirect('/login')->assertSessionHasErrors('login');
        // the link opens the same next step as the right password would
        $viaPassword = $this->post('/login', ['login' => $u->login_id, 'password' => 'secret-password'])->headers->get('Location');
        auth()->logout(); $this->flushSession();
        $viaLink = $this->get("/login/link/$t")->headers->get('Location');
        $this->assertSame($viaPassword, $viaLink);
        // it works once
        auth()->logout(); $this->flushSession();
        $this->get("/login/link/$t")->assertRedirect('/login')->assertSessionHasErrors('login');
        $this->assertNotNull(DB::table('sys_signin_links')->where('token_hash', hash('sha256', $t))->value('used_at'));
        // expired
        SignInLink::request($u->login_id, null, true, $t); DB::table('sys_signin_links')->where('token_hash', hash('sha256', $t))->update(['expires_at' => now()->subMinute()]);
        $this->get("/login/link/$t")->assertRedirect('/login')->assertSessionHasErrors('login');
        // a stopped login gets nothing
        DB::table('t_users')->where('id', $u->id)->update(['f_active' => 0]);
        $n = DB::table('sys_signin_links')->count(); SignInLink::request($u->login_id, null, true, $t);
        $this->assertNull($t); $this->assertSame($n, DB::table('sys_signin_links')->count());
    }

    public function test_the_login_page_offers_the_link(): void
    {
        $this->get('/login?tab=link')->assertOk()->assertSee('Send me a sign-in link')->assertSee('No password');
    }

    public function test_the_owner_sends_a_person_his_sign_in_link(): void
    {
        $u = $this->makeUser('VA'); $u->login_id = 'sam' . uniqid() . '@example.test'; $u->save();
        $this->actingAs($this->makeUser('VA'))->postJson("/api/users/{$u->id}/signin-link")->assertForbidden();
        $r = $this->actingAs($this->owner)->postJson("/api/users/{$u->id}/signin-link")->assertOk()->json();
        $this->assertStringContainsString('his e-mail s•••@example.test', $r['message']);
        $this->assertSame(1, DB::table('sys_signin_links')->where('user_id', $u->id)->whereNull('used_at')->count());
        $mail = DB::table('tm_messages')->where('channel', 'EMAIL')->orderByDesc('id')->first(); $this->assertSame($u->login_id, $mail->to_address);
        DB::table('t_users')->where('id', $u->id)->update(['f_active' => 0]);
        $this->actingAs($this->owner)->postJson("/api/users/{$u->id}/signin-link")->assertStatus(422);
    }

    public function test_the_owner_is_warned_until_he_has_two_keys(): void
    {
        $o = $this->owner; DB::table('t_users')->where('id', $o->id)->update(['totp_secret' => null, 'recovery_codes' => null]); DB::table('sys_passkeys')->where('user_id', $o->id)->delete();
        $lines = fn () => collect(\App\Services\LoginHelp::todayLines($o->fresh(), 1))->pluck('title')->all();
        $this->assertContains('Add a second key to your own sign-in', $lines());
        DB::table('t_users')->where('id', $o->id)->update(['totp_secret' => 'X', 'recovery_codes' => json_encode(['a', 'b'])]);
        $this->assertSame(2, \App\Services\LoginHelp::ownerKeys($o));
        $this->assertNotContains('Add a second key to your own sign-in', $lines());
        $this->assertSame([], \App\Services\LoginHelp::todayLines($this->makeUser('VA'), 1), 'only the Owner');
    }
}
