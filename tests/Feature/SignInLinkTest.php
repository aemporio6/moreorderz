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
}
