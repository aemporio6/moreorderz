<?php

namespace Tests\Feature;

use App\Services\Choices;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 3.4: four eyes on every money action – above the limit a second person decides, nobody approves his own. */
class FourEyesTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function pending(string $code) { return DB::table('sys_approvals')->where('action_code', $code)->where('status', 'PENDING')->orderByDesc('id')->first(); }

    public function test_money_typed_on_its_form_waits_above_the_limit_and_is_written_on_yes(): void
    {
        $fin = $this->makeUser('FINANCE'); $mgr = $this->makeUser('MANAGER');
        $before = DB::table('t_src_payments')->count();
        $r = $this->actingAs($fin)->postJson('/api/record/t_src_payments', ['values' => ['paid_via' => 'BANK', 'payment_amount' => 5000, 'exchange_rate' => 1, 'base_amount' => 5000, 'payment_date' => date('Y-m-d')]])->assertOk()->json();
        $this->assertTrue($r['pending']); $this->assertSame($before, DB::table('t_src_payments')->count(), 'nothing is written before the second person');
        $a = $this->pending('FORM_PAYMENT'); $this->assertEquals(5000, $a->amount_gbp);
        $this->assertContains($this->postJson("/api/approvals/{$a->id}", ['approve' => true])->status(), [403, 422]); $this->assertSame('PENDING', DB::table('sys_approvals')->where('id', $a->id)->value('status'));
        $this->actingAs($mgr); \App\Services\Context::set(1, $mgr->id); $mid = \App\Services\Approvals::request(1, 'FORM_EXPENSE', 'fin_expenses', 0, 900, ['form' => 'fin_expenses', 'row' => ['amount' => 900]]);
        $m = DB::table('sys_approvals')->where('id', $mid)->first(); \App\Services\Context::set(null, null); $this->postJson("/api/approvals/{$m->id}", ['approve' => true])->assertStatus(422)->assertJsonPath('message', 'You asked for this yourself – a second person must decide it.');
        $this->actingAs($fin);
        $this->assertNull(collect($this->getJson('/api/today')->json('lines'))->firstWhere('approval', $a->id), 'his own request is not on his Today to approve');
        $this->actingAs($mgr)->postJson("/api/approvals/{$a->id}", ['approve' => true])->assertOk();
        $this->assertSame($before + 1, DB::table('t_src_payments')->count()); $this->assertEquals(5000, DB::table('t_src_payments')->orderByDesc('id')->value('base_amount'));

        // below the limit: written at once; a later change of the amount above it waits (the rest is saved)
        $small = $this->actingAs($fin)->postJson('/api/record/t_src_payments', ['values' => ['paid_via' => 'BANK', 'payment_amount' => 300, 'exchange_rate' => 1, 'base_amount' => 300, 'payment_date' => date('Y-m-d')]])->assertOk()->json();
        $this->assertArrayNotHasKey('pending', $small);
        $ch = $this->postJson("/api/record/t_src_payments/{$small['id']}", ['values' => ['base_amount' => 9000, 'payment_amount' => 9000]])->assertOk()->json();
        $this->assertTrue($ch['pending']); $this->assertEquals(300, DB::table('t_src_payments')->where('id', $small['id'])->value('base_amount'));
        $b = DB::table('sys_approvals')->where('action_code', 'FORM_PAYMENT')->where('status', 'PENDING')->where('requested_by', $fin->id)->orderByDesc('id')->first(); $this->actingAs($mgr)->postJson("/api/approvals/{$b->id}", ['approve' => true])->assertOk();
        $this->assertEquals(9000, DB::table('t_src_payments')->where('id', $small['id'])->value('base_amount'));
    }

    public function test_the_owners_own_as_the_settings_say(): void
    {
        $this->actingAs($this->owner);
        $this->postJson('/api/record/t_src_payments', ['values' => ['paid_via' => 'BANK', 'payment_amount' => 7000, 'exchange_rate' => 1, 'base_amount' => 7000]])->assertOk()->assertJsonMissing(['pending' => true]);
        Choices::set('FOUR_EYES_OWNER', 'ABOVE', 1);
        $this->postJson('/api/record/t_src_payments', ['values' => ['paid_via' => 'BANK', 'payment_amount' => 7000, 'exchange_rate' => 1, 'base_amount' => 7000]])->assertOk()->assertJsonPath('pending', true);
        $a = $this->pending('FORM_PAYMENT'); $this->postJson("/api/approvals/{$a->id}", ['approve' => true])->assertStatus(422);
        $this->actingAs($this->makeUser('MANAGER'))->postJson("/api/approvals/{$a->id}", ['approve' => true])->assertOk();
    }

    public function test_bank_line_said_by_hand_lot_cost_and_stock_value_wait_above_the_limit(): void
    {
        $fin = $this->makeUser('FINANCE'); $mgr = $this->makeUser('MANAGER');
        $bank = $this->f('fin_bank_accounts', ['company_id' => 1, 'account_label' => 'FE bank', 'currency' => 'GBP']);
        $line = $this->f('fin_bank_transactions', ['bank_txn_id' => 'FE-1', 'company_id' => 1, 'bank_account_id' => $bank, 'txn_date' => date('Y-m-d'), 'amount' => -1500, 'amount_gbp' => -1500, 'currency' => 'GBP', 'description' => 'BIG OUT', 'match_status' => 'UNMATCHED']);
        $cat = (string) DB::table('fin_categories')->where('f_active', 1)->whereIn('direction', ['OUT', 'BOTH'])->whereNotIn('code', ['IMPORT_FREIGHT', 'IMPORT_DUTY'])->where('profit_role', 'FIXED')->value('code');
        $this->actingAs($fin)->postJson("/api/bank-lines/$line/categorise", ['category' => $cat])->assertOk()->assertJsonPath('status', 'WAITING');
        $this->assertSame('UNMATCHED', DB::table('fin_bank_transactions')->where('id', $line)->value('match_status'));
        $a = $this->pending('BANK_CATEGORY'); $this->actingAs($mgr)->postJson("/api/approvals/{$a->id}", ['approve' => true])->assertOk();
        $this->assertNotSame('UNMATCHED', DB::table('fin_bank_transactions')->where('id', $line)->value('match_status'), 'booked on the yes');

        $wh = $this->f('cat_inventory_locations', ['location_name' => 'FE WH', 'kind' => 'WAREHOUSE', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1]);
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'FE-1', 'product_name_vendor' => 'FE', 'f_active' => 1]);
        \App\Services\Context::set(1, $this->owner->id); \App\Services\StockService::receive(1, [['product' => $p, 'qty' => 40, 'location' => $wh, 'unit_cost' => 50]], 'OPENING', null, ['lot_source' => 'OPENING']);
        $lot = (int) DB::table('fin_lots')->where('fk_id_product', $p)->value('id');
        $this->actingAs($this->owner)->postJson("/api/stock/lots/$lot/cost", ['cost' => 80, 'reason' => 'owner corrects'])->assertOk();      // the Owner (default): at once
        $this->actingAs($this->makeUser('ACCOUNTANT'));
        $res = $this->postJson("/api/stock/lots/$lot/cost", ['cost' => 10, 'reason' => 'supplier invoice']);
        if ($res->status() !== 403) { $res->assertOk()->assertJsonPath('status', 'WAITING'); $this->assertEquals(80, DB::table('fin_lots')->where('id', $lot)->value('unit_cost_gbp')); }
        $wu = $this->makeUser('WAREHOUSE');
        $this->actingAs($wu)->postJson('/api/stock/adjust', ['product' => $p, 'location' => $wh, 'qty' => -12, 'reason' => 'broken in the shelf'])->assertOk()->assertJsonPath('status', 'WAITING');      // 12 × 80 = 960 above 500
        $this->assertSame(40, \App\Services\StockService::balance($p, $wh), 'stock does not move before the yes');
    }

    public function test_the_list_of_money_actions_shows_every_guard(): void
    {
        $c = $this->actingAs($this->makeUser('VA'))->getJson('/api/four-eyes')->assertOk()->json();
        $this->assertSame('nobody approves his own', $c['self']);
        $what = array_column($c['rows'], 'what');
        foreach (['Supplier payment typed on its form', 'Expense typed on its form', 'Credit note typed on its form', 'Refund typed on its form', 'Bank line said by hand (money out)', 'Lot cost changed / lot voided', 'Partner withdrawal'] as $w) $this->assertContains($w, $what);
    }
}
