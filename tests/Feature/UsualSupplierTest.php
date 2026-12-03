<?php

namespace Tests\Feature;

use App\Services\Learn;
use App\Services\RecordService;
use App\Services\UsualSupplier;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 03-12 19:23 (the system learns): who a product is bought from – suggested, then chosen by itself; a supplier set by hand stays. */
class UsualSupplierTest extends TestCase
{
    public function test_bought_three_times_from_one_supplier_makes_it_the_usual_one(): void
    {
        $sup = fn (string $n) => (int) DB::table('t_src_suppliers')->insertGetId(RecordService::fillNotNull('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_name' => $n, 'f_active' => 1]));
        $a = $sup('Usual Works'); $b = $sup('Other Works');
        $pid = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'US-1', 'product_name_vendor' => 'Usual thing', 'f_active' => 1]));
        DB::table('t_product_vendors')->where('id', $pid)->update(['fk_id_default_supplier' => null]); $p = fn () => DB::table('t_product_vendors')->where('id', $pid)->first();
        $this->assertNull(UsualSupplier::of(1, $pid));
        UsualSupplier::bought(1, $p(), $a); $u = UsualSupplier::of(1, $pid); $this->assertSame([$a, 'Usual Works', false], [$u['supplier'], $u['name'], $u['sure']]); $this->assertNull($p()->fk_id_default_supplier);
        UsualSupplier::bought(1, $p(), $b); UsualSupplier::bought(1, $p(), $a); $this->assertNull($p()->fk_id_default_supplier, 'not yet');
        UsualSupplier::bought(1, $p(), $a); $this->assertSame($a, (int) $p()->fk_id_default_supplier, 'three times the same: it is the usual supplier now');
        $u = UsualSupplier::of(1, $pid); $this->assertSame([$a, true, 'the usual supplier of this product'], [$u['supplier'], $u['sure'], $u['why']]);
        DB::table('t_product_vendors')->where('id', $pid)->update(['fk_id_default_supplier' => $b]); foreach ([1, 2, 3] as $i) UsualSupplier::bought(1, $p(), $a); $this->assertSame($b, (int) $p()->fk_id_default_supplier, 'a supplier set by hand stays');
        $this->actingAs($this->owner); $this->getJson('/api/direct-po/supplier-for?product=' . $pid)->assertOk()->assertJsonPath('usual.supplier', $b);
        $area = collect($this->getJson('/api/learned')->json('areas'))->firstWhere('code', 'po.supplier'); $this->assertSame('Usual Works', collect($area['rows'])->sortByDesc('times')->first()['value']);
    }
}
