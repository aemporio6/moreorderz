<?php

namespace Tests\Feature;

use App\Services\FamilyGroup;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 03-12: products of one family standing alone go under one parent by their SKU code – and apart again. */
class FamilyGroupTest extends TestCase
{
    private function p(string $sku, array $x = []): int { return (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', $x + ['fk_id_ent' => 1, 'SKU_VENDOR' => $sku, 'product_name_vendor' => 'Silicone Brush Set ' . $sku, 'f_active' => 1, 'f_parent' => 1])); }

    public function test_the_family_code_comes_from_the_sku_only(): void
    {
        $this->assertSame(['ZQ', ['Black', '3pcs']], FamilyGroup::key('ZQ - Black - 3pcs'));
        $this->assertSame(['ZQ - Dehum Bag', ['1pcs']], FamilyGroup::key('ZQ - Dehum Bag - 1pcs'));
        $this->assertSame(['FBA-TOILET-BRUSH-BLK', ['2']], FamilyGroup::key('FBA-TOILET-BRUSH-BLK-2'));
        $this->assertNull(FamilyGroup::key('107-1272'), 'numbers only is no family'); $this->assertNull(FamilyGroup::key('VAL-FBA-TOILET-BRUSH-SM')); $this->assertNull(FamilyGroup::key('PLAIN')); $this->assertNull(FamilyGroup::key('105-1014-A'), 'a number in the middle is the product, not a variation');
    }

    public function test_group_under_an_existing_parent_or_a_new_one_and_apart_again(): void
    {
        $par = $this->p('ZQ-Parent- list', ['f_parent' => 2]); $a = $this->p('ZQ - Black - 3pcs'); $b = $this->p('ZQ - Sky Blue - 2pcs'); $other = $this->p('ZQ - Grey - 1', ['fk_id_brand' => 99991]);
        $r1 = $this->p('ZQR - White - 1pcs'); $r2 = $this->p('ZQR - White - 2pcs'); $single = $this->p('ZQP - Grey - 1');
        $s = collect(FamilyGroup::suggest(1))->keyBy('code');
        $this->assertSame([$par, [$a, $b]], [$s['ZQ']['parent']['id'], array_column($s['ZQ']['members'], 'id')], 'another brand stays out'); $this->assertSame('ZQR-Parent', $s['ZQR']['new_parent_sku']); $this->assertArrayNotHasKey('ZQP', $s->all());
        $dry = FamilyGroup::group(1, 'ZQR', null, true); $this->assertTrue($dry['dry_run']); $this->assertSame(1, (int) DB::table('t_product_vendors')->where('id', $r1)->value('f_parent'), 'a dry run writes nothing');
        $g = FamilyGroup::group(1, 'ZQ', null); $this->assertSame([$par, false], [$g['parent'], $g['made_parent']]);
        $this->assertSame([[3, $par], [3, $par], [1, 0]], array_map(fn ($id) => [(int) ($x = DB::table('t_product_vendors')->where('id', $id)->first())->f_parent, (int) $x->f_id_parent], [$a, $b, $other]));
        $g2 = FamilyGroup::group(1, 'ZQR', null); $np = DB::table('t_product_vendors')->where('id', $g2['parent'])->first();
        $this->assertSame(['ZQR-Parent', 2, 0, true], [$np->SKU_VENDOR, (int) $np->f_parent, (int) $np->stock, $g2['made_parent']]); $this->assertSame($g2['parent'], (int) DB::table('t_product_vendors')->where('id', $r2)->value('f_id_parent'));
        $this->assertEmpty(array_filter(FamilyGroup::suggest(1), fn ($f) => in_array($f['code'], ['ZQ', 'ZQR'], true)), 'nothing left to group');
        $u = FamilyGroup::ungroup(1, $g2['parent'], $g2['children'], null); $this->assertTrue($u['parent_off']); $this->assertSame([1, 0], [(int) DB::table('t_product_vendors')->where('id', $r1)->value('f_parent'), (int) DB::table('t_product_vendors')->where('id', $g2['parent'])->value('f_active')]);
        $u2 = FamilyGroup::ungroup(1, $par, [$a], null); $this->assertFalse($u2['parent_off']); $this->assertSame(1, (int) DB::table('t_product_vendors')->where('id', $par)->value('f_active'), 'a parent that was there stays');
    }

    public function test_the_screen_lists_and_groups(): void
    {
        $this->p('ZQS - Black - 1pcs'); $this->p('ZQS - Black - 2pcs'); $u = $this->owner;
        $d = $this->actingAs($u)->getJson('/api/inventory/families')->assertOk()->json(); $this->assertContains('ZQS', array_column($d['families'], 'code'));
        $this->actingAs($u)->postJson('/api/inventory/families/group', ['code' => 'ZQS'])->assertOk()->assertJsonPath('made_parent', true);
        $this->actingAs($u)->postJson('/api/inventory/families/group', ['code' => 'ZQS'])->assertStatus(422);
    }
}
