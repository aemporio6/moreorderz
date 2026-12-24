<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\Perm;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Audit 24-12 (A07): what a person may not open he may not change – by shop and by company, on the one save of every form. */
class SaveScopeTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function saveAs(object $u, string $url, array $v) { app('auth')->forgetGuards(); Perm::flush(); Context::set(null, null); return $this->actingAs($u)->withSession(['ent' => $u->fk_id_ent])->postJson($url, ['values' => $v]); }

    public function test_a_person_of_one_shop_changes_only_his_own_shops_records(): void
    {
        $a = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '701', 'shop_name' => 'Shop A', 'iso_branch' => 'QA', 'f_active' => 1]); $b = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '702', 'shop_name' => 'Shop B', 'iso_branch' => 'QB', 'f_active' => 1]);
        $sale = fn (int $shop, string $no) => $this->f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'order_no' => $no, 'sku' => 'X', 'qty' => 1, 'total_amount' => 9, 'd_order' => '2026-10-05']);
        $mine = $sale($a, 'OWN-1'); $other = $sale($b, 'OTHER-1'); $qty = fn (int $id) => (int) DB::table('t_sales')->where('id', $id)->value('qty');
        foreach (['MANAGER', 'VA', 'TL'] as $role) {
            $u = $this->makeUser($role); Perm::setScope($u->id, 'SHOP', [$a], $this->owner->id);
            $this->saveAs($u, "/api/record/sale_line/$other", ['qty' => 5])->assertStatus(404); $this->assertSame(1, $qty($other), "$role: the other shop's sale stays as it was");
            $this->saveAs($u, "/api/record/sale_line/$mine", ['fk_id_branch' => $b])->assertStatus(403); $this->assertSame($a, (int) DB::table('t_sales')->where('id', $mine)->value('fk_id_branch'), "$role: his sale is not moved to another shop");
        }
        $this->saveAs($u, "/api/record/sale_line/$mine", ['qty' => 2])->assertOk(); $this->assertSame(2, $qty($mine), 'his own shop: saved as before');
        $this->saveAs($this->owner, "/api/record/sale_line/$other", ['qty' => 3])->assertOk(); $this->assertSame(3, $qty($other), 'the Owner saves every shop');
        $all = $this->makeUser('MANAGER'); $this->saveAs($all, "/api/record/sale_line/$other", ['qty' => 4])->assertOk(); $this->assertSame(4, $qty($other), 'a Manager with no shop limit saves every shop of his company');
    }

    public function test_a_person_of_another_company_changes_nothing_here(): void
    {
        DB::table('t_enterprise')->insertOrIgnore(['id' => 2, 'fk_id_module' => 0, 'iso_ent' => 'TW2', 'ent_name' => 'Second Ltd', 'ent_address' => 'x', 'f_active' => 1, 'ent_short' => 'TW2']);
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'SC-1', 'product_name_vendor' => 'Bowl', 'f_active' => 1]); $name = fn () => DB::table('t_product_vendors')->where('id', $p)->value('product_name_vendor');
        foreach (['MANAGER', 'VA'] as $role) { $this->saveAs($this->makeUser($role, 2), "/api/record/t_product_vendor/$p", ['product_name_vendor' => 'Changed'])->assertStatus(404); $this->assertSame('Bowl', $name(), $role); }
        $va = $this->makeUser('VA'); $mk = $this->saveAs($va, '/api/record/t_product_vendor', ['sku_vendor' => 'SC-2', 'product_name_vendor' => 'New', 'min_level' => 0])->assertOk()->json('id'); $this->saveAs($va, "/api/record/t_product_vendor/$mk", ['product_name_vendor' => 'New bowl'])->assertOk();      // what he has just made he may finish
        $own = $this->makeUser('MANAGER'); $this->saveAs($own, "/api/record/t_product_vendor/$p", ['product_name_vendor' => 'Dog bowl'])->assertOk(); $this->assertSame('Dog bowl', $name());
        $this->saveAs($own, "/api/record/t_product_vendor/$p", ['fk_id_ent' => 2, 'product_name_vendor' => 'Away']); $this->assertSame([1, 'Dog bowl'], [(int) DB::table('t_product_vendors')->where('id', $p)->value('fk_id_ent'), $name()] , 'a record is not sent to a company that is not his');
    }
}
