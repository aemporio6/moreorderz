<?php

namespace Tests\Feature;

use App\Services\Connect\Connections;
use App\Services\Connect\Messenger;
use App\Services\PasswordReset;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 05-12 14:53: "I gave him access and pressed send – the e-mail never came". No e-mail could leave the server, but the screen said "sent". */
class InvitationEmailTest extends TestCase
{
    private function person(): int
    {
        $f = fn ($t, $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $p = $f('t_account', ['fk_id_ent' => 1, 'first_name' => 'Zoni', 'sur_name' => 'One', 'f_active' => 1]);
        $f('t_account_emails', ['fk_id_account' => $p, 'email' => 'zoni.one@example.test', 'f_active' => 1]);
        return $p;
    }

    public function test_without_email_the_screen_says_so_and_the_owner_gets_the_link_to_send_himself(): void
    {
        $this->assertFalse(Messenger::emailReady(1), 'the test server has no e-mail (like live today)');
        $this->actingAs($this->owner); $p = $this->person();
        $r = $this->postJson("/api/people/$p/access", ['login_id' => 'zoni1', 'role_code' => 'VA'])->assertOk()->json();
        $this->assertStringContainsString('could NOT go out', $r['message']); $this->assertStringNotContainsString('was sent to', $r['message']);
        $this->assertMatchesRegularExpression('#/reset/[0-9a-f]{48}$#', $r['invite_link']); $this->assertSame(30, $r['minutes']);
        $this->assertNotNull(PasswordReset::valid(substr($r['invite_link'], -48)), 'the link works – once');
        $this->assertSame('QUEUED', DB::table('tm_messages')->where('rule_code', 'PASSWORD_RESET')->orderByDesc('id')->value('status'), 'the e-mail still waits and goes as soon as e-mail is set up');
        // a Manager pressing Reset gets no link – only the Owner
        $uid = (int) $r['user']['id']; $m = $this->makeUser('MANAGER');
        $x = $this->actingAs($m)->postJson("/api/users/$uid/reset-password");
        if ($x->status() === 200) { $this->assertArrayNotHasKey('invite_link', $x->json()); $this->assertStringContainsString('Ask the Owner to set up e-mail', $x->json('message')); }
    }

    public function test_the_owners_mail_account_on_the_screen_sends_and_a_late_link_is_never_sent(): void
    {
        $this->actingAs($this->owner); \App\Services\Context::set(1, $this->owner->id);
        Connections::save(['adapter' => 'SMTP', 'label' => 'Gmail', 'settings' => ['host' => 'smtp.gmail.com', 'port' => '587', 'encryption' => 'tls', 'username' => 'owner.test@example.test'], 'secrets' => ['password' => 'app-pass-for-test']]);
        $this->assertTrue(Messenger::emailReady(1));
        DB::table('api_connections')->where('adapter', 'SMTP')->update(['status' => 'CONNECTED']); $this->assertTrue(Messenger::emailReady(999), 'audit 10-12: the one connected mailbox sends for every company');
        $this->assertSame('smtp', config('mail.default')); $this->assertSame('smtp.gmail.com', config('mail.mailers.smtp.host')); $this->assertSame('owner.test@example.test', config('mail.from.address'));
        $this->assertStringNotContainsString('app-pass-for-test', (string) DB::table('api_connections')->where('adapter', 'SMTP')->value('token_ref'), 'the password only in the vault');
        \Illuminate\Support\Facades\Mail::fake();
        $p = $this->person(); $r = $this->postJson("/api/people/$p/access", ['login_id' => 'zoni2', 'role_code' => 'VA'])->assertOk()->json();
        $this->assertStringContainsString('by e-mail to z•••@example.test', $r['message']);
        // a password e-mail that waited longer than its link lives is never sent late
        $id = (int) DB::table('tm_messages')->insertGetId(['fk_id_ent' => 1, 'channel' => 'EMAIL', 'direction' => 'OUT', 'rule_code' => 'PASSWORD_RESET', 'to_address' => 'x@example.test', 'text' => 'old link', 'event_key' => 'old' . uniqid(), 'status' => 'QUEUED', 'created_at' => now()->subHour()]);
        \App\Services\TmQueue::dispatch(50);
        $this->assertSame('FAILED', DB::table('tm_messages')->where('id', $id)->value('status'));
        $this->assertStringContainsString('ran out', (string) DB::table('tm_messages')->where('id', $id)->value('error'));
        $this->assertSame('CONNECTED', collect(\App\Services\Connect\ConnectorsHub::list(1))->firstWhere('code', 'email')['state']);
    }

    /** owner 05-12 15:24: his page was open before the update – the old screen never showed the new window. Every answer now carries the version. */
    public function test_an_open_page_learns_of_an_update(): void
    {
        $this->actingAs($this->owner)->getJson('/api/boot')->assertOk()->assertHeader('X-App-V', \App\Http\Middleware\SlowLog::appV());      // the newest of the screen shell and its parts
        $this->get('/')->assertSee("window.MO_V = '" . \App\Http\Middleware\SlowLog::appV() . "'", false);
        $this->assertStringContainsString('function appUpdated()', (string) file_get_contents(public_path('app/app.js')));
    }
}
