<?php

namespace Tests\Feature;

use App\Services\AlertRules;
use App\Services\Settings;
use App\Services\TmQueue;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 19-12 20:57: WhatsApp is kept for the Owner's important messages, at most WA_DAILY_MAX a day; nobody else gets WhatsApp (a sign-in code still may); no "no number" rows. */
class WaOwnerOnlyTest extends TestCase
{
    public function test_whatsapp_only_for_the_owner_and_only_important_with_a_daily_ceiling(): void
    {
        foreach (['WA_OWNER_ONLY' => 'ON', 'WA_ONLY_IMPORTANT' => 'ON', 'WA_DAILY_MAX' => '2'] as $k => $v) DB::table('sys_settings')->updateOrInsert(['setting_key' => $k, 'fk_id_ent' => 0], ['setting_value' => $v]);
        Settings::flush();
        $va = $this->makeUser('VA'); $now = now();
        $m = fn (string $code, ?int $user) => (object) ['rule_code' => $code, 'template_key' => $code, 'user_id' => $user, 'link_table' => null];
        $this->assertStringContainsString('kept for the Owner', (string) TmQueue::waGate($m('LOGIN_APPROVAL', $va->id), null, $now));
        $this->assertNull(TmQueue::waGate($m('LOGIN_CODE', $va->id), null, $now), 'a sign-in code may go to anybody');
        $this->assertNull(TmQueue::waGate($m('LOGIN_APPROVAL', $this->owner->id), null, $now));
        $this->assertStringContainsString('only important', (string) TmQueue::waGate($m('N5', $this->owner->id), null, $now));
        // the daily ceiling (sign-in approvals not counted, never stopped)
        foreach ([1, 2] as $i) DB::table('tm_messages')->insert(['fk_id_ent' => 1, 'user_id' => $this->owner->id, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'rule_code' => 'OWNER_WATCH', 'text' => 'x', 'event_key' => 'c' . $i, 'status' => 'SENT', 'sent_at' => now(), 'created_at' => now()]);
        $this->assertStringContainsString("today's 2", (string) TmQueue::waGate($m('OWNER_WATCH', $this->owner->id), null, $now));
        $this->assertNull(TmQueue::waGate($m('LOGIN_APPROVAL', $this->owner->id), null, $now));
        // an alert to a VA makes no WhatsApp row (no more thousands of "no number" rows) – the bell has it
        $before = DB::table('tm_messages')->where('channel', 'WHATSAPP')->count();
        AlertRules::send('N1', $va->id, ['task' => 'x', 'title' => 'x', 'by' => 'x', 'due' => '', 'priority' => 'NORMAL', 'link' => ''], null, 'n1-test-' . uniqid());
        $this->assertSame($before, DB::table('tm_messages')->where('channel', 'WHATSAPP')->count());
    }

    public function test_old_whatsapp_never_comes_late_and_no_task_messages(): void
    {
        foreach (['WA_ONLY_IMPORTANT' => 'ON', 'WA_OWNER_ONLY' => 'ON', 'WA_DAILY_MAX' => '30'] as $k => $v) DB::table('sys_settings')->updateOrInsert(['setting_key' => $k, 'fk_id_ent' => 0], ['setting_value' => $v]);
        Settings::flush();
        $m = fn (string $code) => (object) ['rule_code' => $code, 'template_key' => $code, 'user_id' => $this->owner->id, 'link_table' => null];
        $this->assertNotNull(TmQueue::waGate($m('N7'), null, now())); $this->assertNull(TmQueue::waGate($m('LOGIN_APPROVAL'), null, now()));
        $row = fn (string $k, $at, array $x = []) => DB::table('tm_messages')->insertGetId($x + ['fk_id_ent' => 1, 'user_id' => $this->owner->id, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'rule_code' => 'N7', 'text' => 'x', 'event_key' => $k . uniqid(), 'status' => 'QUEUED', 'held' => 1, 'send_after' => now()->addDays(9), 'created_at' => $at]);
        $old = $row('o', now()->subDays(3)); $typed = $row('t', now()->subDays(3), ['rule_code' => null, 'template_key' => 'FREE_TEXT']); $new = $row('n', now()->subHour());
        TmQueue::dropOld(now());
        $st = fn ($id) => DB::table('tm_messages')->where('id', $id)->value('status');
        $this->assertSame(['IGNORED', 'IGNORED', 'QUEUED'], [$st($old), $st($typed), $st($new)]);
    }
}
