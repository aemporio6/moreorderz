<?php

namespace Tests\Feature;

use App\Services\AlertRules;
use App\Services\Devices;
use App\Services\Notify;
use App\Services\OneMail;
use App\Services\Settings;
use App\Services\WebPush;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 24-12 18:17: only what needs him pops up; the rest is one line a day; the tool's own e-mails are one a day; the phone agent shows it on top. */
class CalmBellTest extends TestCase
{
    private function task(array $x = []): int
    {
        return (int) DB::table('tasks')->insertGetId($x + ['fk_id_ent' => 1, 'title' => 'Count shelf A', 'category_id' => 1, 'owner_user_id' => $this->owner->id, 'priority' => 'NORMAL', 'status' => 'TODO', 'source' => 'RULE', 'created_at' => now(), 'due_at' => now()->subDays(3)->toDateString(), 'last_update_at' => now()]);
    }
    private function bell() { return DB::table('tm_notifications')->where('user_id', $this->owner->id); }

    public function test_late_tasks_are_one_line_a_day_and_do_not_pop_up(): void
    {
        $v = ['first_name' => 'A', 'task_ref' => 'T-1', 'title' => 'x', 'days_late' => 3, 'owner_name' => 'A', 'link' => 'l'];
        foreach ([1, 2, 3] as $i) { $t = $this->task(['title' => "Task $i"]); AlertRules::send('N5', $this->owner->id, $v, $t, "N5:$t:20261224"); }
        $this->assertSame(1, $this->bell()->count());
        $r = $this->bell()->first(); $this->assertSame(['3 tasks are late', 'DAY', 3], [$r->text, $r->level, (int) $r->n]);
        $this->assertSame(3, DB::table('tm_messages')->where('rule_code', 'N5')->where('channel', 'INAPP')->count(), 'the log keeps each one');
        // tomorrow: a new line, yesterday's is read – never two unread lines of one kind
        $this->travel(1)->days(); $t = $this->task(); AlertRules::send('N5', $this->owner->id, $v, $t, "N5:$t:20261225");
        $this->assertSame(1, $this->bell()->whereNull('read_at')->count()); $this->assertSame(2, $this->bell()->count());
        // the same words about nothing new are not said again
        Notify::push($this->owner->id, 'ACCESS', 'Admin 3 holds both sides', '#/risk-activity', null, true, 'DAY'); Notify::push($this->owner->id, 'ACCESS', 'Admin 3 holds both sides', '#/risk-activity', null, true, 'DAY');
        $this->assertSame(1, $this->bell()->where('text', 'Admin 3 holds both sides')->count());
    }

    public function test_what_a_person_gave_or_an_urgent_task_pops_up(): void
    {
        $va = $this->makeUser('VA');
        $this->assertTrue(AlertRules::pops('N1', null, $this->task(['source' => 'MANUAL', 'assigned_by_user_id' => $va->id])));
        $this->assertTrue(AlertRules::pops('N1', null, $this->task(['priority' => 'URGENT'])));
        $this->assertFalse(AlertRules::pops('N1', null, $this->task())); $this->assertFalse(AlertRules::pops('N5', null, $this->task()));
        $this->assertTrue(AlertRules::pops('N13', null, null)); $this->assertFalse(AlertRules::pops('N13', 'tm_team_digest', null));
    }

    public function test_the_phone_agent_gets_each_message_once_with_its_buttons(): void
    {
        $key = Devices::here($this->owner, 1, 'APP', 'My phone', 'Android', '127.0.0.1')['token']; $h = ['Authorization' => 'Bearer ' . $key];
        $h2 = ['Authorization' => 'Device ' . $key];
        $va = $this->makeUser('VA');
        $req = (int) DB::table('sys_login_requests')->insertGetId(['fk_id_ent' => 1, 'user_id' => $va->id, 'code' => '5511', 'token_hash' => hash('sha256', 'y'), 'status' => 'PENDING', 'tries' => 1, 'created_at' => now(), 'expires_at' => now()->addDay()]);
        Notify::push($this->owner->id, 'ACCESS', 'VA asks to sign in – approve or refuse', '#/login-approvals?r=' . $req); Notify::push($this->owner->id, 'TASK', 'can wait', '#/tasks', null, true, 'DAY');
        $this->getJson('/api/device/now')->assertStatus(401);
        $j = $this->withHeaders($h2)->getJson('/api/device/now')->assertOk()->json();
        $this->assertSame(['VA asks to sign in – approve or refuse'], array_column($j['items'], 'text')); $this->assertCount(2, $j['items'][0]['actions']);
        $this->assertSame([], $this->withHeaders($h2)->getJson('/api/device/now')->json('items'), 'once only');
        // shown by the agent → no push; a new one waits 3 minutes for the agent, then the push takes it
        DB::table('push_subscriptions')->insert(['user_id' => $this->owner->id, 'endpoint' => 'https://p.test/1', 'endpoint_hash' => 'h', 'p256dh' => 'x', 'auth' => 'y', 'created_at' => now(), 'updated_at' => now()]);
        Notify::push($this->owner->id, 'APPROVAL', 'Payment to approve', '#/approvals');
        $push = fn () => (WebPush::run() ?? 0) >= 0 ? $this->bell()->where('text', 'Payment to approve')->value('pushed_at') : null;
        $this->assertNull($push()); $this->travel(4)->minutes(); $this->assertNotNull($push());
    }

    public function test_the_tools_e_mails_are_one_a_day_and_a_sign_in_link_is_never_held(): void
    {
        DB::table('sys_settings')->where('setting_key', 'MAIL_ONE_A_DAY')->update(['setting_value' => '1']); Settings::flush();
        $put = fn (string $code, string $text, string $key) => DB::table('tm_messages')->insertGetId(['user_id' => $this->owner->id, 'fk_id_ent' => 1, 'rule_code' => $code, 'channel' => 'EMAIL', 'direction' => 'OUT', 'to_address' => 'o@example.test', 'subject' => 's', 'text' => $text, 'event_key' => $key, 'status' => 'QUEUED', 'retry_count' => 0, 'created_at' => now()]);
        $a = $put('N13', "Good morning\nLATE (2)", 'a'); $b = $put('N7', 'Hi A, T-1: x is done. https://x.test/1', 'b'); $c = $put('PASSWORD_RESET', 'link', 'c');
        $tz = new \DateTimeZone('Europe/London'); $early = new \DateTimeImmutable('today 07:00', $tz); $ok = new \DateTimeImmutable('today 08:30', $tz);
        $this->assertSame(0, OneMail::gather($early)); $this->assertNotNull(DB::table('tm_messages')->where('id', $a)->value('send_after')); $this->assertNull(DB::table('tm_messages')->where('id', $c)->value('send_after'));
        $this->assertSame(1, OneMail::gather($ok));
        $m = DB::table('tm_messages')->where('rule_code', 'DAY_MAIL')->first(); $this->assertStringContainsString('LATE (2)', $m->text); $this->assertStringContainsString('- T-1: x is done.', $m->text);
        $this->assertSame(['IGNORED', 'IGNORED', 'QUEUED'], [DB::table('tm_messages')->where('id', $a)->value('status'), DB::table('tm_messages')->where('id', $b)->value('status'), DB::table('tm_messages')->where('id', $c)->value('status')]);
        $d = $put('N5', '3 tasks are late', 'd'); $this->assertSame(0, OneMail::gather($ok->modify('+1 hour')), 'today went already');
        $this->assertSame(1, OneMail::gather($ok->modify('+1 day')));
    }

    public function test_a_paper_from_the_phones_list_waits_and_the_phone_is_told_only_of_a_ready_file(): void
    {
        $key = Devices::here($this->owner, 1, 'APP', 'My phone', 'Android', '127.0.0.1')['token'];
        $f = \Illuminate\Http\UploadedFile::fake()->createWithContent('invoice 7.csv', "item,qty\nBowl,3\n");
        $j = $this->withHeaders(['Authorization' => 'Device ' . $key])->post('/api/device/capture', ['list' => '1', 'files' => [$f]])->assertOk()->json();
        $r = DB::table('mo_intake')->where('id', $j['items'][0]['id'])->first(); $this->assertSame(['PHONE_LIST', 'NEW'], [$r->source, $r->status]);
        /* owner 25-12: sent by mistake – taken back while it waits; sent again it waits again; once placed it stays */
        $id = (int) $r->id; $back = fn () => $this->withHeaders(['Authorization' => 'Device ' . $key])->postJson("/api/device/capture/$id/back"); $st = fn () => DB::table('mo_intake')->where('id', $id)->value('status');
        $back()->assertOk(); $this->assertSame('SKIPPED', $st()); $back()->assertOk();
        $j2 = $this->withHeaders(['Authorization' => 'Device ' . $key])->post('/api/device/capture', ['list' => '1', 'files' => [\Illuminate\Http\UploadedFile::fake()->createWithContent('invoice 7.csv', "item,qty\nBowl,3\n")]])->assertOk()->json();
        $this->assertSame([$id, 'SKIPPED', 'NEW'], [$j2['items'][0]['id'], $j2['items'][0]['was'], $st()], 'the same paper, no second copy, and the phone knows it was its own taken-back one');
        DB::table('mo_intake')->where('id', $id)->update(['status' => 'DONE']); $back()->assertStatus(422); $this->assertSame('DONE', $st());
        DB::table('mo_intake')->where('id', $id)->update(['status' => 'NEW', 'user_id' => $this->makeUser('VA')->id]); $back()->assertStatus(422); $this->assertSame('NEW', $st(), 'what somebody else brought in stays');
        $v = $this->getJson('/android-version')->assertOk()->json(); $this->assertSame(['code', 'name'], array_keys($v)); $this->assertGreaterThan(0, $v['code']);
    }
}
