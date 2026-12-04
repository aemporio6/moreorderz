<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 1.6: Undo right after an action – a saved form, a file put on a record, units moved; only by who did it, only if nothing changed since. */
class UndoTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    public function test_a_change_and_a_new_record_are_taken_back_and_only_while_safe(): void
    {
        $this->actingAs($this->owner);
        $new = $this->postJson('/api/record/t_product_vendor', ['values' => ['sku_vendor' => 'UNDO-NEW', 'product_name_vendor' => 'Undo new', 'min_level' => 0]])->assertOk()->json();
        $this->assertNotEmpty($new['undo']['id'], 'a new record offers Undo'); $this->assertStringContainsString('UNDO-NEW', $new['undo']['label']);
        $this->postJson('/api/undo/' . $new['undo']['id'])->assertOk();
        $this->assertSame(0, (int) DB::table('t_product_vendors')->where('id', $new['id'])->value('f_active'), 'a new record is switched off');
        $this->postJson('/api/undo/' . $new['undo']['id'])->assertStatus(422)->assertJsonPath('message', 'This was already undone.');

        $id = $this->postJson('/api/record/t_product_vendor', ['values' => ['sku_vendor' => 'UNDO-CH', 'product_name_vendor' => 'Before', 'min_level' => 0]])->assertOk()->json('id');
        $u1 = $this->postJson("/api/record/t_product_vendor/$id", ['values' => ['product_name_vendor' => 'After']])->assertOk()->json('undo');
        $this->assertNotNull($u1, 'a change offers Undo');
        $va = $this->makeUser('VA');
        $this->actingAs($va)->postJson('/api/undo/' . $u1['id'])->assertStatus(422)->assertJsonPath('message', 'Only the person who did it can undo it.');
        $this->actingAs($this->owner)->postJson('/api/undo/' . $u1['id'])->assertOk();
        $this->assertSame('Before', DB::table('t_product_vendors')->where('id', $id)->value('product_name_vendor'), 'the old value is back');
        $this->assertSame('Undo of the change of ' . substr((string) DB::table('sys_audit_log')->where('table_name', 't_product_vendors')->where('record_id', $id)->where('action', 'UPDATE')->orderBy('id')->value('created_at'), 11, 5), DB::table('sys_audit_log')->where('table_name', 't_product_vendors')->where('record_id', $id)->orderByDesc('id')->value('reason'), 'the undo is in the history');

        $u2 = $this->postJson("/api/record/t_product_vendor/$id", ['values' => ['product_name_vendor' => 'Second']])->json('undo');
        $this->postJson("/api/record/t_product_vendor/$id", ['values' => ['product_name_vendor' => 'Third']])->assertOk();
        $this->postJson('/api/undo/' . $u2['id'])->assertStatus(422);
        $this->assertSame('Third', DB::table('t_product_vendors')->where('id', $id)->value('product_name_vendor'), 'a later change is never overwritten');
        $u3 = $this->postJson("/api/record/t_product_vendor/$id", ['values' => ['product_name_vendor' => 'Fourth']])->json('undo');
        DB::table('sys_undo')->where('id', $u3['id'])->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/undo/' . $u3['id'])->assertStatus(422);

        $l = collect($this->getJson('/api/undo')->assertOk()->json('rows'));
        $this->assertSame('undone', $l->firstWhere('id', $u1['id'])['state']); $this->assertSame('expired', $l->firstWhere('id', $u3['id'])['state']);
        $this->assertEmpty($this->actingAs($va)->getJson('/api/undo')->json('rows'), 'each person sees only his own actions');
    }

    public function test_what_cannot_be_undone_says_so_before(): void
    {
        $this->actingAs($this->owner);
        $this->assertNull($this->getJson('/api/form/t_product_vendor')->assertOk()->json('undo_note.new'));
        $key = RecordService::formOfTable('fin_fx_rates'); $this->assertNotNull($key);
        $this->assertStringContainsString('cannot be undone', $this->getJson("/api/form/$key")->assertOk()->json('undo_note.new'));
    }

    public function test_a_move_is_moved_back_and_a_file_comes_off_the_record(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $a = $this->f('cat_inventory_locations', ['location_name' => 'Undo A', 'kind' => 'WAREHOUSE', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1]);
        $b = $this->f('cat_inventory_locations', ['location_name' => 'Undo B', 'kind' => 'WAREHOUSE', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1]);
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'UNDO-MV', 'product_name_vendor' => 'Mover', 'f_active' => 1]);
        \App\Services\StockService::receive(1, [['product' => $p, 'qty' => 10, 'location' => $a, 'unit_cost' => 2]], 'OPENING', null, ['lot_source' => 'OPENING']);
        $u = $this->postJson("/api/inventory/$p/transfer", ['from' => $a, 'to' => $b, 'qty' => 4])->assertOk()->json('undo');
        $this->assertStringContainsString('Moved 4 × UNDO-MV from Undo A to Undo B', $u['label']);
        $this->assertSame(4, \App\Services\StockService::balance($p, $b));
        $this->postJson('/api/undo/' . $u['id'])->assertOk();
        $this->assertSame([10, 0], [\App\Services\StockService::balance($p, $a), \App\Services\StockService::balance($p, $b)], 'the units are back');

        $in = $this->f('mo_intake', ['fk_id_ent' => 1, 'user_id' => $this->owner->id, 'name' => 'invoice.pdf', 'status' => 'NEW', 'created_at' => now()]);
        $r = \App\Services\Intake::decide(1, $in, ['action' => 'attach', 'entity' => 't_product_vendor', 'entity_id' => $p], $this->owner);
        $this->assertTrue(DB::table('sys_document_links')->where(['fk_id_document' => $r['document'], 'entity_id' => $p])->exists());
        $this->postJson('/api/undo/' . $r['undo']['id'])->assertOk();
        $this->assertFalse(DB::table('sys_document_links')->where(['fk_id_document' => $r['document'], 'entity_id' => $p])->exists(), 'taken off the record');
        $this->assertSame('NEW', DB::table('mo_intake')->where('id', $in)->value('status'), 'it waits again under To place');
    }
}
