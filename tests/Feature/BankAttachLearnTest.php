<?php

namespace Tests\Feature;

use App\Services\BankAttach;
use App\Services\BankCodes;
use App\Services\Learn;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 03-12 19:23: a bank account is left as it is or attached to brands / companies / people (several); the system learns in one place. */
class BankAttachLearnTest extends TestCase
{
    public function test_attach_several_leave_and_a_bank_account_without_a_person(): void
    {
        $bank = (int) DB::table('cat_banks')->insertGetId(RecordService::fillNotNull('cat_banks', ['bank_name' => 'Zed Bank', 'f_active' => 1]));
        $person = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Attach', 'sur_name' => 'Holder', 'account_code' => 'AT9']));
        $mk = fn (int $acc) => (int) DB::table('t_account_banks')->insertGetId(RecordService::fillNotNull('t_account_banks', ['fk_id_account' => $acc, 'fk_bank_id' => $bank, 'account_no' => '1234' . random_int(1000, 9999), 'f_active' => 1]));
        $a = $mk($person); $orphan = $mk(99999901); $b2 = $mk($person);
        DB::table('t_account_banks')->whereIn('id', [$a, $orphan, $b2])->update(['bank_code' => null, 'fk_id_company_house' => null]);
        $brand = (int) DB::table('cat_brands')->insertGetId(RecordService::fillNotNull('cat_brands', ['fk_id_ent' => 1, 'brand_name' => 'Attach Brand', 'f_active' => 1]));
        $co = [(int) DB::table('cat_company_house')->insertGetId(RecordService::fillNotNull('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Attach Co One', 'f_active' => 1])), (int) DB::table('cat_company_house')->insertGetId(RecordService::fillNotNull('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Attach Co Two', 'f_active' => 1]))];

        BankCodes::fill(1);
        $this->assertSame('AT9-ZED1', DB::table('t_account_banks')->where('id', $a)->value('bank_code')); $this->assertSame('B-ZED1', DB::table('t_account_banks')->where('id', $orphan)->value('bank_code'), 'no person is made up – its code is the bank alone');
        $this->actingAs($this->owner);
        $row = collect($this->getJson('/api/owner-options')->assertOk()->json('banks'))->firstWhere('id', $orphan); $this->assertSame(['no person', true, 'LEFT'], [$row['holder'], $row['no_person'], $row['state']], 'it simply stays as it is – nothing is asked');

        $this->postJson("/api/owner-options/bank/$orphan/attach", ['brands' => [$brand], 'companies' => $co, 'persons' => [$person]])->assertOk();
        $this->assertSame(4, DB::table('t_account_bank_links')->where('fk_id_bank', $orphan)->count()); $this->assertSame($co[0], (int) DB::table('t_account_banks')->where('id', $orphan)->value('fk_id_company_house'), 'the one-company field follows the first company');
        $this->postJson("/api/owner-options/bank/$orphan/attach", ['brands' => [$brand]])->assertOk(); $this->assertSame(1, DB::table('t_account_bank_links')->where('fk_id_bank', $orphan)->count()); $this->assertNull(DB::table('t_account_banks')->where('id', $orphan)->value('fk_id_company_house'));
        $this->postJson("/api/owner-options/bank/$orphan/attach", ['brands' => [99999]])->assertStatus(422);
        $this->postJson("/api/owner-options/bank/$a/attach", ['leave' => true])->assertOk();
        $banks = collect($this->getJson('/api/owner-options')->json('banks'))->keyBy('id');
        $this->assertSame(['ATTACHED', 'LEFT', 'OPEN'], [$banks[$orphan]['state'], $banks[$a]['state'], $banks[$b2]['state']]); $this->assertSame('Attach Brand', $banks[$orphan]['links'][0]['name']);
        // learned: the brand was chosen twice for accounts of this bank → suggested for the next one of the same bank
        $this->assertSame("BRAND:$brand", $banks[$b2]['suggest'][0]['value']); $this->assertSame(2, $banks[$b2]['suggest'][0]['times']);
        $this->postJson("/api/owner-options/bank/$b2/code", ['code' => 'ZB-9'])->assertOk(); $this->postJson("/api/owner-options/bank/$orphan/code", ['code' => 'NOPERSON-1'])->assertOk();
        $this->actingAs($this->makeUser('MANAGER'))->postJson("/api/owner-options/bank/$a/attach", ['leave' => true])->assertStatus(403);
    }

    public function test_learning_suggests_then_does_it_by_itself_and_has_one_place(): void
    {
        Learn::note(1, 'amazon.brand', 'Zed  Leaves', '7'); $this->assertFalse(Learn::suggest(1, 'amazon.brand', 'zed leaves')[0]['auto']); $this->assertNull(Learn::auto(1, 'amazon.brand', 'ZED LEAVES'));
        Learn::note(1, 'amazon.brand', 'zed leaves', '7'); Learn::note(1, 'amazon.brand', 'Zed Leaves', '7'); Learn::note(1, 'amazon.brand', 'Zed Leaves', '8');
        $this->assertSame('7', Learn::auto(1, 'amazon.brand', 'Zed Leaves'), 'after 3 times it is done by itself');
        Learn::note(1, 'amazon.brand', 'Zed Leaves', '8'); $this->assertNull(Learn::auto(1, 'amazon.brand', 'Zed Leaves'), 'two answers about as often: keep asking');
        $this->actingAs($this->owner); $p = $this->getJson('/api/learned')->assertOk()->json();
        $area = collect($p['areas'])->firstWhere('code', 'amazon.brand'); $this->assertSame('Amazon reports', $area['area']); $row = collect($area['rows'])->firstWhere('times', 3); $this->assertSame('AUTO', $row['state']);
        $this->postJson('/api/learned/' . $row['id'], ['action' => 'off'])->assertOk(); $this->assertSame('8', Learn::suggest(1, 'amazon.brand', 'Zed Leaves')[0]['value'], 'a line switched off is not suggested');
        $this->postJson('/api/learned/' . $row['id'], ['action' => 'forget'])->assertOk(); $this->assertSame(0, DB::table('sys_learned_choices')->where('id', $row['id'])->count());
        $this->actingAs($this->makeUser('MANAGER'))->getJson('/api/learned')->assertStatus(403);
    }
    public function test_a_dropdown_filled_the_same_way_fills_itself_for_that_person(): void
    {
        $this->actingAs($this->owner); $f = collect(\App\Services\Registry::fields('t_product_vendor'))->firstWhere('field_name', 'cost_method'); $this->assertTrue(Learn::pickable($f));
        $prod = collect(\App\Services\Registry::fields('t_product_vendor'))->first(fn ($x) => str_starts_with((string) $x['source'], 'table:t_')); if ($prod) $this->assertFalse(Learn::pickable($prod), 'a record (supplier, product…) is never a learned default');
        $opt = (string) \App\Services\Registry::options($f, 1)[0][0]; $col = $f['column_name'];
        $this->assertArrayNotHasKey('cost_method', collect($this->getJson('/api/form/t_product_vendor')->assertOk()->json('sections'))->flatMap(fn ($s) => $s['fields'])->filter(fn ($x) => str_contains((string) ($x['default_why'] ?? ''), 'learned'))->keyBy('name')->all());
        foreach ([1, 2, 3] as $i) Learn::notePicks('t_product_vendor', ['cost_method' => $opt]);
        $d = $this->getJson('/api/form/t_product_vendor')->assertOk()->json(); $this->assertSame($opt, (string) $d['blank'][$col]);
        $this->assertStringContainsString('learned', collect($d['sections'])->flatMap(fn ($s) => $s['fields'])->firstWhere('name', 'cost_method')['default_why']);
        $row = collect(collect($this->getJson('/api/learned')->json('areas'))->firstWhere('code', 'pick')['rows'])->firstWhere('key', 'cost_method'); $this->assertSame(['AUTO', 3], [$row['state'], $row['times']]);
        $this->actingAs($this->makeUser('MANAGER')); $this->assertNotSame($opt, (string) ($this->getJson('/api/form/t_product_vendor')->json('blank')[$col] ?? ''), 'another person keeps his own habits');
    }
}
