<?php

namespace Tests\Feature;

use App\Database\FastConnection;
use App\Database\FastSchema;
use App\Services\CloseService;
use App\Services\NotListed;
use App\Services\RecordService;
use App\Services\ReportService;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Audit 24-12: slow screens ask the database once instead of once per line – and give exactly the same answers as before. */
class SpeedSameAnswerTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    private function queries(callable $fn): array
    {
        $n = 0; $on = true; DB::listen(function () use (&$n, &$on) { if ($on) $n++; }); $r = $fn(); $on = false; return [$r, $n];
    }

    public function test_schema_questions_are_answered_once_and_right(): void
    {
        $c = DB::connection(); $fast = new FastConnection($c->getPdo(), $c->getDatabaseName(), $c->getTablePrefix(), $c->getConfig()); FastSchema::forget();
        $names = array_map(fn ($r) => (string) $r->t, DB::select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_name")); $this->assertGreaterThan(400, count($names));
        $n = 0; $fast->setEventDispatcher(app('events')); DB::getEventDispatcher()->listen(\Illuminate\Database\Events\QueryExecuted::class, function ($e) use (&$n, $fast) { if ($e->connection === $fast) $n++; });
        $s = $fast->getSchemaBuilder();
        foreach ($names as $t) { $this->assertTrue($s->hasTable($t), $t); if (crc32($t) % 9 === 0) $this->assertSame(Schema::getColumnListing($t), $s->getColumnListing($t), $t); }
        $this->assertFalse($s->hasTable('no_such_table_x')); $this->assertFalse($s->hasColumn('t_users', 'no_such_col')); $this->assertTrue($s->hasColumn('t_users', 'login_id')); $this->assertTrue($s->hasColumns('t_users', ['id', 'login_id'])); $this->assertSame([], $s->getColumnListing('no_such_table_x'));
        $this->assertLessThan(12, $n, 'a handful of queries for ' . count($names) . ' tables'); FastSchema::forget();
    }

    public function test_not_listed_reads_the_same_products(): void
    {
        $this->actingAs($this->owner); mt_srand(7); $mp = [1, 2]; $shops = []; foreach ($mp as $m) for ($i = 0; $i < 2; $i++) $shops[] = (object) ['id' => $this->f('t_branches', ['fk_id_ent' => 1, 'iso_branch' => "X$m$i", 'shop_name' => "S$m$i", 'fk_id_marketplace' => $m, 'f_active' => 1]), 'fk_id_marketplace' => $m];
        $ids = [];
        for ($i = 0; $i < 60; $i++) $ids[] = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => "SPD-$i", 'product_name_vendor' => "P$i", 'stock' => mt_rand(0, 3), 'f_active' => mt_rand(0, 5) ? 1 : 0, 'f_out_of_stock' => mt_rand(0, 6) ? 0 : 1, 'f_id_parent' => $i > 20 && mt_rand(0, 2) === 0 ? $ids[mt_rand(0, 9)] : 0]);
        foreach ($ids as $p) for ($k = mt_rand(0, 2); $k > 0; $k--) { $s = $shops[array_rand($shops)]; DB::table('t_product_visibility')->insertOrIgnore(RecordService::fillNotNull('t_product_visibility', ['fk_id_product' => $p, 'fk_id_marketplace' => mt_rand(1, 2), 'visibility_mode' => mt_rand(0, 1) ? 'pool' : 'private', 'fk_id_branch' => mt_rand(0, 1) ? 0 : $s->id])); }
        $any = 0;
        foreach ($shops as $shop) {
            $parents = DB::table('t_product_vendors')->where('fk_id_ent', 1)->where('f_id_parent', '>', 0)->where('f_active', 1)->distinct()->pluck('f_id_parent')->all();
            $old = DB::table('t_product_vendors as p')->where('p.fk_id_ent', 1)->where('p.f_active', 1)->where('p.stock', '>', 0)->where(fn ($w) => $w->whereNull('p.f_out_of_stock')->orWhere('p.f_out_of_stock', 0))->whereNotIn('p.id', $parents ?: [0])->whereNull('p.fk_id_merged_into')
                ->whereExists(fn ($v) => $v->from('t_product_visibility as v')->whereRaw('v.fk_id_product IN (p.id, p.f_id_parent)')->where('v.fk_id_marketplace', $shop->fk_id_marketplace)
                    ->where(fn ($w) => $w->where(fn ($x) => $x->where('v.fk_id_branch', 0)->orWhereNull('v.fk_id_branch'))->where('v.visibility_mode', 'POOL')->orWhere('v.fk_id_branch', $shop->id)))->orderBy('p.id')->pluck('p.id')->map(fn ($x) => (int) $x)->all();
            $new = array_map('intval', array_keys(NotListed::universe(1, $shop))); sort($new); $this->assertSame($old, $new); $any += count($new);
        }
        $this->assertGreaterThan(20, $any, 'the made products are really asked about');
    }

    public function test_the_month_states_are_the_same_as_one_by_one(): void
    {
        $this->actingAs($this->owner); $a = $this->f('t_branches', ['fk_id_ent' => 1, 'iso_branch' => 'XA', 'shop_name' => 'SA', 'f_active' => 1]); $b = $this->f('t_branches', ['fk_id_ent' => 1, 'iso_branch' => 'XB', 'shop_name' => 'SB', 'f_active' => 1]);
        $sale = fn ($s, $d, $st = 'Confirmed', $src = 'active') => $this->f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $s, 'd_order' => $d, 'order_no' => "SPD-$s-$d", 'status' => $st, 'sale_source' => $src]);
        $sale($a, '2025-01-31'); $sale($a, '2025-03-01'); $sale($a, '2025-04-10', 'Cancelled'); $sale($b, '2025-02-28', 'Pending'); $sale($b, '2025-05-05', 'Confirmed', 'history');
        foreach ([[$a, '2025-01', 1, 'SUPERSEDED'], [$a, '2025-01', 2, 'LOCKED'], [$b, '2025-02', 1, 'CHECKED'], [$b, '2025-04', 1, 'SUPERSEDED']] as $i => [$s, $m, $v, $st]) DB::table('aud_runs')->insert(['run_code' => "SPD$i", 'fk_id_ent' => 1, 'fk_id_branch' => $s, 'period_month' => $m, 'version' => $v, 'status' => $st]);
        [$runs, $act] = CloseService::states(1, '2025-01', '2025-06');
        foreach ([$a, $b] as $s) for ($m = '2025-01'; $m <= '2025-06'; $m = date('Y-m', strtotime("$m-01 +1 month"))) {
            $this->assertSame(CloseService::run(1, $s, $m)->id ?? null, $runs["$s|$m"]->id ?? null, "$s $m run");
            $this->assertSame(CloseService::hasActivity(1, $s, "$m-01", date('Y-m-t', strtotime("$m-01"))), isset($act["$s|$m"]), "$s $m activity");
        }
        $this->assertSame('LOCKED', $runs["$a|2025-01"]->status);
    }

    public function test_stock_by_product_report_adds_up_with_few_queries(): void
    {
        $this->actingAs($this->owner); $loc = $this->f('cat_inventory_locations', ['location_name' => 'Spd', 'kind' => 'WAREHOUSE', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1]); $bad = $this->f('cat_inventory_locations', ['location_name' => 'SpdQ', 'kind' => 'WAREHOUSE', 'fk_id_ent' => 1, 'f_sellable' => 0, 'f_active' => 1]); $want = [];
        for ($i = 0; $i < 25; $i++) { $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => sprintf('SPW-%02d', $i), 'product_name_vendor' => "W$i", 'f_active' => 1]);
            StockService::receive(1, [['product' => $p, 'qty' => 5 + $i, 'location' => $loc, 'unit_cost' => 1], ['product' => $p, 'qty' => 2, 'location' => $bad, 'unit_cost' => 1]], 'GRN', 900 + $i);
            if ($i % 3 === 0) $this->f('wh_reservations', ['fk_id_ent' => 1, 'fk_id_product' => $p, 'qty' => 3, 'qty_picked' => 1, 'status' => 'OPEN']);
            $want[sprintf('SPW-%02d', $i)] = [5 + $i, 7 + $i, $i % 3 === 0 ? 2 : 0, StockService::available($p)]; }
        [$r, $n] = $this->queries(fn () => ReportService::run(1, 'wh_sku', date('Y-m-01'), date('Y-m-d')));
        $got = []; foreach ($r['rows'] as $x) { $x = (array) $x; if (isset($want[$x['sku']])) $got[$x['sku']] = [(int) $x['physical'], (int) $x['book'], (int) $x['reserved'], (int) $x['available']]; }
        ksort($got); $this->assertSame($want, $got); $this->assertLessThan(40, $n);
    }

    public function test_a_link_that_runs_a_program_is_refused(): void
    {
        $this->actingAs($this->owner);
        foreach (['javascript:alert(1)', " \tJavaScript :x", 'data:text/html;base64,xx', 'vbscript:x'] as $bad) $this->postJson('/api/record/supplier', ['values' => ['supplier_name' => $bad]])->assertStatus(422);
        $js = (string) file_get_contents(public_path('app/app.js')); $this->assertStringContainsString('This link is not a web address', $js);
    }

    public function test_the_sku_finder_gives_the_same_answer_from_memory(): void
    {
        $this->actingAs($this->owner); $shop = [1 => $this->f('t_branches', ['fk_id_ent' => 1, 'iso_branch' => 'K1', 'shop_name' => 'K1', 'fk_id_marketplace' => 1, 'f_active' => 1]), 2 => $this->f('t_branches', ['fk_id_ent' => 1, 'iso_branch' => 'K2', 'shop_name' => 'K2', 'fk_id_marketplace' => 2, 'f_active' => 1])]; $p = [];
        foreach (['CUP-1', 'Cup-2 ', 'B095XX', 'É-9'] as $k) $p[] = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => $k, 'product_name_vendor' => $k, 'f_active' => 1]);
        foreach ([[1, 0, 'MK-1', null, null], [2, 1, 'mk-1', null, null], [1, 1, 'TWICE', null, null], [1, 2, 'Twice', null, null], [1, 0, 'A1', 'B07KVQY61C', null], [2, 1, 'A2', null, '1005008666351859']] as [$m, $i, $s, $a, $it])
            $this->f('t_product_listings', ['fk_id_ent' => 1, 'fk_id_product' => $p[$i], 'fk_id_branch' => $shop[$m], 'fk_id_marketplace' => $m, 'marketplace_sku' => $s, 'asin' => $a, 'item_id' => $it, 'f_active' => 1]);
        foreach ([[0, 'other-1', 2], [2, 'other-2', 1]] as [$m, $k, $i]) DB::table('mo_sku_aliases')->insert(['fk_id_ent' => 1, 'fk_id_marketplace' => $m, 'kind' => 'SKU', 'alias_key' => $k, 'fk_id_product' => $p[$i], 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $ask = ['MK-1', ' mk-1 ', 'TWICE', 'MON-109-CUP-1', 'mon-109-cup-2', 'MON-109B07KVQY61C109', 'ALX-101C-1005008666351859', 'OTHER-1', 'Other-2', 'CUP-1+CUP-2', 'nothing', '', 'MON-109-MK-1', 'É-9', 'MON-109-É-9', 'MON-109-E-9', 'B07KVQY61C']; $found = 0;
        foreach ([0, 1, 2, 3] as $m) foreach ($ask as $s) { \App\Services\SkuResolver::preload(null); $db = \App\Services\SkuResolver::find(1, $m, $s); \App\Services\SkuResolver::preload(1); $this->assertSame($db, \App\Services\SkuResolver::find(1, $m, $s), "$m $s"); $found += (int) (bool) $db; }
        \App\Services\SkuResolver::preload(null); $this->assertGreaterThan(20, $found);
    }
}
