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
}
