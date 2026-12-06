<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 06-12 20:38: a small WhatsApp chat per person; free writing only inside the 24 hours after his last message. */
class WaChatWindowTest extends TestCase
{
    public function test_chat_shows_both_sides_and_keeps_the_24_hour_rule(): void
    {
        $this->actingAs($this->owner);
        DB::table('api_connections')->whereIn('adapter', ['WHATSAPP_CLOUD', 'WHATSAPP_360', 'WHATSAPP_LOG'])->update(['status' => 'OFF']);
        DB::table('api_connections')->insert(RecordService::fillNotNull('api_connections', ['fk_id_ent' => 1, 'adapter' => 'WHATSAPP_LOG', 'provider' => 'WHATSAPP', 'label' => 'MoreOrderz UK', 'status' => 'CONNECTED', 'settings_json' => '{}']));
        $p = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Chat', 'sur_name' => 'Mate', 'f_active' => 1, 'wa_enabled' => 1, 'whatsapp_number' => '+923001231231']));
        // never wrote: closed, sending refused
        $d = $this->getJson("/api/wa/chat/$p")->assertOk()->json(); $this->assertFalse($d['window']['open']); $this->assertStringContainsString('never written', $d['window']['text']);
        $this->postJson("/api/wa/chat/$p", ['text' => 'Hello'])->assertStatus(422);
        // he writes: open for 24 hours, the message shows, a pop-up item for the boss
        $in = DB::table('wa_inbound')->insertGetId(RecordService::fillNotNull('wa_inbound', ['fk_id_ent' => 1, 'provider_msg_id' => 'in-' . uniqid(), 'phone' => '923001231231', 'fk_id_account' => $p, 'body' => 'Salaam sir', 'status' => 'RECEIVED', 'received_at' => now()->subHour()]));
        $this->assertContains($p, array_column($this->getJson('/api/wa/chat-new?after=' . ($in - 1))->json('items'), 'account_id'));
        $r = $this->postJson("/api/wa/chat/$p", ['text' => 'Walaikum salaam'])->assertOk()->json();
        $this->assertTrue($r['ok']); $this->assertTrue($r['window']['open']); $this->assertGreaterThan(1300, $r['window']['minutes_left']);
        $this->assertSame(['in', 'out'], array_column($r['messages'], 'dir'));
        $this->assertSame('SENT', DB::table('tm_messages')->where('fk_id_account', $p)->where('channel', 'WHATSAPP')->value('status'));
        // the dashboard line: 2 messages → the words show; first / last time
        $sum = $this->getJson('/api/wa/conversations?hours=24')->assertOk()->json(); $row = collect($sum['rows'])->firstWhere('account_id', $p);
        $this->assertSame([2, 1, 1], [$row['count'], $row['in'], $row['out']]); $this->assertCount(2, $row['messages']);
        // closed window: ask him to chat (free) – the words carry the one-tap link to the MoreOrderz number
        \App\Services\Settings::set('WA_BUSINESS_NUMBER', '+44 7359 191335', 1); \App\Services\Settings::flush();
        $k = $this->postJson("/api/wa/chat/$p/knock")->assertOk()->json();
        $this->assertStringContainsString('https://wa.me/447359191335?text=Hi%20MoreOrderz', $k['text']); $this->assertSame('923001231231', $k['phone']);
        // 25 hours later: closed again
        $this->travel(25)->hours(); $this->assertFalse($this->getJson("/api/wa/chat/$p")->json('window.open'));
        $va = $this->makeUser('VA'); $this->actingAs($va)->getJson("/api/wa/chat/$p")->assertForbidden();
        $js = (string) file_get_contents(public_path('app/app.js')); foreach (['async function waChat(', 'async function wcWatch(', 'data-wachat='] as $x) $this->assertStringContainsString($x, $js);
    }
}
