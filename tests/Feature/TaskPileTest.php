<?php

namespace Tests\Feature;

use App\Services\Choices;
use App\Services\Context;
use App\Services\TaskEngine;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Audit 10-12: a sweep rule keeps only a few tasks open; the rest wait in ONE task and open by themselves as the open ones get done. */
class TaskPileTest extends TestCase
{
    private function open(string $code): int { return DB::table('tasks')->where('rule_code', $code)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->where('dedupe_key', 'not like', '%:PILE:%')->count(); }
    private function pile(string $code) { return DB::table('tasks')->where('dedupe_key', $code . ':PILE:1')->first(); }

    public function test_only_the_limit_stays_open_the_rest_wait_in_one_task_and_open_as_room_comes(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        Choices::set('TASK_PILE_CAP', '10', 1);
        DB::table('sys_rules')->where('rule_code', 'DQ_PARENT_INACTIVE')->update(['pile_cap' => 25, 'f_active' => 1]);
        $all = fn (int $n) => array_map(fn ($i) => ['key' => [$i], 'title' => "Child C$i active but parent inactive"], range(1, $n));

        TaskEngine::sync('DQ_PARENT_INACTIVE', $all(40), null, 1);
        $this->assertSame(10, $this->open('DQ_PARENT_INACTIVE'), 'only the limit is open');
        $p = $this->pile('DQ_PARENT_INACTIVE');
        $this->assertNotNull($p, 'one task says how many wait'); $this->assertStringStartsWith('30 more waiting', $p->title);
        $this->assertSame('LOW', $p->priority); $this->assertGreaterThan(now()->addDays(20)->toDateString(), $p->due_at, 'a note, never late');

        // the same sweep again: nothing new, the line stays, no second line
        TaskEngine::reset(); TaskEngine::sync('DQ_PARENT_INACTIVE', $all(40), null, 1);
        $this->assertSame(10, $this->open('DQ_PARENT_INACTIVE')); $this->assertSame(1, DB::table('tasks')->where('dedupe_key', 'like', 'DQ_PARENT_INACTIVE:PILE:%')->count());
        $this->assertStringStartsWith('30 more waiting', $this->pile('DQ_PARENT_INACTIVE')->title);

        // four problems are solved: the next sweep opens four that waited
        TaskEngine::reset(); TaskEngine::sync('DQ_PARENT_INACTIVE', array_slice($all(40), 4), null, 1);
        $this->assertSame(10, $this->open('DQ_PARENT_INACTIVE'), 'the next ones opened by themselves');
        $this->assertStringStartsWith('26 more waiting', $this->pile('DQ_PARENT_INACTIVE')->title);

        // only 6 problems are left: all open, the line goes away – without a score
        TaskEngine::reset(); TaskEngine::sync('DQ_PARENT_INACTIVE', array_slice($all(40), 34), null, 1);
        $this->assertSame(6, $this->open('DQ_PARENT_INACTIVE'));
        $this->assertSame('CANCELLED', $this->pile('DQ_PARENT_INACTIVE')->status, 'the waiting line is taken away, nobody is scored for it');
        $this->assertSame(0, DB::table('task_pile_waiting')->where('rule_code', 'DQ_PARENT_INACTIVE')->count());
    }

    public function test_a_smaller_limit_moves_the_extra_tasks_into_the_line_and_a_rule_without_a_mark_is_never_limited(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        Choices::set('TASK_PILE_CAP', '0', 1);      // no limit
        DB::table('sys_rules')->where('rule_code', 'DQ_PARENT_INACTIVE')->update(['pile_cap' => 25, 'f_active' => 1]);
        TaskEngine::sync('DQ_PARENT_INACTIVE', array_map(fn ($i) => ['key' => [$i], 'title' => "Child C$i"], range(1, 30)), null, 1);
        $this->assertSame(30, $this->open('DQ_PARENT_INACTIVE')); $this->assertNull($this->pile('DQ_PARENT_INACTIVE'));

        TaskEngine::reset(); Choices::set('TASK_PILE_CAP', '10', 1);      // the Owner lowers it in Settings
        $this->assertSame(10, $this->open('DQ_PARENT_INACTIVE'));
        $this->assertStringStartsWith('20 more waiting', $this->pile('DQ_PARENT_INACTIVE')->title);
        $gone = DB::table('tasks')->where('rule_code', 'DQ_PARENT_INACTIVE')->where('status', 'CANCELLED')->where('dedupe_key', 'not like', '%:PILE:%')->get();
        $this->assertCount(20, $gone);
        $this->assertStringContainsString('not counted', (string) DB::table('task_history')->where('task_id', $gone[0]->id)->where('new_value', 'AUTO_CLOSED')->value('reason'));

        // an event rule (no mark) keeps every task
        TaskEngine::reset(); DB::table('sys_rules')->where('rule_code', 'SRC_PAY_DUE')->update(['pile_cap' => 0]);
        for ($i = 1; $i <= 14; $i++) TaskEngine::open('SRC_PAY_DUE', ['PILE-T', $i], "Pay term $i", ['ent' => 1]);
        $this->assertSame(14, $this->open('SRC_PAY_DUE'));
    }
}
