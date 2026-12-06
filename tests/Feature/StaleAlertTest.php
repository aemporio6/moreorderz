<?php

namespace Tests\Feature;

use App\Services\TmQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Owner 06-12: an automatic alert that waited too long is never sent late; a message typed by a person still goes. */
class StaleAlertTest extends TestCase
{
    public function test_an_old_automatic_alert_is_dropped_and_a_fresh_one_or_a_manual_one_is_not(): void
    {
        Mail::fake(); $now = new \DateTimeImmutable();
        $row = fn (string $key, ?string $rule, string $at) => DB::table('tm_messages')->insertGetId(['fk_id_ent' => 1, 'channel' => 'EMAIL', 'direction' => 'OUT', 'to_address' => 'a@example.test', 'text' => 'x', 'status' => 'QUEUED', 'event_key' => $key, 'rule_code' => $rule, 'created_at' => $at, 'retry_count' => 0]);
        $old = $row('st1', 'TASK_DUE', $now->modify('-30 hours')->format('Y-m-d H:i:s'));
        $fresh = $row('st2', 'TASK_DUE', $now->modify('-2 hours')->format('Y-m-d H:i:s'));
        $manual = $row('st3', 'FREE_TEXT', $now->modify('-30 hours')->format('Y-m-d H:i:s'));
        $r = TmQueue::dispatch(50, $now);
        $this->assertSame(1, $r['stale']);
        $this->assertSame('IGNORED', DB::table('tm_messages')->where('id', $old)->value('status'));
        $this->assertStringContainsString('never sent late', (string) DB::table('tm_messages')->where('id', $old)->value('note'));
        $this->assertNotSame('IGNORED', DB::table('tm_messages')->where('id', $fresh)->value('status'));
        $this->assertNotSame('IGNORED', DB::table('tm_messages')->where('id', $manual)->value('status'));
        \App\Services\Settings::set('STALE_ALERT_HOURS', '48', 1); \App\Services\Settings::flush();
        $this->assertSame(48, TmQueue::staleHours(1));
    }
}
