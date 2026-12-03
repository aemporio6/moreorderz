<?php

namespace Tests\Feature;

use App\Services\BankCodes;
use App\Services\PersonTree;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 03-12 23:55: person 116 → companies 116-C1, 116-C2 → their banks 116-C1-BANK1; one page shows everything under one person. */
class PersonTreeTest extends TestCase
{
    public function test_company_and_bank_codes_hang_on_the_person_and_the_tree_shows_everything(): void
    {
        $f = fn ($t, $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $p = $f('t_account', ['fk_id_ent' => 1, 'first_name' => 'Ahmad', 'sur_name' => 'Tree', 'account_code' => '716']); $q = $f('t_account', ['fk_id_ent' => 1, 'first_name' => 'Other', 'sur_name' => 'Director', 'account_code' => '717']);
        $c1 = $f('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Tree One Ltd', 'fk_director_1' => $p, 'director_1_share' => 100, 'f_active' => 1]);
        $c2 = $f('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Tree Two Ltd', 'fk_director_1' => $q, 'director_1_share' => 40, 'fk_director_2' => $p, 'director_2_share' => 60, 'f_active' => 1]);
        $c3 = $f('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Other Ltd', 'fk_director_1' => $q, 'director_1_share' => 70, 'fk_director_2' => $p, 'director_2_share' => 30, 'f_active' => 1]);
        DB::table('cat_company_house')->whereIn('id', [$c1, $c2, $c3])->update(['company_code' => null, 'f_external' => 0]);
        $this->assertSame(3, PersonTree::fill(1)); $this->assertSame(0, PersonTree::fill(1));
        $this->assertSame(['716-C1', '716-C2', '717-C1'], array_map(fn ($id) => DB::table('cat_company_house')->where('id', $id)->value('company_code'), [$c1, $c2, $c3]), 'the company hangs under the director with the largest share');
        $bank = $f('cat_banks', ['bank_name' => 'Tree Bank', 'f_active' => 1]);
        $own = $f('t_account_banks', ['fk_id_account' => $p, 'fk_bank_id' => $bank, 'account_no' => '11112222', 'f_active' => 1]); $co = $f('t_account_banks', ['fk_id_account' => $p, 'fk_bank_id' => $bank, 'account_no' => '33334444', 'f_active' => 1]); $old = $f('t_account_banks', ['fk_id_account' => $p, 'fk_bank_id' => $bank, 'account_no' => '55556666', 'f_active' => 1]);
        DB::table('t_account_banks')->whereIn('id', [$own, $co, $old])->update(['bank_code' => null, 'fk_id_company_house' => null]); DB::table('t_account_banks')->where('id', $co)->update(['fk_id_company_house' => $c1]); DB::table('t_account_banks')->where('id', $old)->update(['fk_id_company_house' => $c1, 'bank_code' => 'OLD-7']);
        BankCodes::fill(1);
        $this->assertSame(['716-TREE1', '716-C1-TREE1', 'OLD-7'], array_map(fn ($id) => DB::table('t_account_banks')->where('id', $id)->value('bank_code'), [$own, $co, $old]), 'a code already given is not changed by itself');
        $brand = $f('cat_brands', ['fk_id_ent' => 1, 'brand_name' => 'Tree Brand', 'fk_id_company_house' => $c1, 'f_active' => 1]);
        $shop = $f('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'Tree Shop', 'fk_id_company' => $c1, 'f_active' => 1, 'iso_branch' => 'T' . random_int(100, 999)]);

        $this->actingAs($this->owner); $t = $this->getJson("/api/person-tree/$p")->assertOk()->json();
        $this->assertSame(['716', ['companies' => 3, 'banks' => 3, 'brands' => 1, 'shops' => 1]], [$t['person']['code'], $t['counts']]);
        $one = collect($t['companies'])->firstWhere('code', '716-C1'); $this->assertSame([100.0, true, 2, 'Tree Brand', 'Tree Shop'], [(float) $one['share'], $one['main'], count($one['banks']), $one['brands'][0]['name'], $one['shops'][0]['name']]);
        $this->assertFalse(collect($t['companies'])->firstWhere('code', '717-C1')['main']); $this->assertSame('716-TREE1', $t['banks'][0]['code']);
        $this->assertTrue(collect($one['banks'])->firstWhere('code', 'OLD-7')['recode']);
        $this->postJson('/api/person-tree/set', ['bank' => $old])->assertOk(); $this->assertSame('716-C1-TREE2', DB::table('t_account_banks')->where('id', $old)->value('bank_code'));
        foreach (['716' => $p, '716-c2' => $p, '717-C1' => $q] as $code => $who) $this->assertSame($who, $this->getJson('/api/person-tree?code=' . $code)->assertOk()->json('person.id'), "the code $code leads to its person");
        $this->getJson('/api/person-tree?code=NOPE-1')->assertStatus(404);
        $l = collect($this->getJson('/api/person-tree?q=716')->assertOk()->json('rows')); $this->assertSame([$p, 3, 3], [$l[0]['id'], $l[0]['companies'], $l[0]['banks']]);
        $this->postJson('/api/person-tree/set', ['company' => $c3, 'code' => '716-C1'])->assertStatus(422); $this->postJson('/api/person-tree/set', ['company' => $c3, 'code' => '717-main'])->assertOk(); $this->assertSame('717-MAIN', DB::table('cat_company_house')->where('id', $c3)->value('company_code'));
        $this->assertContains("#/person-tree/$p", array_column($this->getJson('/api/page/' . RecordService::formOfTable('cat_company_house') . "/$c1")->assertOk()->json('parents'), 'url'));
        $this->actingAs($this->makeUser('MANAGER'))->postJson('/api/person-tree/set', ['bank' => $own])->assertStatus(403);
    }
}
