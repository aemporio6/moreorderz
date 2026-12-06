<?php

namespace Tests\Feature;

use App\Services\Google;
use App\Services\RecordService;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 06-12 14:25: every Google product joined with one sign-in, each where it is needed. */
class GoogleEverywhereTest extends TestCase
{
    public array $calls = [];

    private function fake(): void
    {
        $t = $this;
        Google::$adapter = new class($t) {
            public function __construct(private $t) {}
            public function upload($folder, $name, $bytes, $mime = 'text/csv', $as = null) { $this->t->calls[] = ['upload', $name, $mime, $as, $bytes]; return ['id' => 'f1', 'url' => 'https://docs.google.com/x/f1']; }
            public function calendarEvent($ev, $meet = false, $id = null) { $this->t->calls[] = ['event', $ev, $meet, $id]; return ['id' => 'ev1', 'url' => 'https://calendar.google.com/ev1', 'meet' => $meet ? 'https://meet.google.com/abc-defg-hij' : '']; }
            public function calendarDelete($id) { $this->t->calls[] = ['delete', $id]; }
            public function gmailSend($raw) { $this->t->calls[] = ['gmail', $raw]; return 'gm1'; }
        };
    }

    protected function tearDown(): void { Google::$adapter = null; parent::tearDown(); }

    public function test_without_a_sign_in_nothing_is_joined_and_the_page_says_the_next_step(): void
    {
        $this->actingAs($this->owner);
        $d = $this->getJson('/api/google')->assertOk()->json();
        $this->assertSame('client', $d['step']); $this->assertCount(6, $d['products']); $this->assertFalse(collect($d['products'])->contains('on', true));
        $this->assertStringEndsWith('/connect/google-drive/back', $d['redirect']);
        $this->postJson('/api/google/doc', ['title' => 'x', 'html' => '<p>x</p>'])->assertStatus(422)->assertJsonFragment(['message' => 'Google Docs is not joined yet – System › Google › Connect Google.']);
        $va = $this->makeUser('VA'); $this->actingAs($va)->getJson('/api/google')->assertForbidden();
        $this->assertStringContainsString('async function pageGoogle(', (string) file_get_contents(public_path('app/app.js')));
    }

    public function test_sheet_doc_meeting_calendar_and_gmail(): void
    {
        $this->fake(); $this->actingAs($this->owner);
        $this->assertSame('done', $this->getJson('/api/google')->json('step'));
        // a list → Google Sheet (converted by Drive)
        $r = $this->getJson('/api/export/t_account?format=GSHEET')->assertOk()->json();
        $this->assertSame('https://docs.google.com/x/f1', $r['url']); $this->assertSame('application/vnd.google-apps.spreadsheet', $this->calls[0][3]);
        // a record → Google Doc (only the safe tags stay)
        $this->postJson('/api/google/doc', ['title' => 'Person A', 'html' => '<h2>Details</h2><p><b>Name:</b> A</p><script>x()</script>'])->assertOk();
        $doc = end($this->calls); $this->assertSame('application/vnd.google-apps.document', $doc[3]); $this->assertStringNotContainsString('<script>', $doc[4]); $this->assertStringContainsString('<b>Name:</b>', $doc[4]);
        // a meeting with a person: Meet link, his e-mail invited, link on WhatsApp, kept in his story
        $p = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Meet', 'sur_name' => 'Me', 'f_active' => 1, 'wa_enabled' => 1, 'whatsapp_number' => '+923001234567']));
        DB::table('t_account_emails')->insert(RecordService::fillNotNull('t_account_emails', ['fk_id_account' => $p, 'email' => 'meet@example.test', 'f_active' => 1]));
        $m = $this->postJson("/api/people/$p/meeting", ['title' => 'Weekly', 'start' => '2026-12-08 10:00', 'minutes' => 45, 'whatsapp' => true])->assertOk()->json();
        $this->assertSame('https://meet.google.com/abc-defg-hij', $m['meet']); $this->assertSame(['meet@example.test'], $m['invited']); $this->assertTrue($m['whatsapp']);
        $ev = end($this->calls); $this->assertTrue($ev[2]); $this->assertSame('Weekly', $ev[1]['summary']);
        $this->assertSame(1, DB::table('comm_log')->where('party_id', $p)->where('channel', 'MEET')->count());
        $this->assertStringContainsString('meet.google.com', (string) DB::table('tm_messages')->where('fk_id_account', $p)->where('channel', 'WHATSAPP')->value('text'));
        // a task → Google Calendar, then updated (not doubled), then removed when cancelled with the choice on
        $task = (int) DB::table('tasks')->insertGetId(RecordService::fillNotNull('tasks', ['fk_id_ent' => 1, 'title' => 'Call supplier', 'owner_user_id' => $this->owner->id, 'status' => 'TODO', 'source' => 'MANUAL', 'priority' => 'NORMAL', 'evidence_required' => 0, 'due_at' => '2026-12-09 00:00:00', 'created_at' => now()]));
        $this->postJson("/api/tasks/$task/google-calendar")->assertOk()->assertJsonFragment(['updated' => false]);
        $this->assertSame(['date' => '2026-12-09'], end($this->calls)[1]['start']);
        $this->postJson("/api/tasks/$task/google-calendar")->assertOk()->assertJsonFragment(['updated' => true]); $this->assertSame('ev1', end($this->calls)[3]);
        DB::table('tasks')->where('id', $task)->update(['status' => 'CANCELLED']);
        Settings::set('GOOGLE_TASKS_CALENDAR', 'ON', 1); Settings::flush();
        $this->assertSame(1, Google::syncTasks(1)['removed']); $this->assertNull(DB::table('tasks')->where('id', $task)->value('google_event_id'));
        // e-mails from Gmail when chosen
        Settings::set('EMAIL_VIA', 'GMAIL', 1); Settings::flush();
        $id = DB::table('tm_messages')->insertGetId(['fk_id_ent' => 1, 'channel' => 'EMAIL', 'direction' => 'OUT', 'to_address' => 'x@example.test', 'subject' => 'Hello', 'text' => 'Body', 'status' => 'QUEUED', 'event_key' => 'gm-1', 'created_at' => now(), 'retry_count' => 0]);
        \App\Services\TmQueue::dispatch(50);
        $this->assertSame(['SENT', 'gm1'], [DB::table('tm_messages')->where('id', $id)->value('status'), DB::table('tm_messages')->where('id', $id)->value('provider_id')]);
        $this->assertStringContainsString('To: x@example.test', end($this->calls)[1]);
        // a VA never uses them
        $va = $this->makeUser('VA'); $this->actingAs($va)->postJson('/api/google/doc', ['title' => 'x', 'html' => 'x'])->assertForbidden();
    }
}
