<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 1.1: Today – one door; each person only his own work, most important first. */
class TodayTest extends TestCase
{
    public function test_today_brings_each_person_only_his_own_work_most_important_first(): void
    {
        $va = $this->makeUser('VA'); $task = fn ($d) => (int) DB::table('tasks')->insertGetId(RecordService::fillNotNull('tasks', $d + ['fk_id_ent' => 1, 'category_id' => 1, 'priority' => 'NORMAL', 'status' => 'TODO', 'created_at' => now(), 'source' => 'MANUAL', 'assigned_by_user_id' => $this->owner->id]));
        $late = $task(['title' => 'Audit late one', 'owner_user_id' => $va->id, 'due_at' => date('Y-m-d', strtotime('-3 days'))]);
        $now = $task(['title' => 'Audit due today', 'owner_user_id' => $va->id, 'due_at' => date('Y-m-d') . ' 17:00:00']);
        $far = $task(['title' => 'Audit far away', 'owner_user_id' => $va->id, 'due_at' => date('Y-m-d', strtotime('+40 days'))]);
        $own = $task(['title' => 'Owner own task', 'owner_user_id' => $this->owner->id, 'due_at' => date('Y-m-d')]);
        $ap = (int) DB::table('sys_approvals')->insertGetId(['fk_id_ent' => 1, 'action_code' => 'EXPENSE', 'entity' => 'fin_expenses', 'entity_id' => 0, 'amount_gbp' => 250, 'requested_by' => $va->id, 'requested_at' => now(), 'status' => 'PENDING']);
        $mine = (int) DB::table('mo_intake')->insertGetId(RecordService::fillNotNull('mo_intake', ['fk_id_ent' => 1, 'user_id' => $va->id, 'name' => 'chat-shot.png', 'status' => 'NEW', 'created_at' => now()]));
        DB::table('mo_intake')->insert(RecordService::fillNotNull('mo_intake', ['fk_id_ent' => 1, 'user_id' => $this->owner->id, 'name' => 'owner-file.pdf', 'status' => 'NEW', 'created_at' => now()]));

        $d = $this->actingAs($va)->getJson('/api/today')->assertOk()->json(); $titles = array_column($d['lines'], 'title');
        $this->assertSame('Audit late one', $d['lines'][0]['title'], 'late work comes first'); $this->assertSame('late', $d['lines'][0]['group']);
        $this->assertContains('Audit due today', $titles); $this->assertNotContains('Audit far away', $titles, 'only the coming week');
        $this->assertNotContains('Owner own task', $titles, 'never somebody else\'s task');
        $this->assertEmpty(array_filter($d['lines'], fn ($l) => in_array($l['kind'], ['approval', 'decision'], true)), 'a VA gets no money approvals and no decisions');
        $pl = collect($d['lines'])->firstWhere('kind', 'place'); $this->assertSame(1, $pl['n'], 'only the files he shared himself');
        $this->assertSame('#/task/' . $late, $d['lines'][0]['url']);

        $o = $this->actingAs($this->owner)->getJson('/api/today')->assertOk()->json();
        $a = collect($o['lines'])->firstWhere('kind', 'approval'); $this->assertNotNull($a, 'the Owner decides the approval'); $this->assertSame($ap, $a['approval']); $this->assertStringContainsString('Expense', $a['title']);
        $this->assertSame(2, collect($o['lines'])->firstWhere('kind', 'place')['n'], 'the Owner puts everybody\'s files in place');
        $this->assertNotContains('Audit late one', array_column($o['lines'], 'title'));
        $this->assertSame('#/today', $this->getJson('/api/boot')->json('landing'), 'everybody starts on Today');
        $vm = collect($this->actingAs($va)->getJson('/api/boot')->json('menu')); $this->assertContains('#/today', $vm->flatMap(fn ($s) => array_column($s['items'], 'route'))->all(), 'Today is in every menu: ' . json_encode($vm->map(fn ($s) => $s['name'] . ':' . count($s['items']))));
    }

    public function test_rule_tasks_come_as_one_line_per_kind_and_open_together(): void
    {
        $va = $this->makeUser('VA');
        DB::table('sys_rules')->updateOrInsert(['rule_code' => 'AUD_RULE_X'], RecordService::fillNotNull('sys_rules', ['rule_code' => 'AUD_RULE_X', 'name' => 'Listing suppressed (audit)', 'priority' => 'NORMAL', 'f_active' => 1]));
        foreach (range(1, 5) as $i) DB::table('tasks')->insert(RecordService::fillNotNull('tasks', ['fk_id_ent' => 1, 'category_id' => 1, 'priority' => 'NORMAL', 'status' => 'TODO', 'created_at' => now(), 'source' => 'RULE', 'rule_code' => 'AUD_RULE_X', 'title' => "Suppressed $i", 'owner_user_id' => $va->id, 'due_at' => date('Y-m-d', strtotime('-2 days'))]));
        $d = $this->actingAs($va)->getJson('/api/today')->assertOk()->json();
        $g = collect($d['lines'])->firstWhere('kind', 'task_rule'); $this->assertNotNull($g);
        $this->assertSame('5 × Listing suppressed (audit)', $g['title']); $this->assertSame(5, $g['n']); $this->assertSame('late', $g['group']);
        $this->assertCount(0, array_filter($d['lines'], fn ($l) => str_starts_with($l['title'], 'Suppressed')), 'no wall of single lines');
        $this->assertSame(5, $this->getJson('/api/tasks?scope=all&chip=open&source=RULE&rule=AUD_RULE_X')->assertOk()->json('total'), 'the button opens exactly that kind');
    }
}
