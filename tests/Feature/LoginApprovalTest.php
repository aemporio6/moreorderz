<?php

namespace Tests\Feature;

use App\Services\LoginApproval;
use App\Services\RecordService;
use App\Services\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 06-12 19:42: every login except the Owner's waits for his approval once (WhatsApp / e-mail / bell); 48 hours; Stop any time. */
class LoginApprovalTest extends TestCase
{
    private function on(): void { Settings::set('LOGIN_APPROVAL', 'ON', 0); Settings::flush(); }

    private function ownerOnWhatsApp(): int
    {
        DB::table('api_connections')->whereIn('adapter', ['WHATSAPP_CLOUD', 'WHATSAPP_360', 'WHATSAPP_LOG'])->update(['status' => 'OFF']);
        DB::table('api_connections')->insert(RecordService::fillNotNull('api_connections', ['fk_id_ent' => 1, 'adapter' => 'WHATSAPP_LOG', 'provider' => 'WHATSAPP', 'label' => 'MoreOrderz UK', 'status' => 'CONNECTED', 'settings_json' => '{}']));
        $p = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Owner', 'f_active' => 1, 'wa_enabled' => 1, 'whatsapp_number' => '+447000000001']));
        DB::table('t_users')->where('id', $this->owner->id)->update(['fk_id_account' => $p]); $this->owner->fk_id_account = $p;
        DB::table('wa_inbound')->insert(RecordService::fillNotNull('wa_inbound', ['fk_id_ent' => 1, 'provider_msg_id' => 'in-' . uniqid(), 'phone' => '447000000001', 'fk_id_account' => $p, 'body' => 'hi', 'status' => 'NEW', 'received_at' => now()]));
        return $p;
    }

    public function test_a_login_waits_once_for_the_owner_then_comes_and_goes_until_stopped(): void
    {
        $this->on(); $p = $this->ownerOnWhatsApp(); $va = $this->makeUser('VA');
        $this->assertFalse(LoginApproval::needed($this->owner), 'never the Owner');
        $this->post('/login', ['login' => $va->login_id, 'password' => 'secret-password'])->assertRedirect('/login/wait');
        $this->assertFalse(Auth::check());
        $req = DB::table('sys_login_requests')->where('user_id', $va->id)->first(); $this->assertSame('PENDING', $req->status);
        // the Owner is told: WhatsApp with buttons (he wrote in the last 24 h) and the bell
        $wa = DB::table('tm_messages')->where('user_id', $this->owner->id)->where('rule_code', 'LOGIN_APPROVAL')->first();
        $this->assertSame(['WHATSAPP', 'SENT'], [$wa->channel, $wa->status]); $this->assertStringContainsString("YES $req->code", $wa->text);
        $this->assertSame(1, DB::table('tm_notifications')->where('user_id', $this->owner->id)->where('type', 'ACCESS')->count());
        // pressing again: the same request, not a second message
        $this->post('/login', ['login' => $va->login_id, 'password' => 'secret-password'])->assertRedirect('/login/wait');
        $this->assertSame(1, DB::table('sys_login_requests')->where('user_id', $va->id)->count()); $this->assertSame(2, (int) DB::table('sys_login_requests')->where('id', $req->id)->value('tries'));
        $this->getJson('/login/wait/state')->assertJson(['status' => 'PENDING']);
        // the Owner answers on WhatsApp
        $this->assertStringContainsString('is let in', (string) LoginApproval::whatsapp($this->owner->fresh(), [], "YES $req->code"));
        $this->getJson('/login/wait/state')->assertJson(['status' => 'APPROVED', 'go' => '/']);
        $this->assertSame($va->id, Auth::id());
        $this->assertStringContainsString('already approved', (string) LoginApproval::whatsapp($this->owner->fresh(), [], "NO $req->code"), 'a second answer changes nothing');
        // approved once: the next sign-in goes straight in
        Auth::logout(); $this->post('/login', ['login' => $va->login_id, 'password' => 'secret-password'])->assertRedirect('/');
        // Stop (WhatsApp "STOP <login>"): out at once, approval needed again
        $this->assertStringContainsString('is stopped', (string) LoginApproval::whatsapp($this->owner->fresh(), [], 'STOP ' . $va->login_id));
        $this->actingAs($va->fresh())->getJson('/api/boot')->assertStatus(401);
        $this->assertTrue(LoginApproval::needed($va->fresh()));
    }

    public function test_a_request_runs_out_after_48_hours_and_only_the_owner_decides(): void
    {
        $this->on(); $va = $this->makeUser('VA'); $partner = $this->makeUser('PARTNER'); DB::table('t_users')->where('id', $partner->id)->update(['access_approved_at' => now()]); $partner = $partner->fresh();
        $this->post('/login', ['login' => $va->login_id, 'password' => 'secret-password'])->assertRedirect('/login/wait');
        $id = (int) DB::table('sys_login_requests')->where('user_id', $va->id)->value('id');
        $this->actingAs($partner)->postJson("/api/login-approvals/$id/approve")->assertForbidden();
        $this->travel(49)->hours();
        $r = $this->actingAs($this->owner)->postJson("/api/login-approvals/$id/approve")->assertOk()->json();
        $this->assertFalse($r['ok']); $this->assertStringContainsString('ran out', $r['message']);
        $this->assertTrue(LoginApproval::needed($va->fresh()));
        $this->assertSame(0, LoginApproval::sweep()['reminded']);
        $d = $this->getJson('/api/login-approvals')->assertOk()->json();
        $this->assertSame('EXPIRED', collect($d['requests'])->firstWhere('id', $id)['status']);
        $this->assertSame('OWNER', collect($d['logins'])->firstWhere('id', $this->owner->id)['state']);
        $js = (string) file_get_contents(public_path('app/app.js'));
        foreach (['async function pageLoginApprovals(', 'async function laMarkUsers(', "'users/' + id + '/stop-access'"] as $x) $this->assertStringContainsString($x, $js);
    }

    public function test_an_approved_login_on_a_new_device_asks_again_and_he_is_told(): void
    {
        $this->on(); $this->ownerOnWhatsApp(); $va = $this->makeUser('VA');
        DB::table('t_users')->where('id', $va->id)->update(['login_id' => 'pat' . uniqid() . '@example.test', 'access_approved_at' => now()]); $va = $va->fresh();
        $win = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120'; $phone = 'Mozilla/5.0 (iPhone) Safari/604';
        DB::table('sys_user_sessions')->insert(['user_id' => $va->id, 'fk_id_ent' => 1, 'session_hash' => str_repeat('b', 64), 'ip' => '127.0.0.1', 'device_label' => 'Windows · Chrome', 'started_at' => now(), 'last_seen_at' => now(), 'ended_at' => now()]);
        // his known computer on his known network: straight in
        $this->withHeader('User-Agent', $win)->post('/login', ['login' => $va->login_id, 'password' => 'secret-password'])->assertRedirect('/');
        $this->assertSame($va->id, Auth::id()); Auth::logout(); $this->flushSession();
        // a phone he never used: waits for the Owner, and he is told on his own e-mail (once, not on every try)
        $this->withHeader('User-Agent', $phone)->post('/login', ['login' => $va->login_id, 'password' => 'secret-password'])->assertRedirect('/login/wait');
        $this->assertFalse(Auth::check());
        $this->withHeader('User-Agent', $phone)->post('/login', ['login' => $va->login_id, 'password' => 'secret-password'])->assertRedirect('/login/wait');
        $told = DB::table('tm_messages')->where('channel', 'EMAIL')->where('to_address', $va->login_id)->where('subject', 'A new device asked to sign in')->get();
        $this->assertCount(1, $told); $this->assertStringContainsString('iPhone · Safari', $told[0]->text);
        $this->assertSame('PENDING', DB::table('sys_login_requests')->where('user_id', $va->id)->value('status'));
        // the setting off: approved once is enough again
        Settings::set('LOGIN_APPROVAL_NEW_DEVICE', 'OFF', 0); Settings::flush(); $this->flushSession();
        $this->assertFalse(LoginApproval::newDevice($va, request()));
    }
}
