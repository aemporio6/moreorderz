<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BuyingService as Buy;
use App\Services\Context;
use App\Services\DirectPo;
use App\Services\Ledger;
use App\Services\MoneyService as Money;
use App\Services\RecordService;
use App\Services\StockService as Stock;
use App\Services\TwoStep;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Owner 24-12 17:05 said yes to four things of the audit: two-step on a new phone, the price after the goods came, team pay, late tasks. */
class OwnerYes2412Test extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    // ---------------------------------------------------------------- the price of an order after its goods came

    private function bought(float $freight = 0, int $sold = 0): array
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $sup = $this->f('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_name' => 'Factory', 'f_active' => 1]); $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'PR-1', 'product_name_vendor' => 'Bowl', 'stock' => 0, 'f_active' => 1]);
        $bin = $this->f('cat_inventory_locations', ['location_name' => 'A1', 'kind' => 'BIN', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1]); $bank = Money::createBank(1, ['bank_name' => 'B', 'account_label' => 'M', 'currency' => 'GBP', 'opening_balance' => 1000, 'opening_date' => '2026-08-01']);
        $r = DirectPo::save(1, ['supplier' => $sup, 'currency' => 'GBP', 'date' => date('Y-m-d'), 'order_ref' => 'PX', 'deposit_pct' => 30, 'lines' => [['product' => $p, 'qty' => 100, 'unit_price' => 2]]]); $terms = DB::table('t_src_payment_terms')->where('fk_id_po', $r['po'])->orderBy('term_no')->pluck('id')->all();
        Buy::pay(['term' => $terms[0], 'amount' => 60, 'date' => date('Y-m-d'), 'bank' => $bank]); $ship = Buy::createShipment(['po' => $r['po'], 'eta' => date('Y-m-d')]); Buy::postGrn(Buy::createGrn(['shipment' => $ship, 'location' => $bin, 'date' => date('Y-m-d')]));
        if ($freight) Buy::landedCost($r['po'], ['freight' => $freight]);
        if ($sold) { $sale = $this->f('t_sales', ['fk_id_ent' => 1, 'order_no' => 'S1', 'd_order' => date('Y-m-d'), 'sku' => 'PR-1', 'qty' => $sold, 'fk_product_id' => $p, 'status' => 'Confirmed', 'sale_source' => 'active']); Stock::consumeForSale(1, $sale, $p, $sold, $bin); }
        return [$r['po'], (int) DB::table('t_src_po_lines')->where('fk_id_po', $r['po'])->value('id'), $sup, $p, $terms, $bank];
    }

    private function books(int $sup): array
    {
        $tb = Ledger::trialBalance(1); $this->assertSame($tb['debit'], $tb['credit']); $this->assertEqualsWithDelta(Stock::value(1), Ledger::balance(1, '1200'), 0.004, 'stock on the books = the lots');
        return [round(-Ledger::balance(1, '2000', 'PARTY', $sup), 2) + 0.0, round(Ledger::balance(1, '1200'), 2) + 0.0, round(Ledger::balance(1, '5000'), 2) + 0.0, round(Ledger::balance(1, '1300', 'PARTY', $sup), 2) + 0.0, round(Ledger::balance(1, '1210'), 2) + 0.0];
    }

    public function test_a_price_changed_after_the_goods_came_moves_the_debt_and_the_cost(): void
    {
        [$po, $line, $sup, $p, $terms, $bank] = $this->bought(); $this->assertSame([140.0, 200.0, 0.0, 0.0, 0.0], $this->books($sup));
        $this->postJson("/api/record/t_src_po_lines/$line", ['values' => ['unit_price' => 2.5]])->assertOk();
        $this->assertSame([190.0, 250.0, 0.0, 0.0, 0.0], $this->books($sup)); $this->assertSame(250.0, (float) DB::table('t_src_po')->where('id', $po)->value('po_total'));
        $this->postJson("/api/record/t_src_po_lines/$line", ['values' => ['line_notes' => 'same price']])->assertOk(); $this->assertSame([190.0, 250.0, 0.0, 0.0, 0.0], $this->books($sup));      // nothing else moves the books
        $this->postJson("/api/record/t_src_po_lines/$line", ['values' => ['unit_price' => 0.5]])->assertOk();      // 50 now, 60 is paid: 10 waits as paid ahead
        $this->assertSame([0.0, 50.0, 0.0, 10.0, 0.0], $this->books($sup));
        $this->postJson("/api/record/t_src_po_lines/$line", ['values' => ['unit_price' => 2]])->assertOk(); $this->assertSame([140.0, 200.0, 0.0, 0.0, 0.0], $this->books($sup));      // and back again, to the penny
    }

    public function test_the_landed_cost_is_worked_out_again_with_the_same_freight_and_the_sold_units_follow(): void
    {
        [, $line, $sup] = $this->bought(50, 10); $this->assertSame([140.0, 225.0, 25.0, 0.0, -50.0], $this->books($sup));      // 2.50 each, 10 sold
        $this->postJson("/api/record/t_src_po_lines/$line", ['values' => ['unit_price' => 3]])->assertOk();
        $this->assertSame([240.0, 315.0, 35.0, 0.0, -50.0], $this->books($sup));      // 3.50 each: the freight still waits for its bill, nothing else is left on the way
        $this->assertSame(2, (int) DB::table('t_src_landed_cost')->where('f_active', 1)->count());
    }

    public function test_without_a_landed_cost_the_sold_units_follow_too(): void
    {
        [, $line, $sup] = $this->bought(0, 10); $this->postJson("/api/record/t_src_po_lines/$line", ['values' => ['unit_price' => 1.5]])->assertOk();
        $this->assertSame([90.0, 135.0, 15.0, 0.0, 0.0], $this->books($sup));
    }

    // ---------------------------------------------------------------- two-step on a new phone

    public function test_two_step_moves_to_a_new_phone_with_the_own_password_only(): void
    {
        $old = (new Google2FA())->generateSecretKey(32); $u = User::create(['login_id' => 'np@test', 'password_hash' => bcrypt('Right-pass-1'), 'role_code' => 'MANAGER', 'display_name' => 'Sam', 'fk_id_ent' => 1, 'f_active' => 1]); DB::table('t_users')->where('id', $u->id)->update(['totp_secret' => encrypt($old)]); $u->refresh();
        $this->actingAs($u); $s = $this->getJson('/api/me/two-step')->assertOk()->json(); $this->assertTrue($s['on']); $this->assertArrayNotHasKey('secret', $s);      // an open screen gives no new square
        $this->postJson('/api/me/two-step', ['code' => '123456'])->assertStatus(422)->assertJsonFragment(['message' => 'Press "Set up on a new phone" and write your password first.']);
        $this->postJson('/api/me/two-step/new-phone', ['password' => 'wrong'])->assertStatus(422);
        $x = $this->postJson('/api/me/two-step/new-phone', ['password' => 'Right-pass-1'])->assertOk()->json(); $this->assertStringContainsString('<svg', $x['qr_svg']);
        $this->postJson('/api/me/two-step', ['code' => '000000'])->assertStatus(422); $this->assertSame($old, decrypt(DB::table('t_users')->where('id', $u->id)->value('totp_secret')), 'the old phone works until the new code is right');
        $r = $this->postJson('/api/me/two-step', ['code' => (new Google2FA())->getCurrentOtp($x['secret'])])->assertOk()->json(); $this->assertCount(10, $r['codes']); $this->assertStringContainsString('new phone', $r['message']);
        $this->assertSame($x['secret'], decrypt(DB::table('t_users')->where('id', $u->id)->value('totp_secret')));
        $this->postJson('/api/me/two-step', ['code' => (new Google2FA())->getCurrentOtp($x['secret'])])->assertStatus(422);      // once
        // a login without a password: one of its recovery codes, which is used up
        DB::table('t_users')->where('id', $u->id)->update(['password_hash' => null]); $u->refresh(); $this->actingAs($u); $this->postJson('/api/me/two-step/new-phone', ['password' => ''])->assertStatus(422);
        $this->postJson('/api/me/two-step/new-phone', ['password' => $r['codes'][0]])->assertOk(); $this->assertSame(9, TwoStep::codesLeft($u));
    }

    // ---------------------------------------------------------------- old tasks of one kind in one line

    public function test_old_tasks_of_one_kind_stand_in_one_line_and_nothing_is_lost(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id); $open = fn (string $c, $k, array $x = []) => \App\Services\TaskEngine::open($c, [$k], "Task $c $k", $x + ['ent' => 1, 'owner_user_id' => $this->owner->id]); $T = fn ($id) => DB::table('tasks')->where('id', $id)->first();
        $old = []; for ($i = 1; $i <= 8; $i++) $old[$i] = $open('FIN_FX_MISSING', "PKR:2023-0$i"); DB::table('tasks')->whereIn('id', $old)->update(['due_at' => date('Y-m-d', strtotime('-60 days')), 'priority' => 'HIGH']);
        DB::table('tasks')->where('id', $old[6])->update(['priority' => 'URGENT']); DB::table('tasks')->where('id', $old[7])->update(['status' => 'DOING']); DB::table('tasks')->where('id', $old[8])->update(['due_at' => date('Y-m-d', strtotime('-3 days'))]);
        $few = $open('FIN_BUDGET_OVER', 'x') ?? $open('SAL_NO_COST', 'x'); DB::table('tasks')->where('id', $few)->update(['due_at' => date('Y-m-d', strtotime('-60 days'))]);
        $r = \App\Services\TaskLateLine::sweep(); $this->assertSame(5, $r['in']); $line = DB::table('tasks')->where('rule_code', 'TASK_LATE_LINE')->first();
        $this->assertStringStartsWith('5 old tasks in one line', $line->title); $this->assertGreaterThan(date('Y-m-d', strtotime('+25 days')), substr((string) $line->due_at, 0, 10));
        $this->assertSame(['IN_LINE', 'TODO', 'DOING', 'TODO', 'TODO'], [$T($old[1])->status, $T($old[6])->status, $T($old[7])->status, $T($old[8])->status, $T($few)->status]);
        // for the tool they are open: not made twice, the rate is still known as missing, and it closes one when its problem is gone
        $n = DB::table('tasks')->count(); $this->assertSame($old[2], $open('FIN_FX_MISSING', 'PKR:2023-02')); $this->assertSame($n, DB::table('tasks')->count()); \App\Services\TaskEngine::close('FIN_FX_MISSING', ['PKR:2023-01']); $this->assertSame('DONE', $T($old[1])->status === 'APPROVED' ? 'DONE' : $T($old[1])->status);
        // the page shows them; one is taken out
        $p = $this->getJson("/api/tasks/{$line->id}/page")->assertOk()->json(); $this->assertCount(4, $p['line']); $this->getJson("/api/tasks/{$old[2]}/page")->assertOk()->assertJsonPath('banners.0.code', 'ONE LINE');
        $this->postJson("/api/tasks/{$old[2]}/take-out")->assertOk(); $this->assertSame('TODO', $T($old[2])->status); $this->postJson("/api/tasks/{$old[2]}/take-out")->assertStatus(422);
        $this->assertSame(0, \App\Services\TaskLateLine::sweep()['in']); $this->assertStringStartsWith('3 old tasks', $T($line->id)->title);
        // the lists and the board count the line, not what is in it
        $ids = array_column($this->getJson('/api/tasks?scope=mine')->assertOk()->json('tasks') ?? [], 'id'); $this->assertNotContains($old[3], $ids);
        // everything solved → the line goes away, without a score
        foreach ([3, 4, 5] as $i) \App\Services\TaskEngine::close('FIN_FX_MISSING', ["PKR:2023-0$i"]); \App\Services\TaskLateLine::sweep(); $this->assertSame('CANCELLED', $T($line->id)->status);
    }
}
