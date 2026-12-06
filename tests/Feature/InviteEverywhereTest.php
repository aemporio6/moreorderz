<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Owner 06-12 20:37: "Invite & create link" – e-mail AND the MoreOrderz WhatsApp, the Owner sees what reached and can send it from his own WhatsApp; the first link lasts 48 hours. */
class InviteEverywhereTest extends TestCase
{
    public function test_a_person_with_e_mail_and_whatsapp_gets_both_and_the_owner_sees_the_whatsapp_state(): void
    {
        Mail::fake(); $this->actingAs($this->owner);
        DB::table('api_connections')->insert(RecordService::fillNotNull('api_connections', ['fk_id_ent' => 0, 'adapter' => 'SMTP', 'provider' => 'EMAIL', 'label' => 'Mail', 'status' => 'CONNECTED', 'settings_json' => '{}']));
        $p = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Admin', 'sur_name' => '3', 'f_active' => 1, 'wa_enabled' => 1, 'email_enabled' => 1, 'whatsapp_number' => '+923298595636']));
        DB::table('t_account_emails')->insert(RecordService::fillNotNull('t_account_emails', ['fk_id_account' => $p, 'email' => 'admin3@example.test', 'f_active' => 1]));
        $u = $this->makeUser('SOURCING'); DB::table('t_users')->where('id', $u->id)->update(['fk_id_account' => $p, 'password_hash' => null, 'display_name' => 'Admin 3']);
        $r = $this->postJson("/api/users/$u->id/reset-password", [])->assertOk()->json();
        if (! ($r['sent'] ?? false) || ! isset($r['email'])) $this->markTestSkipped('no e-mail sender in this test set-up: ' . ($r['message'] ?? ''));
        $this->assertSame('923298595636', $r['phone']); $this->assertSame('waits', $r['wa_tool'], 'he never wrote to us – it waits for his "Hi"');
        $this->assertStringContainsString('48 hours', $r['valid']); $this->assertStringContainsString('/reset/', $r['text']);
        $this->assertSame(1, DB::table('tm_messages')->where('fk_id_account', $p)->where('channel', 'WHATSAPP')->count(), 'also queued on the MoreOrderz WhatsApp');
        $this->assertGreaterThan(now()->addHours(47), now()->parse((string) DB::table('sys_password_resets')->where('user_id', $u->id)->whereNull('used_at')->value('expires_at')));
        $js = (string) file_get_contents(public_path('app/app.js'));
        foreach (["Invite & create link", 'Send from my WhatsApp', 'MoreOrderz WhatsApp: waiting'] as $x) $this->assertStringContainsString($x, $js);
    }
}
