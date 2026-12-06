<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 06-12 21:28: an invitation link opens for its own login only – it says whose it is, and somebody else signed in on that browser is signed out, never let in as the new person. */
class InviteLinkOwnLoginTest extends TestCase
{
    public function test_the_link_names_its_login_and_signs_the_other_person_out(): void
    {
        $u = $this->makeUser('SOURCING'); DB::table('t_users')->where('id', $u->id)->update(['password_hash' => null, 'display_name' => 'Admin 3']);
        $token = bin2hex(random_bytes(24));
        DB::table('sys_password_resets')->insert(['user_id' => $u->id, 'token_hash' => hash('sha256', $token), 'created_at' => now(), 'expires_at' => now()->addHours(48), 'ip' => '1.1.1.1']);
        $this->actingAs($this->owner);
        $this->get("/reset/$token")->assertOk()->assertSee('This link is only for the login')->assertSee($u->login_id)->assertSee('This link is NOT for you', false);
        $this->post("/reset/$token", ['password' => 'Strong-pass-123', 'password_again' => 'Strong-pass-123'])->assertRedirect('/login?fresh=1&login=' . rawurlencode($u->login_id));
        $this->assertFalse(Auth::check(), 'the Owner is signed out of this browser, nobody is signed in');
        $this->assertNotNull(DB::table('t_users')->where('id', $u->id)->value('password_hash'));
        $this->get('/login?fresh=1&login=' . rawurlencode($u->login_id))->assertOk()->assertSee('value="' . $u->login_id . '"', false);
    }
}
