<?php

namespace Tests\Feature;

use App\Services\Connect\Connections;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 12-12 03:57 / 03:58: a greeting gets one friendly answer a day; the Owners see who wrote to the tool; an Owner's answer goes to that person from the tool. */
class WaRelayTest extends TestCase
{
    private int $n = 0;
    private function f(string $t, array $d): int { return DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function send(string $from, array $msg): void
    {
        $body = json_encode(['entry' => [['changes' => [['value' => ['messages' => [$msg + ['from' => $from, 'id' => 'wamid.R' . (++$this->n)]]]]]]]]);
        $this->call('POST', '/wa/inbound', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'appsec')], $body)->assertOk();
    }
    private function out(string $to): array { return DB::table('tm_messages')->where('channel', 'WHATSAPP')->whereRaw("REGEXP_REPLACE(to_address, '[^0-9]', '') = ?", [$to])->orderBy('id')->pluck('text')->all(); }
    private function person(string $role, string $first, string $phone, ?\App\Models\User $u = null): \App\Models\User
    {
        $acc = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => 'R' . random_int(1000, 9999), 'first_name' => $first, 'sur_name' => 'Test', 'f_active' => 1, 'whatsapp_number' => $phone]);
        $u ??= $this->makeUser($role); DB::table('t_users')->where('id', $u->id)->update(['fk_id_account' => $acc]); return $u->fresh();
    }

    public function test_greeting_relay_and_answer_from_the_tool(): void
    {
        $this->actingAs($this->owner);
        Connections::save(['adapter' => 'WHATSAPP_CLOUD', 'secrets' => ['phone_number_id' => '1055', 'access_token' => 'tok', 'app_secret' => 'appsec', 'verify_token' => 'vt']]);
        $this->person('OWNER', 'Boss', '+447700900001', $this->owner);
        $this->person('VA', 'Omer', '+447700900002');

        // a greeting: one friendly answer, not a second one the same day
        $this->send('447700900002', ['type' => 'text', 'text' => ['body' => 'Hi']]);
        $this->send('447700900002', ['type' => 'text', 'text' => ['body' => 'Salaam']]);
        $toOmer = $this->out('447700900002');
        $this->assertCount(1, $toOmer); $this->assertStringContainsString('Hi Omer', $toOmer[0]); $this->assertStringContainsString('linked with MoreOrderz', $toOmer[0]); $this->assertStringContainsString('within 24 hours', $toOmer[0]);

        // the Owner sees who wrote, with the words
        $toBoss = $this->out('447700900001');
        $this->assertCount(2, $toBoss); $this->assertStringContainsString('Omer Test (Va) · +447700900002', $toBoss[0]); $this->assertStringContainsString('“Hi”', $toBoss[0]); $this->assertStringContainsString('Reply to THIS message', $toBoss[0]);

        // the Owner answers that message (WhatsApp reply = context id) → it goes to Omer FROM the tool, the Owner is told
        $relay = DB::table('tm_messages')->whereRaw("REGEXP_REPLACE(to_address, '[^0-9]', '') = '447700900001'")->orderBy('id')->first();
        DB::table('tm_messages')->where('id', $relay->id)->update(['provider_id' => 'wamid.OUT1']);
        $this->send('447700900001', ['type' => 'text', 'text' => ['body' => 'Please send the invoice today'], 'context' => ['id' => 'wamid.OUT1']]);
        $this->assertSame('Please send the invoice today', last($this->out('447700900002')));
        $this->assertStringContainsString('✓ Sent to Omer from MoreOrderz.', last($this->out('447700900001')));
        $this->assertSame('RELAYED', DB::table('wa_inbound')->orderByDesc('id')->value('action'));
        $this->assertCount(3, $this->out('447700900001'), 'the Owner\'s own message is never relayed back to him');

        // "@Omer words" works without swiping
        $this->send('447700900001', ['type' => 'text', 'text' => ['body' => '@Omer and the packing list']]);
        $this->assertSame('and the packing list', last($this->out('447700900002')));

        // an unknown number: the plain answer, and the Owner is told
        $this->send('447700900999', ['type' => 'text', 'text' => ['body' => 'Hello']]);
        $this->assertStringContainsString('This is MoreOrderz', $this->out('447700900999')[0]);
        $this->assertStringContainsString('Unknown number · +447700900999', last($this->out('447700900001')));
        // WhatsApp's 24 hours are counted by the number: the unknown number just wrote, so the answer is free
        $this->assertTrue(\App\Services\TmQueue::inWindow(null, null, '447700900999'));
        $this->assertFalse(\App\Services\TmQueue::inWindow(null, null, '447700900555'));
    }

    public function test_one_tap_a_day_keeps_whatsapp_on_and_a_closed_owner_gets_the_relay_by_email(): void
    {
        $this->actingAs($this->owner);
        Connections::save(['adapter' => 'WHATSAPP_CLOUD', 'secrets' => ['phone_number_id' => '1055', 'access_token' => 'tok', 'app_secret' => 'appsec', 'verify_token' => 'vt']]);
        $boss = $this->person('OWNER', 'Boss', '+447700900011', $this->owner);
        $va = $this->person('VA', 'Omer', '+447700900012');
        $this->f('t_account_emails', ['fk_id_account' => $boss->fk_id_account, 'email' => 'boss@demo.test', 'f_active' => 1]);
        // Omer wrote 22 hours ago: his free 24 hours run out soon → ONE message with the button, not a second one
        $this->f('wa_inbound', ['fk_id_ent' => 1, 'provider_msg_id' => 'in-k1', 'phone' => '447700900012', 'fk_id_account' => $va->fk_id_account, 'body' => 'ok', 'status' => 'RECEIVED', 'received_at' => now()->subHours(22)]);
        $now = new \DateTimeImmutable(); $this->assertSame(0, \App\Services\TmQueue::keepOpen($now), 'off by default since every reply counts');
        \App\Services\Settings::set('WA_KEEP_OPEN', 'ON', null); \App\Services\Settings::flush();
        $this->assertSame(1, \App\Services\TmQueue::keepOpen($now)); $this->assertSame(0, \App\Services\TmQueue::keepOpen($now));
        $k = DB::table('tm_messages')->where('rule_code', 'WA_KEEP_OPEN')->first(); $this->assertSame('447700900012', $k->to_address); $this->assertStringContainsString('next 24 hours', $k->text);
        // somebody who wrote 3 hours ago is not asked yet
        $this->f('wa_inbound', ['fk_id_ent' => 1, 'provider_msg_id' => 'in-k2', 'phone' => '447700900011', 'fk_id_account' => $boss->fk_id_account, 'body' => 'x', 'status' => 'RECEIVED', 'received_at' => now()->subHours(30)]);
        $this->assertSame(0, \App\Services\TmQueue::keepOpen($now));
        // the tap: ✓ and the next 24 hours are open
        $this->send('447700900012', ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'KEEP', 'title' => '✅ Keep it on']]]);
        $this->assertSame('KEEP_OPEN', DB::table('wa_inbound')->orderByDesc('id')->value('action'));
        $this->assertStringContainsString('On for the next 24 hours', last($this->out('447700900012')));
        $this->assertTrue(\App\Services\TmQueue::inWindow((int) $va->fk_id_account, null, '447700900012'));
        // the Owner has not written for 30 hours: Omer's message reaches him by e-mail at once (the WhatsApp copy waits for his tap)
        $this->send('447700900012', ['type' => 'text', 'text' => ['body' => 'Invoice sent to the supplier']]);
        $mail = DB::table('tm_messages')->where('channel', 'EMAIL')->where('rule_code', 'WA_RELAY_MAIL')->first();
        $this->assertNotNull($mail); $this->assertSame('boss@demo.test', $mail->to_address); $this->assertStringContainsString('Invoice sent to the supplier', $mail->text);
    }

    public function test_meta_payment_block_keeps_the_message_waiting_not_lost(): void
    {
        $this->actingAs($this->owner);
        Connections::save(['adapter' => 'WHATSAPP_CLOUD', 'secrets' => ['phone_number_id' => '1055', 'access_token' => 'tok', 'app_secret' => 'appsec', 'verify_token' => 'vt']]);
        $va = $this->person('VA', 'Omer', '+447700900032');
        $this->f('wa_inbound', ['fk_id_ent' => 1, 'provider_msg_id' => 'in-p1', 'phone' => '447700900032', 'fk_id_account' => $va->fk_id_account, 'body' => 'Hi', 'status' => 'RECEIVED', 'received_at' => now()->subMinutes(5)]);
        $id = \App\Services\Connect\Messenger::queueText(1, (int) $va->fk_id_account, '447700900032', 'Your PO is ready');
        \Illuminate\Support\Facades\Http::fake(['graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['error' => ['message' => '(#131042) Business eligibility payment issue', 'code' => 131042]], 400)]);
        \App\Services\TmQueue::dispatch(50);
        $m = DB::table('tm_messages')->where('id', $id)->first();
        $this->assertSame(['QUEUED', 1], [$m->status, (int) $m->held], 'Meta blocks the account until a card is added – the message waits, it is not lost');
        $this->assertStringContainsString('payment method', (string) $m->note);
        $this->assertNotSame('', (string) \App\Services\Settings::get('WA_META_CARD_MISSING', 0, ''));
    }

    public function test_the_tool_stops_before_metas_free_thousand_so_the_card_is_never_charged(): void
    {
        $this->actingAs($this->owner);
        Connections::save(['adapter' => 'WHATSAPP_CLOUD', 'secrets' => ['phone_number_id' => '1055', 'access_token' => 'tok', 'app_secret' => 'appsec', 'verify_token' => 'vt']]);
        \App\Services\Settings::set('WA_FREE_MONTH_CAP', '2', null); \App\Services\Settings::flush();
        $va = $this->person('VA', 'Omer', '+447700900042');
        $this->f('t_account_emails', ['fk_id_account' => $va->fk_id_account, 'email' => 'omer@demo.test', 'f_active' => 1]);
        $this->f('wa_inbound', ['fk_id_ent' => 1, 'provider_msg_id' => 'in-c1', 'phone' => '447700900042', 'fk_id_account' => $va->fk_id_account, 'body' => 'Hi', 'status' => 'RECEIVED', 'received_at' => now()->subMinutes(5)]);
        foreach ([1, 2] as $k) DB::table('tm_messages')->insert(['fk_id_ent' => 1, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => '447700900099', 'text' => 'x', 'event_key' => 'cap' . $k, 'status' => 'READ', 'billable' => 0, 'sent_at' => now(), 'retry_count' => 0, 'created_at' => now()]);
        $this->assertSame(2, \App\Services\TmQueue::freeUsed());
        $id = \App\Services\Connect\Messenger::queueText(1, (int) $va->fk_id_account, '447700900042', 'Your PO is ready');
        \Illuminate\Support\Facades\Http::fake(['graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.C1']]], 200)]);
        \App\Services\TmQueue::dispatch(50);
        $m = DB::table('tm_messages')->where('id', $id)->first();
        $this->assertSame(['IGNORED', 0, null], [$m->status, (int) $m->held, $m->send_after], 'not kept for the 1st'); $this->assertStringContainsString('free WhatsApp messages are used', (string) $m->note);
        $this->assertSame('omer@demo.test', DB::table('tm_messages')->where('channel', 'EMAIL')->where('rule_code', 'WA_CAP_MAIL')->value('to_address'), 'the words still reach him – by e-mail');
        $s = \App\Services\MessageLog::summary(1); $this->assertSame([2, 2], [$s['free_month'], $s['free_cap']]);
    }

    public function test_routine_alerts_get_a_daily_share_the_important_ones_keep_whatsapp(): void
    {
        $this->actingAs($this->owner);
        Connections::save(['adapter' => 'WHATSAPP_CLOUD', 'secrets' => ['phone_number_id' => '1055', 'access_token' => 'tok', 'app_secret' => 'appsec', 'verify_token' => 'vt']]);
        $va = $this->person('VA', 'Omer', '+447700900052');
        $this->f('t_account_emails', ['fk_id_account' => $va->fk_id_account, 'email' => 'omer2@demo.test', 'f_active' => 1]);
        $this->f('wa_inbound', ['fk_id_ent' => 1, 'provider_msg_id' => 'in-d1', 'phone' => '447700900052', 'fk_id_account' => $va->fk_id_account, 'body' => 'Hi', 'status' => 'RECEIVED', 'received_at' => now()->subMinutes(5)]);
        for ($k = 0; $k < 40; $k++) DB::table('tm_messages')->insert(['fk_id_ent' => 1, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => '447700900099', 'text' => 'x', 'rule_code' => 'N5', 'event_key' => 'ds' . $k, 'status' => 'READ', 'billable' => 0, 'sent_at' => now(), 'retry_count' => 0, 'created_at' => now()]);
        $routine = DB::table('tm_messages')->insertGetId(['fk_id_ent' => 1, 'fk_id_account' => $va->fk_id_account, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => '447700900052', 'text' => 'T-1 is late', 'template_key' => 'N5', 'rule_code' => 'N5', 'event_key' => 'ds-r', 'status' => 'QUEUED', 'retry_count' => 0, 'created_at' => now()]);
        $relay = \App\Services\Connect\Messenger::queueText(1, (int) $va->fk_id_account, '447700900052', 'Answer from the Owner', 'wa_inbound', 1);
        \Illuminate\Support\Facades\Http::fake(['graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.D1']]], 200)]);
        \App\Services\TmQueue::dispatch(50);
        $this->assertSame('IGNORED', DB::table('tm_messages')->where('id', $routine)->value('status'), 'today\'s share for routine alerts is used – by e-mail');
        $this->assertSame('omer2@demo.test', DB::table('tm_messages')->where('rule_code', 'WA_CAP_MAIL')->value('to_address'));
        $this->assertSame('SENT', DB::table('tm_messages')->where('id', $relay)->value('status'), 'the Owner\'s answer keeps WhatsApp');
    }

    public function test_only_important_messages_go_on_whatsapp(): void
    {
        $this->actingAs($this->owner);
        DB::table('sys_settings')->updateOrInsert(['setting_key' => 'WA_ONLY_IMPORTANT', 'fk_id_ent' => 0], ['setting_value' => 'ON']); \App\Services\Settings::flush();
        Connections::save(['adapter' => 'WHATSAPP_CLOUD', 'secrets' => ['phone_number_id' => '1055', 'access_token' => 'tok', 'app_secret' => 'appsec', 'verify_token' => 'vt']]);
        $va = $this->person('VA', 'Omer', '+447700900062');
        $this->f('t_account_emails', ['fk_id_account' => $va->fk_id_account, 'email' => 'omer3@demo.test', 'f_active' => 1]);
        $this->f('wa_inbound', ['fk_id_ent' => 1, 'provider_msg_id' => 'in-i1', 'phone' => '447700900062', 'fk_id_account' => $va->fk_id_account, 'body' => 'Hi', 'status' => 'RECEIVED', 'received_at' => now()->subMinutes(5)]);
        $mk = fn ($code, $k) => DB::table('tm_messages')->insertGetId(['fk_id_ent' => 1, 'fk_id_account' => $va->fk_id_account, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => '447700900062', 'text' => $code . ' text', 'template_key' => $code, 'rule_code' => $code, 'event_key' => 'imp' . $k, 'status' => 'QUEUED', 'retry_count' => 0, 'created_at' => now()]);
        $late = $mk('N5', 1); $digest = $mk('N13', 2); $approve = $mk('N7', 3); $watch = $mk('OWNER_WATCH', 4); $login = $mk('LOGIN_APPROVAL', 5);
        \Illuminate\Support\Facades\Http::fake(['graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.I1']]], 200)]);
        \App\Services\TmQueue::dispatch(50);
        $st = fn ($id) => DB::table('tm_messages')->where('id', $id)->value('status');
        $this->assertSame(['IGNORED', 'IGNORED'], [$st($late), $st($digest)], 'routine alerts: bell + e-mail, never WhatsApp');
        $this->assertSame(['IGNORED', 'SENT', 'SENT'], [$st($approve), $st($watch), $st($login)], 'sign-in approvals and the danger-zone watch keep WhatsApp; task approvals not for now (owner 23-12)');
        $this->assertSame(3, DB::table('tm_messages')->where('channel', 'EMAIL')->where('rule_code', 'WA_CAP_MAIL')->count());
    }
}
