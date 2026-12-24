<?php

namespace Tests\Feature;

use App\Services\Ledger;
use App\Services\RecordService;
use App\Services\ReportService;
use App\Services\TaskActions;
use App\Services\TaskCreate;
use App\Services\TaskRepeat;
use App\Services\TaskScore;
use App\Services\TaskTemplates;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Audit 24-12, part 5: tasks, team, reports, setup – whose record a number is, and what happens when two decide at once or a button is pressed twice. */
class TeamDoorsTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function second(): void { DB::table('t_enterprise')->insertOrIgnore(['id' => 2, 'fk_id_module' => 0, 'iso_ent' => 'TW2', 'ent_name' => 'Second Ltd', 'ent_address' => 'x', 'f_active' => 1, 'ent_short' => 'TW2']); }
    private function task(array $d): int { return $this->f('tasks', $d + ['fk_id_ent' => 1, 'title' => 'T', 'priority' => 'NORMAL', 'status' => 'DOING', 'created_at' => now(), 'due_at' => date('Y-m-d') . ' 23:59:59', 'source' => 'MANUAL', 'rework_count' => 0, 'due_changes' => 0, 'last_update_at' => now(), 'evidence_required' => 0, 'flags' => '', 'is_confidential' => 0]); }

    public function test_a_number_of_another_company_is_not_found_whatever_the_screen(): void
    {
        $this->second(); $m2 = $this->makeUser('MANAGER', 2); $m1 = $this->makeUser('MANAGER', 1); $va = $this->makeUser('VA', 1);
        $t = $this->task(['owner_user_id' => $va->id, 'assigned_by_user_id' => $m1->id]); $c = $this->f('task_checklist', ['task_id' => $t, 'text' => 'x', 'sort' => 1, 'is_done' => 0]);
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'A1', 'product_name_vendor' => 'A', 'f_active' => 1]); $acc = $this->f('t_account', ['fk_id_ent' => 1, 'first_name' => 'A', 'f_active' => 1]);
        $a = $this->f('user_absence', ['user_id' => $acc, 'from_date' => date('Y-m-d'), 'to_date' => date('Y-m-d', strtotime('+3 days'))]);
        foreach ([['GET', "tasks/$t/page"], ['POST', "tasks/$t/comment", ['text' => 'x']], ['POST', "task-checklist/$c/tick", ['done' => 1]], ['POST', "tasks/$t/status", ['status' => 'CANCELLED', 'note' => 'x']], ['POST', "products/$p/hide", ['reason' => 'x']], ['GET', "people/$acc/access"], ['POST', "absence/$a/end"]] as $x) {
            $this->actingAs($m2)->withSession(['ent' => 2])->json($x[0], '/api/' . $x[1], $x[2] ?? [])->assertStatus(404);
        }
        $this->assertSame(0, (int) DB::table('task_checklist')->where('id', $c)->value('is_done')); $this->assertSame('DOING', DB::table('tasks')->where('id', $t)->value('status'));
        $this->actingAs($m1)->withSession(['ent' => 1])->getJson("/api/tasks/$t/page")->assertOk(); $this->actingAs($m1)->postJson("/api/task-checklist/$c/tick", ['done' => 1])->assertOk(); $this->actingAs($m1)->postJson("/api/absence/$a/end")->assertOk();
        DB::table('mo_user_scopes')->insert(['user_id' => $m2->id, 'kind' => 'COMPANY', 'ref_id' => 1, 'created_at' => now(), 'updated_at' => now()]);      // a ticked company is his too
        $this->actingAs($m2)->withSession(['ent' => 2])->getJson("/api/tasks/$t/page")->assertOk();
    }

    public function test_a_task_goes_only_to_somebody_who_can_open_it_and_a_second_press_is_the_same_task(): void
    {
        $this->second(); $this->actingAs($this->owner); $v1 = $this->makeUser('VA', 1); $v2 = $this->makeUser('VA', 2); $t = $this->task(['owner_user_id' => $v1->id, 'assigned_by_user_id' => $this->owner->id]);
        $this->postJson("/api/tasks/$t/reassign", ['owner' => $v2->id, 'reason' => 'r'])->assertStatus(422)->assertJsonPath('message', 'Refused: ' . $v2->display_name . ' does not work in this company, so he could not open the task.');
        $this->assertNotContains((int) $v2->id, array_column(TaskActions::people(1), 'id')); $this->assertContains((int) $v1->id, array_column(TaskActions::people(1), 'id'));
        $d = ['title' => 'Call the carrier', 'owner' => $v1->id, 'due' => date('Y-m-d')]; $a = TaskCreate::create(1, $d, $this->owner)['id']; $this->assertSame($a, TaskCreate::create(1, $d, $this->owner)['id']);
        $this->assertNotSame($a, TaskCreate::create(1, ['title' => 'Call the carrier again'] + $d, $this->owner)['id']);
        DB::table('tasks')->where('id', $a)->update(['created_at' => now()->subMinute()]); $this->assertNotSame($a, TaskCreate::create(1, $d, $this->owner)['id'], 'later it is a new task');
        $this->postJson('/api/tasks/new', ['due' => '2027-02-31'] + $d)->assertStatus(422)->assertJsonPath('message', 'Refused: the due date is not a real date.');
    }

    public function test_repeat_on_the_31st_old_absences_and_a_template_twice(): void
    {
        $this->actingAs($this->owner); $va = $this->makeUser('VA', 1); $y = (int) date('Y') + 1;
        $id = TaskCreate::create(1, ['title' => 'Rent', 'owner' => $va->id, 'due' => "$y-01-31", 'repeat_type' => 'MONTHLY'], $this->owner)['id']; $t = DB::table('tasks')->where('id', $id)->first();
        $feb = TaskRepeat::nextDue($t); $this->assertSame([date('Y-m-t', strtotime("$y-02-01")), "$y-03-31"], [$feb, TaskRepeat::nextDue($t, $feb)]);
        $old = (object) ['repeat_type' => 'MONTHLY', 'repeat_day_of_month' => null, 'repeat_parent_id' => $id, 'repeat_until' => null, 'due_at' => $feb]; $this->assertSame("$y-03-31", TaskRepeat::nextDue($old), 'an older chain without the day takes it from its first task');
        $acc = $this->f('t_account', ['fk_id_ent' => 1, 'first_name' => 'A', 'f_active' => 1]); $a = $this->f('user_absence', ['user_id' => $acc, 'from_date' => '2026-01-01', 'to_date' => '2026-01-10']);
        $this->postJson("/api/absence/$a/end")->assertStatus(422); $this->assertSame('2026-01-10', substr((string) DB::table('user_absence')->where('id', $a)->value('to_date'), 0, 10));
        $job = \App\Services\TaskBulk::apply($this->owner, 'CANCEL', [$id], ['reason' => 'x'])['job']; \App\Services\TaskBulk::undo($job, $this->owner);
        try { \App\Services\TaskBulk::undo($job, $this->owner); $this->fail(); } catch (\InvalidArgumentException $e) { $this->assertSame('This was already undone.', $e->getMessage()); }
    }

    public function test_sent_back_once_and_nothing_wrong_shaped_is_a_server_error(): void
    {
        $m = $this->makeUser('MANAGER', 1); $va = $this->makeUser('VA', 1); $t = $this->task(['owner_user_id' => $va->id, 'assigned_by_user_id' => $m->id, 'status' => 'DONE']);
        TaskScore::rework($t, $m, 'again please'); try { TaskScore::rework($t, $this->owner, 'again please'); $this->fail(); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('only a DONE task', $e->getMessage()); }
        $this->assertSame(1, (int) DB::table('tasks')->where('id', $t)->value('rework_count'));
        $this->actingAs($m)->postJson("/api/tasks/$t/due", ['date' => ['x' => 1], 'reason' => 'r'])->assertStatus(422)->assertJsonPath('message', 'Something in the form came in the wrong shape, so nothing was saved. Load the page again and try once more.');
    }

    public function test_reports_do_not_add_yuan_as_pounds_and_a_reversal_is_never_before_its_booking(): void
    {
        $this->actingAs($this->owner); \App\Services\Fx::set('CNY', '2026-08-01', 0.11); $cny = \App\Services\BuyingService::currencyId('CNY'); $sup = $this->f('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_name' => 'F', 'f_active' => 1]);
        $po = $this->f('t_src_po', ['fk_id_ent' => 1, 'po_number' => 'PO-X1', 'fk_id_supplier' => $sup, 'fk_id_currency' => $cny, 'exchange_rate' => null, 'po_date' => '2026-08-20', 'po_total' => 1000, 'status' => 'CONFIRMED', 'f_active' => 1]);
        $this->f('t_src_payment_terms', ['fk_id_ent' => 1, 'fk_id_po' => $po, 'term_no' => 1, 'milestone' => 'Deposit', 'planned_amount' => 1000, 'paid_amount' => 0, 'remaining_amount' => 1000, 'status' => 'PENDING', 'f_active' => 1]);
        $this->f('t_src_po', ['fk_id_ent' => 1, 'po_number' => 'PO-X2', 'fk_id_supplier' => $sup, 'fk_id_currency' => $cny, 'po_date' => null, 'po_total' => 5, 'status' => 'CONFIRMED', 'f_active' => 1]); DB::table('t_src_po')->where('po_number', 'PO-X2')->update(['po_date' => null]);
        $r = ReportService::run(1, 'po_payments', '2026-01-01', '2026-12-31', 'OWNER'); $this->assertSame(['left_base' => 110.0], $r['totals']); $this->assertSame('1,000.00', $r['rows'][0]['left']);
        $this->assertStringContainsString('1 order(s) without a date – PO-X2', ReportService::run(1, 'purchases', '2026-01-01', '2026-12-31', 'OWNER')['note']);
        $this->assertArrayNotHasKey('avg', ReportService::run(1, 'valuation', '2026-01-01', '2026-12-31', 'OWNER')['totals']);
        $end = date('Y-m-t'); $j = Ledger::post(1, $end, 'TEST', 1, [['account' => '6100', 'debit' => 10], ['account' => '3000', 'credit' => 10]]); $x = Ledger::reverse($j, date('Y-m-01'));
        $this->assertSame($end, substr((string) DB::table('gl_journals')->where('id', $x)->value('journal_date'), 0, 10));
    }

    public function test_a_parameter_that_is_a_number_takes_no_word(): void
    {
        $this->actingAs($this->owner); \App\Services\Settings::set('PAY_DEDUCT_CAP_PCT', '30', 0); $s = fn ($v) => $this->postJson('/api/settings', ['key' => 'PAY_DEDUCT_CAP_PCT', 'value' => $v, 'scope' => 'global']);
        $s('abc')->assertStatus(422)->assertJsonPath('message', 'This parameter is a number (now 30).'); $s('-5')->assertStatus(422); $s('25')->assertOk(); $s('')->assertOk();
    }
}
