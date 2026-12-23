<?php

namespace Tests\Feature;

use App\Services\MessageLog;
use App\Services\RecordService;
use App\Services\Settings;
use App\Services\TmQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Owner 06-12 02:31: WhatsApp only inside the team and only free unless he says otherwise; the message log in the standard shape. */
class MessageLogFullTest extends TestCase
{
    private function member(string $role = 'VA'): object
    {
        $u = $this->makeUser($role);
        $a = DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'account_code' => 'ML' . random_int(10000, 99999), 'first_name' => 'Team', 'f_active' => 1, 'wa_enabled' => 1, 'email_enabled' => 1, 'whatsapp_number' => '+92300' . random_int(1000000, 9999999)]));
        DB::table('t_account_emails')->insert(RecordService::fillNotNull('t_account_emails', ['fk_id_account' => $a, 'email' => "team$a@example.test", 'f_active' => 1]));
        DB::table('t_users')->where('id', $u->id)->update(['fk_id_account' => $a]); $u->fk_id_account = $a;
        return $u;
    }

    private function logProvider(): void
    {
        DB::table('api_connections')->whereIn('adapter', ['WHATSAPP_CLOUD', 'WHATSAPP_360', 'WHATSAPP_LOG'])->update(['status' => 'OFF']);
        DB::table('api_connections')->insert(RecordService::fillNotNull('api_connections', ['fk_id_ent' => 1, 'adapter' => 'WHATSAPP_LOG', 'provider' => 'WHATSAPP', 'label' => 'MoreOrderz UK', 'status' => 'CONNECTED', 'settings_json' => '{}']));
    }

    private function wrote(int $acc, \DateTimeImmutable $at): void
    {
        DB::table('wa_inbound')->insert(RecordService::fillNotNull('wa_inbound', ['fk_id_ent' => 1, 'provider_msg_id' => 'in-' . uniqid(), 'phone' => '', 'fk_id_account' => $acc, 'body' => 'hi', 'status' => 'NEW', 'received_at' => $at->format('Y-m-d H:i:s')]));
    }

    public function test_only_free_by_default_a_message_waits_until_he_writes_then_goes_free(): void
    {
        Mail::fake(); $this->logProvider(); $u = $this->member(); $now = new \DateTimeImmutable();
        $this->assertSame('OFF', \App\Services\Choices::get('WA_PAID_MESSAGES', 1), 'nothing is ever charged unless the Owner says so');
        $id = \App\Services\Connect\Messenger::queueText(1, (int) $u->fk_id_account, '+923001112223', 'Your task T-0001 is due today');
        TmQueue::dispatch(50, $now);
        $m = DB::table('tm_messages')->where('id', $id)->first();
        $this->assertSame(['QUEUED', 1], [$m->status, (int) $m->held], 'outside his 24 hours: held, not charged');
        $this->assertSame(TmQueue::HOLD_NOTE, $m->note);
        $this->assertSame(1, DB::table('tm_messages')->where('rule_code', 'WA_SAY_HI')->where('fk_id_account', $u->fk_id_account)->count(), 'he is asked by e-mail to send "hi"');
        TmQueue::dispatch(50, $now); $this->assertSame(1, DB::table('tm_messages')->where('rule_code', 'WA_SAY_HI')->where('fk_id_account', $u->fk_id_account)->count(), 'once a day');
        // he writes: everything held goes now, free
        $this->wrote((int) $u->fk_id_account, $now); $this->assertSame(1, TmQueue::release((int) $u->fk_id_account));
        TmQueue::dispatch(50, $now);
        $m = DB::table('tm_messages')->where('id', $id)->first();
        $this->assertSame(['SENT', 0, 0], [$m->status, (int) $m->billable, (int) $m->held]);
        $this->assertSame('WhatsApp · MoreOrderz UK', $m->from_address);
        $this->assertStringContainsString('went free', (string) $m->note);
    }

    public function test_an_old_message_is_never_sent_late_and_paid_needs_the_owners_choice(): void
    {
        Mail::fake(); $this->logProvider(); $u = $this->member(); $now = new \DateTimeImmutable();
        $id = \App\Services\Connect\Messenger::queueText(1, (int) $u->fk_id_account, '+923001112224', 'x');
        DB::table('tm_messages')->where('id', $id)->update(['created_at' => $now->modify('-8 days')->format('Y-m-d H:i:s')]);
        TmQueue::dispatch(50, $now);
        $this->assertSame('IGNORED', DB::table('tm_messages')->where('id', $id)->value('status'));      // owner 23-12
        $this->assertStringContainsString('never sent late', (string) DB::table('tm_messages')->where('id', $id)->value('note'));
        // the Owner allows paid with a cap: the cap counts this month's paid messages
        Settings::set('WA_PAID_MESSAGES', 'CAP_200', 1); Settings::flush();
        $this->assertTrue(TmQueue::paidAllowed(1, $now));
        DB::table('tm_messages')->insert(array_map(fn ($i) => ['fk_id_ent' => 1, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => 'x', 'text' => 'x', 'status' => 'SENT', 'event_key' => "cap$i", 'billable' => 1, 'sent_at' => $now->format('Y-m-d H:i:s'), 'created_at' => now(), 'retry_count' => 0], range(1, 200)));
        $this->assertFalse(TmQueue::paidAllowed(1, $now), 'the 201st waits for a free window');
        Settings::set('WA_PAID_MESSAGES', 'ON', 1); Settings::flush();
        $this->assertTrue(TmQueue::paidAllowed(1, $now));
    }

    public function test_the_log_line_has_from_to_times_late_and_cost_and_numbers_only_for_a_boss(): void
    {
        $this->actingAs($this->owner); $u = $this->member(); $t0 = new \DateTimeImmutable('-2 hours');
        $id = DB::table('tm_messages')->insertGetId(['fk_id_ent' => 1, 'fk_id_account' => $u->fk_id_account, 'user_id' => $u->id, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => '+923001112225', 'text' => 'Due today', 'status' => 'READ', 'event_key' => 'lg1',
            'from_address' => 'WhatsApp · MoreOrderz UK', 'billable' => 0, 'created_at' => $t0->format('Y-m-d H:i:s'), 'sent_at' => $t0->modify('+40 minutes')->format('Y-m-d H:i:s'), 'delivered_at' => $t0->modify('+41 minutes')->format('Y-m-d H:i:s'), 'read_at' => $t0->modify('+50 minutes')->format('Y-m-d H:i:s'), 'retry_count' => 0]);
        DB::table('tm_messages')->insert(['fk_id_ent' => 1, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => '+44700', 'text' => 'promo', 'status' => 'DELIVERED', 'event_key' => 'lg2', 'billable' => 1, 'price_category' => 'marketing', 'created_at' => now(), 'sent_at' => now(), 'retry_count' => 0]);
        $rows = collect($this->getJson('/api/messages/log')->assertOk()->json('rows'))->keyBy('id');
        $r = $rows[$id];
        $this->assertSame(['WhatsApp · MoreOrderz UK', '+923001112225', 'Free', 'sent 40 min late'], [$r['from'], $r['to'], $r['cost'], $r['late']]);
        $this->assertNotNull($r['delivered_at']); $this->assertNotNull($r['read_at']);
        $this->assertSame('Paid · marketing', collect($rows)->firstWhere('text', 'promo')['cost']);
        $csv = (string) $this->get('/api/messages/log.csv')->assertOk()->getContent();
        $this->assertStringContainsString('From,To,Person,Subject,Text,Task,Status,Queued,Sent,Delivered,Read,Late,Cost', $csv);
        // a person who only sees a task never sees full numbers
        $va = $this->makeUser('VA'); $masked = MessageLog::rows($va, ['person' => $u->id], 10, 1)['rows'];
        $this->assertSame('…2225', collect($masked)->firstWhere('id', $id)['to']);
        $js = (string) file_get_contents(public_path('app/app.js'));
        foreach (['const mlTicks = m =>', "msgLog($('#msLog'), 'messages/log', true)", 'data-mlt=', 'ml-steps'] as $x) $this->assertStringContainsString($x, $js, 'one log, ticks, filter tiles, the story of a message');
        $this->assertStringNotContainsString('<h3>WhatsApp sent</h3>', $js, 'the three old tables are gone');
        $s = $this->getJson('/api/messages/log')->json('summary'); foreach (['sent', 'delivered', 'read', 'received', 'waiting', 'held', 'failed', 'paid_month', 'paid_rule'] as $k) $this->assertArrayHasKey($k, $s);
        $this->assertSame([$id], collect($this->getJson('/api/messages/log?q=Due+today')->json('rows'))->pluck('id')->all(), 'search finds by text');
    }

    public function test_meta_tells_whether_a_message_was_charged_and_a_reply_releases_what_waited(): void
    {
        $this->actingAs($this->owner);
        \App\Services\Connect\Connections::save(['adapter' => 'WHATSAPP_CLOUD', 'secrets' => ['phone_number_id' => '1056', 'access_token' => 't', 'app_secret' => 'appsec2', 'verify_token' => 'v']]);
        $u = $this->member(); $phone = preg_replace('/\D/', '', (string) DB::table('t_account')->where('id', $u->fk_id_account)->value('whatsapp_number'));
        $out = DB::table('tm_messages')->insertGetId(['fk_id_ent' => 1, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => $phone, 'text' => 'x', 'status' => 'SENT', 'provider_id' => 'wamid.P1', 'event_key' => 'pr1', 'created_at' => now(), 'retry_count' => 0]);
        $held = DB::table('tm_messages')->insertGetId(['fk_id_ent' => 1, 'fk_id_account' => $u->fk_id_account, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => $phone, 'text' => 'y', 'status' => 'QUEUED', 'held' => 1, 'send_after' => now()->addDay(), 'event_key' => 'pr2', 'created_at' => now(), 'retry_count' => 0]);
        $body = json_encode(['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.P1', 'status' => 'delivered', 'pricing' => ['billable' => true, 'category' => 'utility']]],
            'messages' => [['from' => $phone, 'id' => 'wamid.IN9', 'type' => 'text', 'text' => ['body' => 'hi']]]]]]]]]);
        $this->call('POST', '/wa/inbound', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'appsec2')], $body)->assertOk();
        $m = DB::table('tm_messages')->where('id', $out)->first();
        $this->assertSame([1, 'utility', 'DELIVERED'], [(int) $m->billable, $m->price_category, $m->status]);
        $this->assertNull(DB::table('tm_messages')->where('id', $held)->value('send_after'), 'his "hi" lets what waited go now');
    }
}
