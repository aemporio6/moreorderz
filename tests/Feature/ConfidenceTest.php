<?php

namespace Tests\Feature;

use App\Services\Choices;
use App\Services\Confidence;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 3.1: one confidence scale – sure → by itself, fairly sure → suggested (one press), not sure → asked; every answer teaches it. */
class ConfidenceTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    public function test_the_scale_and_its_settings(): void
    {
        $this->assertSame(['SURE', 'LIKELY', 'ASK'], [Confidence::level(92, 1), Confidence::level(70, 1), Confidence::level(30, 1)]);
        Choices::set('CONF_SURE', '95', 1); $this->assertSame('LIKELY', Confidence::level(92, 1), 'the Owner raised the level');
        Choices::set('CONF_SURE', '101', 1); $this->assertSame('LIKELY', Confidence::level(100, 1), 'never by itself');
    }

    public function test_a_file_with_its_po_number_is_placed_by_itself_and_can_be_undone(): void
    {
        $this->actingAs($this->owner);
        $po = $this->f('t_src_po', ['fk_id_ent' => 1, 'po_number' => 'PO-QA-7731', 'po_code' => 'PO-QA-7731', 'f_active' => 1]);
        $x = $this->postJson('/api/capture', ['text' => 'Commercial invoice for PO-QA-7731, total 410.00 USD'])->assertOk()->json('items.0');
        $this->assertSame('DONE', $x['status'], json_encode($x['proposals']));
        $this->assertStringContainsString('Put by itself', $x['auto']['message']); $this->assertNotEmpty($x['auto']['undo']['id']);
        $s = DB::table('sys_auto_steps')->where('area', 'file')->where('ref_key', 'intake:' . $x['id'])->first();
        $this->assertSame(['SURE', 'AUTO'], [$s->level, $s->result]);
        $this->assertTrue(DB::table('sys_document_links')->where(['entity_id' => $po])->exists());
        $this->assertSame(0, (int) DB::table('sys_learned_choices')->where('context', 'intake')->sum('times'), 'what it did by itself does not teach itself');

        // the Owner wants every step pressed: then it is only suggested, and one press on Automatic steps does it
        Choices::set('CONF_SURE', '101', 1);
        $y = $this->postJson('/api/capture', ['text' => 'Second invoice for PO-QA-7731 total 99.00 USD'])->json('items.0');
        $this->assertSame('NEW', $y['status']); $this->assertSame('LIKELY', $y['proposals'][0]['level']);
        $row = collect($this->getJson('/api/auto-steps?area=file')->assertOk()->json('rows'))->firstWhere('result', 'SUGGESTED');
        $this->assertTrue($row['can_accept']);
        $this->postJson("/api/auto-steps/{$row['id']}/accept")->assertOk();
        $this->assertSame('DONE', DB::table('mo_intake')->where('id', $y['id'])->value('status'));
        $this->assertSame('ACCEPTED', DB::table('sys_auto_steps')->where('id', $row['id'])->value('result'));
        $this->actingAs($this->makeUser('VA'))->getJson('/api/auto-steps')->assertStatus(403);
    }

    public function test_a_guessed_sku_below_sure_waits_for_one_press_and_then_is_remembered(): void
    {
        $this->actingAs($this->owner); \App\Services\Context::set(1, $this->owner->id);
        $mp = 1;
        $shop = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '41', 'shop_name' => 'Conf shop', 'iso_branch' => 'C41', 'f_active' => 1, 'fk_id_marketplace' => $mp]);
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'CONF-LAMP', 'product_name_vendor' => 'Lamp', 'f_active' => 1]);
        $this->f('t_product_listings', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'fk_id_product' => $p, 'item_id' => '1234567890123', 'f_active' => 1]);
        $m = new \ReflectionMethod(\App\Services\SalesImport::class, 'productOf');
        $this->assertNull($m->invoke(null, 1, $mp, 'ZZ-1234567890123-X', '', false), 'an item id inside a SKU is only fairly sure – not linked by itself');
        $s = DB::table('sys_auto_steps')->where('area', 'sku')->first(); $this->assertSame(['LIKELY', 'SUGGESTED'], [$s->level, $s->result]);
        $this->postJson("/api/auto-steps/{$s->id}/accept")->assertOk()->assertJsonPath('message', 'Remembered: ZZ-1234567890123-X = CONF-LAMP from the next import on.');
        $this->assertSame($p, (int) $m->invoke(null, 1, $mp, 'ZZ-1234567890123-X', '', false)->id, 'taught: now found by its alias');
    }

    public function test_a_bank_line_with_two_payments_of_its_amount_gets_the_closest_suggested(): void
    {
        $this->actingAs($this->owner); \App\Services\Context::set(1, $this->owner->id);
        $bank = $this->f('fin_bank_accounts', ['company_id' => 1, 'account_label' => 'Conf bank', 'currency' => 'GBP']);
        $line = $this->f('fin_bank_transactions', ['company_id' => 1, 'bank_account_id' => $bank, 'txn_date' => '2026-11-20', 'amount' => -250, 'amount_gbp' => -250, 'currency' => 'GBP', 'description' => 'TO ACME', 'match_status' => 'UNMATCHED']);
        $near = $this->f('t_src_payments', ['fk_id_ent' => 1, 'payment_code' => 'PAY-NEAR', 'payment_date' => '2026-11-19', 'base_amount' => 250, 'paid_via' => 'BANK', 'status' => 'PAID', 'f_active' => 1]);
        $this->f('t_src_payments', ['fk_id_ent' => 1, 'payment_code' => 'PAY-FAR', 'payment_date' => '2026-11-15', 'base_amount' => 250, 'paid_via' => 'BANK', 'status' => 'PAID', 'f_active' => 1]);
        \App\Services\MoneyService::noteConfidence(1, $bank, 7, 7);
        $s = DB::table('sys_auto_steps')->where('area', 'bank')->where('ref_key', 'line:' . $line)->first();
        $this->assertSame('SUGGESTED', $s->result); $this->assertStringContainsString('PAY-NEAR', $s->reason);
        $this->postJson("/api/auto-steps/{$s->id}/accept")->assertOk();
        $this->assertSame([$line, 'MANUAL'], [(int) DB::table('t_src_payments')->where('id', $near)->value('fk_id_bank_line'), DB::table('fin_bank_transactions')->where('id', $line)->value('match_status')]);
        $this->postJson("/api/auto-steps/{$s->id}/accept")->assertStatus(422);
    }
}
