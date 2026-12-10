<?php

namespace Tests\Feature;

use App\Services\CycleAlerts;
use App\Services\RecordService;
use App\Services\TaskEngine;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 13:03: "Not owed any more" on a small old balance of the supplier schedule – the Owner, with a reason; planned and paid stay; "Owed again" brings it back. */
class TermWaiveTest extends TestCase
{
    public function test_a_left_over_balance_is_let_go_and_can_come_back(): void
    {
        $this->actingAs($this->owner);
        $sup = DB::table('t_src_suppliers')->insertGetId(['fk_id_ent' => 1, 'supplier_name' => 'Zz Waive Supplier']);
        $po = DB::table('t_src_po')->insertGetId(['fk_id_ent' => 1, 'po_number' => 'PO-ZZWV', 'po_date' => '2026-11-03', 'fk_id_supplier' => $sup, 'po_total' => 1000, 'status' => 'CONFIRMED', 'f_active' => 1]);
        $t1 = DB::table('t_src_payment_terms')->insertGetId(RecordService::fillNotNull('t_src_payment_terms', ['fk_id_ent' => 1, 'fk_id_po' => $po, 'term_no' => 1, 'milestone' => 'Deposit', 'pct' => 99, 'planned_amount' => 990, 'paid_amount' => 990, 'remaining_amount' => 0, 'status' => 'PAID', 'f_active' => 1]));
        $t2 = DB::table('t_src_payment_terms')->insertGetId(RecordService::fillNotNull('t_src_payment_terms', ['fk_id_ent' => 1, 'fk_id_po' => $po, 'term_no' => 2, 'milestone' => 'Balance (open)', 'pct' => 1, 'planned_amount' => 10, 'paid_amount' => 0, 'remaining_amount' => 10, 'status' => 'DUE', 'f_active' => 1]));
        DB::table('t_src_payments')->insert(RecordService::fillNotNull('t_src_payments', ['fk_id_ent' => 1, 'fk_id_po' => $po, 'fk_id_term' => $t1, 'payment_code' => 'PAY-ZZWV', 'payment_amount' => 990, 'payment_date' => '2026-11-04', 'status' => 'PAID', 'f_active' => 1]));
        TaskEngine::open('SRC_PAY_DUE', CycleAlerts::key('SRC_PAY_DUE', $t2), 'Pay Term 2', ['ent' => 1]);
        $row = fn (string $st = 'ALL') => collect($this->getJson('/api/supplier-schedule?status=' . urlencode($st))->assertOk()->json('rows'))->firstWhere('id', $t2);
        $this->assertEquals(10.0, $row('OPEN')['remaining']);

        $this->postJson("/api/supplier-schedule/$t2/not-owed", ['reason' => ''])->assertStatus(422);
        $this->actingAs($this->makeUser('FINANCE'))->postJson("/api/supplier-schedule/$t2/not-owed", ['reason' => 'rounding'])->assertStatus(422)->assertJsonPath('message', 'Only the Owner says a balance is not owed any more.');
        $this->actingAs($this->owner)->postJson("/api/supplier-schedule/$t2/not-owed", ['reason' => 'rounding left-over'])->assertOk()->assertJsonPath('waived', 10);

        $t = DB::table('t_src_payment_terms')->where('id', $t2)->first();
        $this->assertSame(['WAIVED', 10.0, 0.0, 10.0, 0.0], [$t->status, (float) $t->planned_amount, (float) $t->paid_amount, (float) $t->waived_amount, (float) $t->remaining_amount], 'planned and paid stay as they were');
        $this->assertNull($row('OPEN'), 'it left the open schedule'); $r = $row(); $this->assertSame(['NOT OWED', 0.0, 10.0], [$r['status'], (float) $r['remaining'], (float) $r['waived']]);
        $this->assertFalse(TaskEngine::isOpen('SRC_PAY_DUE', CycleAlerts::key('SRC_PAY_DUE', $t2)), 'its task closed');
        $list = collect($this->getJson('/api/list/t_src_po?q=PO-ZZWV')->assertOk()->json('rows'))->firstWhere('id', $po);
        $this->assertEquals(0, $list['po_money']['left']); $this->assertContains('Paid', $list['po_chips']);
        $pp = $this->getJson("/api/po/$po/panel")->json(); $this->assertStringNotContainsString('still to pay', implode(' ', array_column($pp['open'], 1)));
        \App\Services\PaymentTerms::sync($t2); $this->assertSame('WAIVED', DB::table('t_src_payment_terms')->where('id', $t2)->value('status'), 'a later recount keeps it');

        $this->postJson("/api/supplier-schedule/$t2/not-owed", ['back' => true])->assertOk();
        $this->assertSame(['DUE', 10.0], [DB::table('t_src_payment_terms')->where('id', $t2)->value('status'), (float) $row('OPEN')['remaining']]);
    }
}
