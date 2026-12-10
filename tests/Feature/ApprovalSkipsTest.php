<?php

namespace Tests\Feature;

use App\Services\AccessCards;
use App\Services\ApprovalSkips;
use App\Services\FourEyes;
use App\Services\TaskEngine;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 07:56: the access card has an Approvals section – ticked = that work needs no approval; not ticked = as before. */
class ApprovalSkipsTest extends TestCase
{
    public function test_ticks_on_the_card_remove_the_wait(): void
    {
        $f = $this->makeUser('FINANCE');
        $card = AccessCards::card((int) $f->id);
        $keys = array_column($card['approvals'], 'key');
        foreach (['TASK_DONE', 'LOT_COST', 'PRICE_FLOOR', 'PAYMENT'] as $k) $this->assertContains($k, $keys, $k);
        $this->assertTrue(FourEyes::needed(1, 'LOT_COST', 99999, 500, $f));
        AccessCards::save((int) $f->id, ['approvals' => ['LOT_COST' => true, 'TASK_DONE' => true]], $this->owner);
        $this->assertFalse(FourEyes::needed(1, 'LOT_COST', 99999, 500, DB::table('t_users')->where('id', $f->id)->first()));      // a lot cost of hers waits no more
        $this->assertTrue(FourEyes::needed(1, 'PAYMENT', 99999, 2000, DB::table('t_users')->where('id', $f->id)->first()));      // the rest still waits
        $id = (int) TaskEngine::open('SYS_ERROR', ['skip-' . uniqid()], 'Skip test', ['ent' => 1, 'owner_user_id' => (int) $f->id]);
        $key = DB::table('tasks')->where('id', $id)->value('dedupe_key'); [$rule, $rest] = explode(':', $key, 2);
        TaskEngine::close($rule, [$rest], 'fixed');
        $this->assertSame('APPROVED', DB::table('tasks')->where('id', $id)->value('status'));      // her finished task needs no approval
        $this->actingAs($this->owner);      // 08:41: the Approvals page lists who works without approval; one press stops a kind of request
        $row = collect($this->getJson('/api/approval-skips')->assertOk()->json('rows'))->firstWhere('id', (int) $f->id);
        $this->assertContains('Tasks he finishes', $row['on']);
        $v = $this->makeUser('VA'); $t2 = (int) DB::table('tasks')->insertGetId(\App\Services\RecordService::fillNotNull('tasks', ['fk_id_ent' => 1, 'title' => 'waits', 'owner_user_id' => $v->id, 'status' => 'DONE', 'done_at' => now(), 'created_at' => now(), 'due_at' => now()]));
        $this->postJson('/api/approval-skips', ['user' => $v->id, 'code' => 'TASK_DONE'])->assertOk();
        $this->assertSame('APPROVED', DB::table('tasks')->where('id', $t2)->value('status'));      // what already waited is approved too
        AccessCards::save((int) $f->id, ['approvals' => ['LOT_COST' => false]], $this->owner);
        $this->assertFalse(ApprovalSkips::may(DB::table('t_users')->where('id', $f->id)->first(), 'LOT_COST'));
        $this->assertNotEmpty(AccessCards::risky((int) $f->id, ['approvals' => ['PAYMENT' => true]]));      // money without a second person asks twice
    }
}
