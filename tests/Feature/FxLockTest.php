<?php

namespace Tests\Feature;

use App\Services\FxLock;
use App\Services\Owners;
use App\Services\TaskEngine;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 06:25: the rate of an old day is filled from the history and locked on the PO and the batch – never changed after. */
class FxLockTest extends TestCase
{
    private function cny(): int
    {
        return (int) (DB::table('cat_currency')->where('currency_code', 'CNY')->value('id') ?: DB::table('cat_currency')->insertGetId(['currency_code' => 'CNY']));
    }

    public function test_history_fills_missing_days_and_never_overwrites(): void
    {
        DB::table('fin_fx_rates')->whereIn('rate_date', ['2019-03-04', '2019-03-05'])->delete();
        DB::table('fin_fx_rates')->insert(['rate_date' => '2019-03-05', 'currency' => 'CNY', 'rate_to_gbp' => 0.2, 'source' => 'MANUAL']);
        $xml = "<gesmes:Envelope><Cube><Cube time='2019-03-05'><Cube currency='USD' rate='1.13'/><Cube currency='CNY' rate='7.6'/><Cube currency='GBP' rate='0.86'/></Cube>"
            . "<Cube time='2019-03-04'><Cube currency='USD' rate='1.14'/><Cube currency='CNY' rate='7.5'/><Cube currency='GBP' rate='0.85'/></Cube><Cube time='2018-01-02'><Cube currency='CNY' rate='7.8'/><Cube currency='GBP' rate='0.89'/></Cube></Cube></gesmes:Envelope>";
        $r = FxLock::history('2019-01-01', $xml);
        $this->assertTrue($r['ok']); $this->assertSame(2, $r['days']);
        $this->assertEqualsWithDelta(0.85 / 7.5, (float) DB::table('fin_fx_rates')->where(['rate_date' => '2019-03-04', 'currency' => 'CNY'])->value('rate_to_gbp'), 0.000001);
        $this->assertEqualsWithDelta(0.85, (float) DB::table('fin_fx_rates')->where(['rate_date' => '2019-03-04', 'currency' => 'EUR'])->value('rate_to_gbp'), 0.000001);
        $this->assertEquals(0.2, (float) DB::table('fin_fx_rates')->where(['rate_date' => '2019-03-05', 'currency' => 'CNY'])->value('rate_to_gbp'));      // the typed rate wins
        $this->assertFalse(DB::table('fin_fx_rates')->where('rate_date', '2018-01-02')->where('source', 'ECB')->exists());      // before the asked day: left alone
        $this->assertSame(0, FxLock::history('2019-01-01', $xml)['saved']);      // a second run adds nothing
        $this->assertFalse(FxLock::history('2019-01-01', 'not xml')['ok']);
    }

    public function test_po_and_batch_keep_the_rate_of_their_own_day(): void
    {
        $cny = $this->cny();
        DB::table('fin_fx_rates')->insertOrIgnore(['rate_date' => '2019-02-26', 'currency' => 'CNY', 'rate_to_gbp' => 0.115, 'source' => 'ECB']);
        DB::table('fin_fx_rates')->updateOrInsert(['rate_date' => date('Y-m-d'), 'currency' => 'CNY'], ['rate_to_gbp' => 0.109, 'source' => 'ECB']);
        $po = DB::table('t_src_po')->insertGetId(['fk_id_ent' => 1, 'po_number' => 'PO-FXLOCK', 'po_date' => '2019-02-27', 'fk_id_currency' => $cny, 'status' => 'CONFIRMED', 'f_active' => 1]);
        $this->assertFalse(method_exists(FxLock::class, 'lockPos'));      // owner 10-12 06:48: a PO is never written
        $this->assertNull(DB::table('t_src_po')->where('id', $po)->value('exchange_rate'));
        $this->assertEqualsWithDelta(0.115, \App\Services\Fx::rate('CNY', '2019-02-27'), 0.0000001);      // its own day's rate, read when shown
        $lot = DB::table('fin_lots')->insertGetId(['company_id' => 1, 'sku' => 'FXL-1', 'po_id' => $po, 'source' => 'GRN', 'received_date' => '2019-04-01', 'qty' => 10, 'qty_left' => 10, 'unit_cost_gbp' => 2.3, 'created_at' => now()]);
        $base = DB::table('fin_lots')->insertGetId(['company_id' => 1, 'sku' => 'FXL-2', 'source' => 'OPENING', 'received_date' => '2019-04-01', 'qty' => 1, 'qty_left' => 1, 'unit_cost_gbp' => 4, 'created_at' => now()]);
        FxLock::lockLots($lot); FxLock::lockLots($base);
        $l = DB::table('fin_lots')->where('id', $lot)->first();
        $this->assertSame('CNY', $l->fx_currency); $this->assertEqualsWithDelta(0.115, (float) $l->fx_rate, 0.0000001); $this->assertSame('2019-02-27', $l->fx_date); $this->assertEqualsWithDelta(20.0, (float) $l->unit_cost_cur, 0.001);
        $this->assertEquals(1.0, (float) DB::table('fin_lots')->where('id', $base)->value('fx_rate'));
        DB::table('fin_fx_rates')->where(['rate_date' => '2019-02-26', 'currency' => 'CNY'])->update(['rate_to_gbp' => 0.5]); FxLock::lockLots($lot);
        $this->assertEqualsWithDelta(0.115, (float) DB::table('fin_lots')->where('id', $lot)->value('fx_rate'), 0.0000001);      // the batch keeps its rate
        $this->artisan('mo:fx-history --lock-only')->assertExitCode(0);
    }

    public function test_a_task_for_the_owner_reaches_every_owner(): void
    {
        $second = $this->makeUser('OWNER');
        $this->assertContains((int) $second->id, Owners::ids(1)); $this->assertContains((int) $this->owner->id, Owners::ids(1));
        $id = (int) TaskEngine::open('SYS_ERROR', ['fx-owners-' . uniqid()], 'Owner test task', ['ent' => 1, 'owner_user_id' => (int) $this->owner->id]);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue(DB::table('task_watchers')->where('task_id', $id)->where('user_id', $second->id)->exists());
        $this->assertSame(0, Owners::share($id, (int) $this->makeUser('VA')->id, 1, 'x', null));      // a task of someone else: nobody added
    }

    public function test_a_done_rate_task_is_approved_by_itself_once_the_rate_is_there(): void
    {
        $id = (int) \App\Services\TaskEngine::open('FIN_FX_MISSING', ['CNY', '2019-05-06'], 'Add rate CNY 2019-05-06', ['ent' => 1, 'owner_user_id' => (int) $this->owner->id]);
        $this->assertGreaterThan(0, $id);
        DB::table('tasks')->where('id', $id)->update(['status' => 'DONE', 'done_at' => now()]);      // done by a person, waits for approval
        DB::table('fin_fx_rates')->insertOrIgnore(['rate_date' => '2019-05-06', 'currency' => 'CNY', 'rate_to_gbp' => 0.113, 'source' => 'ECB']);
        \App\Services\FxMissing::sweep();
        $this->assertSame('APPROVED', DB::table('tasks')->where('id', $id)->value('status'));      // owner 07:56: nobody has to press Approve
    }
}
