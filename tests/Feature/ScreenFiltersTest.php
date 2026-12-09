<?php

namespace Tests\Feature;

use App\Services\RecordService;
use App\Services\Registry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 14.1: every list gets its top filters from the back end – each dropdown / tick box of its form, live values with counts; hide / order kept for everybody. */
class ScreenFiltersTest extends TestCase
{
    public function test_a_list_gets_its_filters_from_the_back_end(): void
    {
        $this->actingAs($this->owner);
        foreach (['A' => 'Alpha', 'B' => 'Beta'] as $code => $n) DB::table('cat_currency')->updateOrInsert(['currency_code' => 'Z' . $code . 'X'], RecordService::fillNotNull('cat_currency', ['currency_code' => 'Z' . $code . 'X', 'currency_name' => $n, 'f_active' => $code === 'A' ? 1 : 0]));
        $form = DB::table('sys_registry')->where('table_name', 'cat_currency')->value('form_key');
        $this->assertNotNull($form);
        $d = $this->getJson("/api/list/$form/filters")->assertOk()->json();
        $keys = array_column($d['filters'], 'key'); $this->assertContains('f_active', $keys, json_encode($keys));
        $act = collect($d['filters'])->firstWhere('key', 'f_active'); $this->assertContains('Yes', array_column($act['options'], 1));
        // several values at once
        $l = $this->getJson("/api/list/$form?filter[f_active][]=0&filter[f_active][]=1&q=Z")->assertOk()->json(); $this->assertGreaterThanOrEqual(2, $l['total']);
        $one = $this->getJson("/api/list/$form?filter[f_active][]=0&q=ZBX")->assertOk()->json(); $this->assertSame(1, $one['total']);
        // hidden for everybody, kept in the back end
        $this->postJson('/api/screen-filters', ['screen' => "list:$form", 'key' => 'f_active', 'active' => 0])->assertOk();
        $this->assertNotContains('f_active', array_column($this->getJson("/api/list/$form/filters")->json('filters'), 'key'));
        $this->assertSame(0, (int) DB::table('sys_screen_filters')->where('screen', "list:$form")->where('fkey', 'f_active')->value('f_active'));
        $va = $this->makeUser('VA'); $this->actingAs($va); $this->postJson('/api/screen-filters', ['screen' => "list:$form", 'key' => 'f_active', 'active' => 1])->assertStatus(403);
        $this->assertStringContainsString('async function lfBar(', (string) file_get_contents(public_path('app/app.js')));
        // listings: related filters from the back end (brand, supplier, owner, stock, price, date …) narrow the list
        $this->actingAs($this->owner); \App\Services\Context::set(1, $this->owner->id);
        $mk = fn ($t, $d) => DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $br = $mk('cat_brands', ['fk_id_ent' => 1, Registry::labelColumn('cat_brands') => 'FiltBrand']);
        $pa = $mk('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'SF-A', 'product_name_vendor' => 'A', 'f_active' => 1, 'fk_id_brand' => $br, 'stock' => 5]);
        $pb = $mk('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'SF-B', 'product_name_vendor' => 'B', 'f_active' => 1, 'stock' => 0]);
        foreach ([[$pa, 8], [$pb, 60]] as [$pid, $price]) $mk('t_product_listings', ['fk_id_ent' => 1, 'fk_id_product' => $pid, 'marketplace_sku' => 'SFL-' . $pid, 'price' => $price, 'f_active' => 1]);
        $lf = collect($this->getJson('/api/list/listing/filters')->assertOk()->json('filters'))->keyBy('key');
        foreach (['v_brand', 'v_stock', 'v_price', 'v_listed'] as $k) $this->assertTrue($lf->has($k), $k);
        $one = fn ($qs) => array_column($this->getJson('/api/list/listing?q=SFL&' . $qs)->assertOk()->json('rows'), 'marketplace_sku');
        $this->assertSame(['SFL-' . $pa], $one("filter[v_brand][]=$br"));
        $this->assertSame(['SFL-' . $pb], $one('filter[v_stock][]=out'));
        $this->assertSame(['SFL-' . $pb], $one('filter[v_price][]=50-100'));
        // the whole system: every list with a date / amount box gets "when" and "how much" filters by itself
        $ex = RecordService::formOfTable('fin_expenses'); $keys = array_column($this->getJson("/api/list/$ex/filters")->assertOk()->json('filters'), 'key');
        $this->assertNotEmpty(preg_grep('/^d_/', $keys), json_encode($keys)); $this->assertNotEmpty(preg_grep('/^a_/', $keys));
        $dk = array_values(preg_grep('/^d_/', $keys))[0]; $this->getJson("/api/list/$ex?filter[$dk][]=30&filter[$dk][]=none")->assertOk();
    }

    public function test_suppliers_get_open_po_last_po_and_products_filters(): void
    {
        $this->actingAs($this->owner); $sf = RecordService::formOfTable('t_src_suppliers');
        $sup = fn (string $n) => (int) DB::table('t_src_suppliers')->insertGetId(RecordService::fillNotNull('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_name' => $n, 'supplier_code' => strtoupper($n), 'f_active' => 1]));
        $a = $sup('ZSA'); $b = $sup('ZSB'); $c = $sup('ZSC');
        $po = fn (int $s, string $st, string $d) => DB::table('t_src_po')->insert(RecordService::fillNotNull('t_src_po', ['fk_id_ent' => 1, 'fk_id_supplier' => $s, 'status' => $st, 'po_date' => $d, 'f_active' => 1]));
        $po($a, 'CONFIRMED', date('Y-m-d', strtotime('-10 days'))); $po($b, 'RECEIVED', date('Y-m-d', strtotime('-200 days')));
        DB::table('t_product_vendors')->insert(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'ZS-1', 'product_name_vendor' => 'Thing', 'f_active' => 1, 'fk_id_default_supplier' => $c]));
        $keys = array_column($this->getJson("/api/list/$sf/filters")->assertOk()->json('filters'), 'label', 'key');
        $this->assertSame(['Open POs', 'Last PO', 'Products'], [$keys['v_openpo'] ?? null, $keys['v_lastpo'] ?? null, $keys['v_products'] ?? null]);
        $names = fn (string $qs) => array_column($this->getJson("/api/list/$sf?q=ZS&$qs")->assertOk()->json('rows'), 'supplier_name');
        $this->assertSame(['ZSA'], $names('filter[v_openpo][]=yes'));
        $this->assertEqualsCanonicalizing(['ZSB', 'ZSC'], $names('filter[v_openpo][]=no'));
        $this->assertSame(['ZSB'], $names('filter[v_lastpo][]=365'));
        $this->assertSame(['ZSC'], $names('filter[v_lastpo][]=never&filter[v_products][]=yes'));
    }
}
