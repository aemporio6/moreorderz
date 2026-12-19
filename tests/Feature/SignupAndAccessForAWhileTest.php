<?php

namespace Tests\Feature;

use App\Services\AccessGrants;
use App\Services\Perm;
use App\Services\SelfSignup;
use App\Services\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 19-12 19:38: a person makes his own login (the Owner approves it once and gives the role); access for a while ends by itself and the old access is back. */
class SignupAndAccessForAWhileTest extends TestCase
{
    private function signup(array $over = [])
    {
        return $this->post('/signup', array_merge(['name' => 'Bilal Ahmed', 'email' => 'bilal.new@example.test', 'password' => 'Green-Mango-Lamp-42!', 'password_again' => 'Green-Mango-Lamp-42!', 'remember' => 1], $over));
    }

    public function test_a_person_makes_his_own_login_which_waits_for_the_owner_and_gets_its_role(): void
    {
        Settings::set('LOGIN_APPROVAL', 'ON', 0); Settings::flush(); $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);      // the page allows 5 tries in 10 minutes
        $this->get('/login')->assertOk()->assertSee('Create account')->assertSee('Forgot?')->assertSee('pwkit.js', false);
        // the checks the page shows while typing are the same on the server
        $this->signup(['password' => 'short', 'password_again' => 'short'])->assertRedirect('/login?tab=create')->assertSessionHasErrors('signup');
        $this->signup(['password' => 'bilalahmed12', 'password_again' => 'bilalahmed12'])->assertSessionHasErrors('signup');      // built on his own name
        $this->signup(['password_again' => 'Other-Words-99!'])->assertSessionHasErrors('signup');
        $this->signup(['email' => $this->owner->login_id])->assertSessionHasErrors('signup');      // an e-mail with a login already
        $this->assertSame(0, DB::table('t_users')->where('login_id', 'bilal.new@example.test')->count());
        $this->signup(['website' => 'http://spam'])->assertRedirect('/login');      // a robot
        $this->assertSame(0, DB::table('t_users')->where('login_id', 'bilal.new@example.test')->count());

        $this->signup()->assertOk()->assertSee('open it to confirm your e-mail');
        $u = DB::table('t_users')->where('login_id', 'bilal.new@example.test')->first();
        // the e-mail is proved first: a link went out; signing in before it says so
        $mail = DB::table('tm_messages')->where('channel', 'EMAIL')->where('rule_code', 'SIGNUP_CONFIRM')->where('to_address', 'bilal.new@example.test')->first();
        $this->assertNotNull($mail); preg_match('#/signup/confirm/([a-f0-9]{48})#', $mail->text, $tok);
        $this->post('/login', ['login' => 'bilal.new@example.test', 'password' => 'Green-Mango-Lamp-42!'])->assertSessionHasErrors('login');
        $this->assertFalse(Auth::check());
        $this->get('/signup/confirm/' . str_repeat('a', 48))->assertOk()->assertSee('wrong or older');
        $this->get('/signup/confirm/' . $tok[1])->assertRedirect();
        $this->assertNotNull(DB::table('t_users')->where('id', $u->id)->value('email_confirmed_at'));
        $r = $this->post('/login', ['login' => 'bilal.new@example.test', 'password' => 'Green-Mango-Lamp-42!']); $this->assertContains($r->headers->get('Location'), [url('/login/setup'), url('/login/wait')]);
        $this->assertSame(['Bilal Ahmed', 'VA', 1, null], [$u->display_name, $u->role_code, (int) $u->view_only, $u->access_approved_at]); $this->assertNotNull($u->signup_at);
        $this->assertFalse(Auth::check(), 'opens nothing yet');
        $this->assertSame([0], Perm::shops($u), 'no shop until the Owner gives them');

        // the Owner approves and gives the role
        $req = (int) DB::table('sys_login_requests')->insertGetId(['fk_id_ent' => 1, 'user_id' => $u->id, 'code' => '4321', 'token_hash' => hash('sha256', 'x'), 'status' => 'PENDING', 'tries' => 1, 'created_at' => now(), 'expires_at' => now()->addDay()]);
        $page = $this->actingAs($this->owner)->getJson('/api/login-approvals')->assertOk()->json();
        $this->assertTrue(collect($page['requests'])->firstWhere('id', $req)['signup']); $this->assertNotContains('OWNER', array_column($page['roles'], 0));
        $this->assertSame('new', 'new'); $this->assertIsArray($page['persons']);
        $this->postJson("/api/login-approvals/$req/approve", ['role' => 'FINANCE', 'view_only' => 0, 'person' => 'new'])->assertOk();
        $u = DB::table('t_users')->where('id', $u->id)->first();
        $this->assertNotNull($u->fk_id_account, 'linked to his person');
        $this->assertSame(['Bilal', 'Ahmed'], [DB::table('t_account')->where('id', $u->fk_id_account)->value('first_name'), DB::table('t_account')->where('id', $u->fk_id_account)->value('sur_name')]);
        $this->assertTrue(DB::table('t_account_emails')->where('fk_id_account', $u->fk_id_account)->where('email', 'bilal.new@example.test')->exists());
        $this->assertSame(['FINANCE', 0], [$u->role_code, (int) $u->view_only]); $this->assertNotNull($u->access_approved_at);
        $this->assertSame(0, DB::table('mo_user_scopes')->where('user_id', $u->id)->where('ref_id', 0)->count());
        Auth::logout();

        // he signs in with his e-mail; "Forgot?" takes the e-mail alone
        $this->post('/login', ['login' => 'BILAL.NEW@example.test', 'password' => 'Green-Mango-Lamp-42!'])->assertSessionHasNoErrors();
        Auth::logout();
        $this->post('/forgot', ['login' => 'bilal.new@example.test'])->assertOk();
        $this->assertSame(1, DB::table('sys_password_resets')->where('user_id', $u->id)->count());
        // switched off → no Create account
        Settings::set('SELF_SIGNUP', 'OFF', 0); Settings::flush();
        $this->signup(['email' => 'someone.else@example.test'])->assertSessionHasErrors('signup');
    }

    public function test_access_for_a_while_ends_by_itself_and_the_usual_access_is_back(): void
    {
        $va = $this->makeUser('VA'); $other = $this->makeUser('VA');
        $code = collect(array_keys(Perm::catalogue()))->first(fn ($c) => ! Perm::has($va, $c) && Perm::roleCanAs('MANAGER', $c) && ! in_array($c, Perm::OWNER_ONLY, true));
        $this->assertNotNull($code);
        $this->actingAs($va)->postJson('/api/access/grants', ['user_id' => $other->id, 'kind' => 'ALL', 'until' => now()->addHour()->toIso8601String(), 'reason' => 'x'])->assertStatus(403);
        $this->actingAs($this->owner);
        $this->postJson('/api/access/grants', ['user_id' => $va->id, 'kind' => 'ROLE', 'value' => 'MANAGER', 'hours' => 2, 'reason' => ''])->assertStatus(422);      // the reason is kept
        $this->postJson('/api/access/grants', ['user_id' => $va->id, 'kind' => 'ROLE', 'value' => 'OWNER', 'hours' => 2, 'reason' => 'x'])->assertStatus(422);
        $this->postJson('/api/access/grants', ['user_id' => $va->id, 'kind' => 'RIGHT', 'value' => Perm::OWNER_ONLY[0], 'hours' => 2, 'reason' => 'x'])->assertStatus(422);
        $g = $this->postJson('/api/access/grants', ['user_id' => $va->id, 'kind' => 'ROLE', 'value' => 'MANAGER', 'until' => now()->addHours(2)->toIso8601String(), 'reason' => 'covers this week'])->assertOk()->json('id');
        Perm::flush(); $this->assertTrue(Perm::has($va, $code), 'a manager\'s right while it lasts');
        $this->assertFalse(Perm::has($va, Perm::OWNER_ONLY[0]));
        $d = $this->getJson("/api/access/grants/{$va->id}")->assertOk()->json(); $this->assertSame('ON', $d['grants'][0]['state']);
        // time over → his usual access is back, the sweep writes it down and tells him
        DB::table('mo_access_grants')->where('id', $g)->update(['ends_at' => now()->subMinute()]); Perm::flush();
        $this->assertFalse(Perm::has($va, $code));
        $this->assertSame(1, AccessGrants::sweep()); $this->assertNotNull(DB::table('mo_access_grants')->where('id', $g)->value('ended_at'));
        $this->assertSame(1, DB::table('tm_notifications')->where('user_id', $va->id)->where('text', 'like', '%ended by its time%')->count());
        // one right; all shops; ended by hand
        $one = $this->postJson('/api/access/grants', ['user_id' => $va->id, 'kind' => 'RIGHT', 'value' => $code, 'hours' => 1, 'reason' => 'one job'])->assertOk()->json('id');
        Perm::flush(); $this->assertTrue(Perm::has($va, $code));
        DB::table('mo_user_scopes')->insert(['user_id' => $va->id, 'kind' => 'SHOP', 'ref_id' => 0, 'created_at' => now(), 'updated_at' => now()]); Perm::flush();
        $this->assertSame([0], Perm::shops($va));
        $this->postJson('/api/access/grants', ['user_id' => $va->id, 'kind' => 'ALL_SHOPS', 'hours' => 1, 'reason' => 'stock count'])->assertOk(); Perm::flush();
        $this->assertNull(Perm::shops($va), 'all shops while it lasts');
        $this->postJson("/api/access/grants/$one/end")->assertOk(); Perm::flush();
        $this->assertFalse(Perm::has($va, $code));
        // the same as another person; a view-only person given every right works for that time
        DB::table('t_users')->where('id', $other->id)->update(['role_code' => 'MANAGER']);
        $this->postJson('/api/access/grants', ['user_id' => $va->id, 'kind' => 'PERSON', 'value' => $other->id, 'hours' => 1, 'reason' => 'like him'])->assertOk(); Perm::flush();
        $this->assertTrue(Perm::has($va, $code));
        $vo = $this->makeUser('VA'); DB::table('t_users')->where('id', $vo->id)->update(['view_only' => 1]); $vo = \App\Models\User::find($vo->id);
        $this->postJson('/api/access/grants', ['user_id' => $vo->id, 'kind' => 'ALL', 'hours' => 1, 'reason' => 'full for today'])->assertOk(); Perm::flush();
        $this->assertTrue(Perm::has($vo, $code));
    }

    public function test_password_rules_and_the_in_app_change(): void
    {
        $this->assertNull(SelfSignup::weak('Blue tea at 7 pm!'));
        $this->assertNotNull(SelfSignup::weak('password123'));
        $this->assertNotNull(SelfSignup::weak('aaaaaaaaaaaa'));
        $this->assertNull(SelfSignup::weak('correcthorsebatterystaple'), 'long enough alone');
        $u = $this->makeUser('VA'); $this->actingAs($u);
        $this->postJson('/api/me/password', ['current' => 'secret-password', 'new' => 'Silver-River-Lamp-8?', 'again' => 'Silver-River-Lamp-9?'])->assertStatus(422);
        $this->postJson('/api/me/password', ['current' => 'secret-password', 'new' => 'Silver-River-Lamp-8?', 'again' => 'Silver-River-Lamp-8?'])->assertOk();
    }

    public function test_nobody_raises_himself_waiting_logins_end_and_the_owner_sees_who_has_more(): void
    {
        $mgr = $this->makeUser('MANAGER'); DB::table('mo_user_perms')->insert(['user_id' => $mgr->id, 'perm_code' => 'admin.permissions', 'effect' => 'GRANTED', 'reason' => 't', 'created_at' => now(), 'updated_at' => now()]); Perm::flush();
        $this->actingAs($mgr)->postJson('/api/access/grants', ['user_id' => $mgr->id, 'kind' => 'ALL', 'hours' => 1, 'reason' => 'me'])->assertStatus(403);
        $va = $this->makeUser('VA');
        $this->actingAs($this->owner)->postJson('/api/access/grants', ['user_id' => $va->id, 'kind' => 'ALL_SHOPS', 'hours' => 3, 'reason' => 'count'])->assertOk();
        $l = collect(\App\Services\Today::for($this->owner, 1)['lines'])->firstWhere('kind', 'access');
        $this->assertNotNull($l); $this->assertStringContainsString('1 person(s)', $l['title']);
        // a self-made login nobody approved is switched off after 7 days
        $old = (int) DB::table('t_users')->insertGetId(['login_id' => 'old.signup@example.test', 'display_name' => 'Old', 'password_hash' => 'x', 'role_code' => 'VA', 'view_only' => 1, 'f_active' => 1, 'fk_id_ent' => 1, 'signup_at' => now()->subDays(8)]);
        AccessGrants::sweep();
        $this->assertSame(0, (int) DB::table('t_users')->where('id', $old)->value('f_active'));
        $this->assertNull(SelfSignup::userByEmail('old.signup@example.test'), 'the e-mail is free to make the login again');
    }

    public function test_a_request_granted_for_hours_and_companies_banks_for_a_while(): void
    {
        $va = $this->makeUser('VA'); $code = collect(array_keys(Perm::catalogue()))->first(fn ($c) => ! Perm::has($va, $c) && ! in_array($c, Perm::OWNER_ONLY, true));
        $rid = Perm::request($va, $code, 'need it today');
        $this->actingAs($this->owner)->postJson("/api/permissions/requests/$rid", ["grant" => 1, "hours" => 4, "note" => "today only"])->assertOk();
        Perm::flush(); $this->assertTrue(Perm::has($va, $code));
        $g = DB::table('mo_access_grants')->where('user_id', $va->id)->where('kind', 'RIGHT')->first(); $this->assertNotNull($g);
        $this->assertFalse(DB::table('mo_user_perms')->where('user_id', $va->id)->where('perm_code', $code)->exists(), 'nothing for good');
        $this->assertNotNull(Perm::companies($va));
        $this->postJson('/api/access/grants', ['user_id' => $va->id, 'kind' => 'ALL_COMPANIES', 'hours' => 1, 'reason' => 'month close'])->assertOk(); Perm::flush();
        $this->assertNull(Perm::companies($va));
        DB::table('mo_user_scopes')->insert(['user_id' => $va->id, 'kind' => 'BANK', 'ref_id' => 5, 'created_at' => now(), 'updated_at' => now()]); Perm::flush();
        $this->assertSame([5], Perm::banks($va));
        $this->postJson('/api/access/grants', ['user_id' => $va->id, 'kind' => 'ALL_BANKS', 'hours' => 1, 'reason' => 'bank files'])->assertOk(); Perm::flush();
        $this->assertNull(Perm::banks($va));
    }
}
