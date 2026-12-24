<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Context;
use App\Services\Perm;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Audit 24-12: the sign-in doors, what hangs on a record, plain words instead of a fault, and one question for the menu's roles. */
class AuditDoorsTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function person(string $role): User { $u = $this->makeUser($role); DB::table('t_users')->where('id', $u->id)->update(['login_id' => 'p' . uniqid() . '@example.com', 'display_name' => 'Sara Khan']); return User::find($u->id); }
    private function signIn(string $login, string $pw, string $ip): bool { app('auth')->forgetGuards(); session()->flush(); $this->withServerVariables(['REMOTE_ADDR' => $ip])->from('/login')->post('/login', ['login' => $login, 'password' => $pw]); return str_contains(json_encode(session()->all()), 'Too many tries'); }

    public function test_one_network_or_one_login_cannot_be_tried_without_end(): void
    {
        $held = 0; for ($i = 0; $i < 60; $i++) $held += (int) $this->signIn("person$i@example.com", 'Password123', '9.9.9.9'); $this->assertSame(20, $held, 'one network, many logins: stops after 40');
        $u = $this->person('VA'); $held = 0; for ($i = 0; $i < 40; $i++) $held += (int) $this->signIn($u->login_id, 'wrong' . $i, "8.8.1.$i"); $this->assertSame(15, $held, 'one login, many networks: stops after 25');
        $v = $this->person('VA'); $this->assertFalse($this->signIn($v->login_id, 'secret-password', '7.7.7.7')); $this->assertTrue(auth()->check(), 'everybody else signs in as before');
    }

    public function test_a_new_password_is_a_good_one_and_ends_the_old_sign_in_link(): void
    {
        $u = $this->person('VA'); $link = null; \App\Services\SignInLink::request($u->login_id, '1.1.1.1', true, $link); $t = null; \App\Services\PasswordReset::request($u->login_id, $u->login_id, '1.1.1.1', $t);
        $this->from("/reset/$t")->post("/reset/$t", ['password' => 'password12', 'password_again' => 'password12']); $this->assertFalse(Hash::check('password12', User::find($u->id)->password_hash));
        $this->post("/reset/$t", ['password' => 'Blue tea at 7 pm!', 'password_again' => 'Blue tea at 7 pm!']); $this->assertTrue(Hash::check('Blue tea at 7 pm!', User::find($u->id)->password_hash));
        app('auth')->forgetGuards(); $this->get("/login/link/$link"); $this->assertFalse(auth()->check(), 'the link sent before the new password is dead');
    }

    public function test_papers_and_people_of_another_company_stay_closed(): void
    {
        DB::table('t_enterprise')->insertOrIgnore(['id' => 2, 'fk_id_module' => 0, 'iso_ent' => 'TW2', 'ent_name' => 'Second Ltd', 'ent_address' => 'x', 'f_active' => 1, 'ent_short' => 'TW2']);
        $s = $this->f('t_sales', ['fk_id_ent' => 1, 'order_no' => 'AD-1', 'sku' => 'X', 'qty' => 1, 'total_amount' => 9, 'd_order' => '2026-10-05']); $p = $this->f('t_account', ['fk_id_ent' => 1, 'first_name' => 'Ali', 'sur_name' => 'One', 'account_code' => 'AD1', 'f_active' => 1]); $e = $this->f('t_account_emails', ['fk_id_account' => $p, 'email' => 'ali@example.com', 'f_active' => 1]);
        $go = function (User $u, string $url) { app('auth')->forgetGuards(); Perm::flush(); Context::set(null, null); return $this->actingAs($u)->withSession(['ent' => $u->fk_id_ent])->getJson("/api/$url")->getStatusCode(); };
        $mine = $this->makeUser('MANAGER'); $other = $this->makeUser('MANAGER', 2);
        foreach (["docs/sale_line/$s", "lineage/sale_line/$s", "record/t_account_email/$e"] as $url) $this->assertSame([200, 404], [$go($mine, $url), $go($other, $url)], $url);
    }

    public function test_a_wrong_number_gets_plain_words_and_the_pages_carry_safe_headers(): void
    {
        $this->actingAs($this->owner); $this->getJson('/api/tasks/999999/panel')->assertStatus(422)->assertJsonPath('message', 'Task not found.'); $this->postJson('/api/products/view', [])->assertOk(); $this->postJson('/api/cycle/next', [])->assertStatus(422); $this->getJson('/api/export/no_such_form')->assertStatus(404);
        $this->get('/privacy')->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_a_link_that_turns_inside_the_server_is_refused(): void
    {
        $m = new \ReflectionMethod(\App\Services\Intake::class, 'outsideOnly'); $m->invoke(null, 'https://8.8.8.8/file.pdf');
        foreach (['https://127.0.0.1/x', 'https://10.0.0.5/x', 'https://169.254.169.254/latest', 'https://[::1]/x', 'https://localhost/x'] as $l) { try { $m->invoke(null, $l); $this->fail($l); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('inside the server', $e->getMessage()); } }
    }

    public function test_the_first_page_of_a_va_does_not_ask_the_same_question_a_thousand_times(): void
    {
        $u = $this->makeUser('VA'); app('auth')->forgetGuards(); Perm::flush(); DB::flushQueryLog(); DB::enableQueryLog(); $this->actingAs($u)->getJson('/api/boot')->assertOk(); $q = collect(DB::getQueryLog())->pluck('query'); DB::disableQueryLog();
        $this->assertLessThan(10, $q->filter(fn ($x) => str_contains($x, 'sidebar_modules'))->count());
    }
}
