<?php

namespace Tests\Feature;

use App\Services\TaskDigest;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 1.7: the morning summary is the person's own Today – approvals, decisions, failed checks – sent at his time; Today says when and how. */
class MorningSummaryTest extends TestCase
{
    public function test_the_morning_summary_carries_his_today_and_only_his(): void
    {
        $va = $this->makeUser('VA');
        DB::table('sys_approvals')->insert(['fk_id_ent' => 1, 'action_code' => 'EXPENSE', 'entity' => 'fin_expenses', 'entity_id' => 0, 'amount_gbp' => 250, 'requested_by' => $va->id, 'requested_at' => now(), 'status' => 'PENDING']);
        DB::table('sys_control_runs')->insert(['fk_id_ent' => 1, 'run_at' => now(), 'results_json' => json_encode(['trial_balance' => ['status' => 'red', 'value' => 'differs by 5.00', 'detail' => 'Morning audit']]), 'reds' => 1, 'warns' => 0, 'ms' => 1]);
        $o = (string) TaskDigest::text($this->owner->id, date('Y-m-d'), true);
        $this->assertStringContainsString("TO APPROVE (1)\n- ", $o, $o);
        $this->assertStringContainsString("CHECKS TO LOOK AT (1)\n- Check failed: Books balance (debit = credit) – differs by 5.00 – Morning audit", $o);
        $this->assertStringContainsString('/#/today', $o, 'the summary opens Today');
        $v = (string) TaskDigest::text($va->id, date('Y-m-d'), true);
        $this->assertStringNotContainsString('TO APPROVE', $v, 'a VA never gets money approvals'); $this->assertStringNotContainsString('CHECKS TO LOOK AT', $v, 'nor the books');

        DB::table('tasks')->insert(\App\Services\RecordService::fillNotNull('tasks', ['fk_id_ent' => 1, 'category_id' => 1, 'priority' => 'NORMAL', 'status' => 'TODO', 'created_at' => now(), 'source' => 'RULE', 'rule_code' => 'AUDIT_RULE', 'title' => 'Rule found this', 'owner_user_id' => $va->id, 'due_at' => date('Y-m-d', strtotime('-2 days'))]));
        $v = (string) TaskDigest::text($va->id, date('Y-m-d'), true);
        $this->assertStringNotContainsString("LATE (1)\n- T-", $v, 'tasks made by rules are not listed one by one: ' . $v);
        $this->assertStringContainsString('FOUND BY THE RULES (1)', $v);
        $m = $this->actingAs($va)->getJson('/api/today')->assertOk()->json('morning');
        $this->assertSame('08:00', $m['at']); $this->assertContains('in the app (bell)', $m['ways']);
        $this->assertStringContainsString('Good morning', $this->getJson('/api/tasks/digest-preview')->assertOk()->json('text'));
    }
}
