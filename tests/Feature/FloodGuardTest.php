<?php

namespace Tests\Feature;

use App\Services\TaskAlerts;
use App\Services\TmQueue;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 07-12 12:24: 400–500 approval messages came one by one – many of one kind to one person become ONE message; an Owner's own task asks nobody for approval. */
class FloodGuardTest extends TestCase
{
    public function test_many_waiting_messages_of_one_kind_become_one_and_the_rest_are_kept_as_joined(): void
    {
        $u = $this->makeUser('MANAGER');
        for ($i = 1; $i <= 12; $i++) DB::table('tm_messages')->insert(['user_id' => $u->id, 'rule_code' => 'N7', 'channel' => 'WHATSAPP', 'to_address' => '+447000000000', 'direction' => 'OUT', 'event_key' => "N7:$i:x|u{$u->id}",
            'text' => "Hi Test, T-$i: Item $i is done by Mo and waits for your approval. https://app.moreorderz.com/#/tasks", 'status' => 'QUEUED', 'created_at' => now(), 'held' => 0]);
        for ($i = 1; $i <= 5; $i++) DB::table('tm_messages')->insert(['user_id' => $u->id, 'rule_code' => 'N5', 'channel' => 'EMAIL', 'to_address' => 'a@b.c', 'direction' => 'OUT', 'event_key' => "N5:$i|u{$u->id}", 'text' => "late $i", 'status' => 'QUEUED', 'created_at' => now(), 'held' => 1, 'send_after' => now()->addHours(3)]);
        DB::table('tm_messages')->insert(['user_id' => $u->id, 'rule_code' => 'N1', 'channel' => 'WHATSAPP', 'to_address' => '+447000000000', 'direction' => 'OUT', 'event_key' => "N1:1|u{$u->id}", 'text' => 'one alone', 'status' => 'QUEUED', 'created_at' => now(), 'held' => 0]);
        $this->assertSame(2, TmQueue::collapse(now()->format('Y-m-d H:i:s')));
        $held = DB::table('tm_messages')->where('event_key', 'like', 'FLOOD:N5:%')->first(); $this->assertSame(1, (int) $held->held); $this->assertNotNull($held->send_after);      // waiting ones join too and keep waiting
        $this->assertSame(12, DB::table('tm_messages')->where('rule_code', 'N7')->where('status', 'IGNORED')->where('note', 'like', 'Joined into one%')->count());
        $one = DB::table('tm_messages')->where('event_key', 'like', 'FLOOD:N7:%')->first();
        $this->assertSame('QUEUED', $one->status); $this->assertStringContainsString('12 tasks are done and wait for your approval', $one->text); $this->assertStringContainsString('and 7 more', $one->text); $this->assertStringNotContainsString('Hi Test, T-', $one->text);
        $this->assertSame('QUEUED', DB::table('tm_messages')->where('event_key', "N1:1|u{$u->id}")->value('status'));      // a single message stays as it is
        $this->assertSame(0, TmQueue::collapse(now()->format('Y-m-d H:i:s')));
    }

    public function test_an_owners_own_done_task_sends_no_approval_message(): void
    {
        $t = DB::table('tasks')->insertGetId(\App\Services\RecordService::fillNotNull('tasks', ['fk_id_ent' => 1, 'title' => 'Owner task', 'status' => 'DONE', 'done_at' => now()->subMinutes(5), 'owner_user_id' => $this->owner->id]));
        $this->assertTrue(TaskAlerts::ownerOwned(DB::table('tasks')->find($t)));
        TaskAlerts::waiting(\Carbon\CarbonImmutable::now('UTC'));
        $this->assertSame(0, DB::table('tm_messages')->where('task_id', $t)->where('rule_code', 'N7')->count());
    }
}
