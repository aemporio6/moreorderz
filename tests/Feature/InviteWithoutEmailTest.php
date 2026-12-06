<?php

namespace Tests\Feature;

use App\Services\PasswordReset;
use App\Services\RecordService;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 06-12 14:06: one short professional English invitation; a person without e-mail gets it from the Owner's own WhatsApp, straight to his number. */
class InviteWithoutEmailTest extends TestCase
{
    public function test_a_new_login_without_email_gives_the_owner_the_message_with_the_persons_number(): void
    {
        $this->actingAs($this->owner); Settings::set('WA_BUSINESS_NUMBER', '+44 7000 000000', 1); Settings::flush();
        $p = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Nadia', 'sur_name' => 'Rafiq', 'f_active' => 1, 'whatsapp_number' => '+92 300 1234567']));
        $r = $this->postJson("/api/people/$p/access", ['login_id' => 'nadia', 'role_code' => 'VA'])->assertOk()->json();
        $this->assertSame('923001234567', $r['phone']); $this->assertSame('48 hours', $r['valid']);
        foreach (['Hello Nadia,', 'You have been invited to MoreOrderz', 'Login ID: nadia', 'valid for 48 hours', $r['invite_link'], 'save +44 7000 000000 and send it a short "Hi"', 'Kind regards,'] as $x) $this->assertStringContainsString($x, $r['text']);
        $this->assertStringNotContainsString('Assalam', $r['text']);
        $row = PasswordReset::valid(substr($r['invite_link'], -48)); $this->assertNotNull($row);
        $this->assertGreaterThan(now()->addHours(47), \Carbon\Carbon::parse($row->expires_at), 'long enough to be sent by WhatsApp');
        // a manager (not the real Owner) never receives a link
        $uid = (int) DB::table('t_users')->where('login_id', 'nadia')->value('id');
        $this->actingAs($this->makeUser('MANAGER'))->postJson("/api/users/$uid/reset-password")->assertStatus(422);
        $js = (string) file_get_contents(public_path('app/app.js'));
        $this->assertStringContainsString("'https://wa.me/' + (r.phone ?", $js);
    }

    public function test_a_first_login_with_email_gets_the_invitation_not_a_new_password_mail(): void
    {
        \Illuminate\Support\Facades\Mail::fake(); $this->actingAs($this->owner);
        $p = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Omar', 'f_active' => 1]));
        DB::table('t_account_emails')->insert(RecordService::fillNotNull('t_account_emails', ['fk_id_account' => $p, 'email' => 'omar@example.test', 'f_active' => 1]));
        $this->postJson("/api/people/$p/access", ['login_id' => 'omar1', 'role_code' => 'VA'])->assertOk();
        $mail = DB::table('tm_messages')->where('channel', 'EMAIL')->orderByDesc('id')->first();
        $this->assertSame('Your invitation to MoreOrderz', $mail->subject); $this->assertStringContainsString('You have been invited to MoreOrderz', $mail->text);
    }
}
