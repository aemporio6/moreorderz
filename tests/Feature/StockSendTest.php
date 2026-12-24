<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\RecordService;
use App\Services\StockSend;
use App\Services\StockSender;
use App\Services\StockService;
use App\Services\TaskEngine;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 24-12 18:17: the stock goes to the marketplaces by itself – tried against a stand-in marketplace. */
class StockSendTest extends TestCase
{
    private int $mp; private int $shop; private int $bin; private object $mall;

    protected function setUp(): void
    {
        parent::setUp(); $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $this->mp = $this->f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'MallX', 'f_active' => 1]);
        $prof = $this->f('mp_profiles', ['fk_id_ent' => 1, 'code' => 'SSP', 'name' => 'Send', 'f_active' => 1, 'stock_sync_mode' => 'FILE', 'stock_buffer_units' => 1, 'oos_action' => 'ZERO']);
        $this->shop = $this->f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $this->mp, 'shop_no' => 'SS1', 'iso_branch' => 'SS1', 'shop_name' => 'Send shop', 'f_active' => 1, 'fk_id_mp_profile' => $prof]);
        $this->bin = $this->f('cat_inventory_locations', ['fk_id_ent' => 1, 'location_name' => 'WH SS', 'kind' => 'WAREHOUSE', 'f_active' => 1, 'f_sellable' => 1]);
        $this->mall = new class implements StockSender {
            public array $got = []; public array $refuse = []; public bool $down = false; public ?array $shows = null; public int $calls = 0;
            public function send(int $shop, array $rows): array { $this->calls++; if ($this->down) throw new \RuntimeException('No answer (503)'); $o = []; foreach ($rows as $r) { if (in_array($r['sku'], $this->refuse, true)) { $o[$r['id']] = 'Unknown SKU'; continue; } $this->got[$r['sku']] = $r['qty']; $o[$r['id']] = null; } return $o; }
            public function read(int $shop, array $listings): ?array { return $this->shows; }
        };
    }

    protected function tearDown(): void { StockSend::$senders = null; parent::tearDown(); }

    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    private function item(string $sku, ?int $stock, ?int $shows = null, array $l = []): array
    {
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => $sku, 'product_name_vendor' => "Thing $sku", 'stock' => 0, 'f_active' => 1, 'e_product_type' => 'pool']);
        if ($stock) StockService::receive(1, [['product' => $p, 'qty' => $stock, 'location' => $this->bin, 'unit_cost' => 1]], 'OPENING', null, ['lot_source' => 'OPENING']);
        return [$p, $this->f('t_product_listings', $l + ['fk_id_ent' => 1, 'fk_id_product' => $p, 'fk_id_branch' => $this->shop, 'fk_id_marketplace' => $this->mp, 'marketplace_sku' => $sku, 'pack_qty' => 1, 'status' => 'ACTIVE', 'f_active' => 1, 'listed_qty' => $shows, 'listed_qty_at' => $shows === null ? null : '2026-01-01 00:00:00'])];
    }

    private function act(array $b, int $code = 200) { return $this->postJson("/api/stock-send/{$this->shop}", $b)->assertStatus($code)->json(); }

    public function test_step_by_step_only_show_five_whole_shop_and_the_stop(): void
    {
        [$a, $la] = $this->item('SS-A', 11, 50); [$b, $lb] = $this->item('SS-B', 5, 4); [, $lc] = $this->item('SS-NEVER', null, 7); [, $ld] = $this->item('SS-DROP', 9, 3, ['fulfilment' => 'DROPSHIP']); $this->item('SS-FBA', 9, 3, ['fulfilment' => 'FBA']);
        $free = $this->f('t_product_listings', ['fk_id_ent' => 1, 'fk_id_branch' => $this->shop, 'fk_id_marketplace' => $this->mp, 'marketplace_sku' => 'SS-FREE', 'pack_qty' => 1, 'status' => 'ACTIVE', 'f_active' => 1, 'listed_qty' => 2]);
        // every shop starts off; nothing is worked out
        $this->assertSame(0, StockSend::runAll()); $o = collect($this->getJson('/api/stock-send')->assertOk()->json('rows'))->firstWhere('shop', $this->shop); $this->assertSame(['OFF', false], [$o['stage'], $o['connected']]);
        // only show: written down once, nothing leaves, no connection needed
        $this->act(['do' => 'STAGE', 'stage' => 'SHOW']); $rows = DB::table('stock_sends')->orderBy('sku')->get(); $this->assertCount(1, $rows, 'B shows 4 and should show 4 (5 less the buffer): right already'); $this->assertSame(['SS-A', 50, 10, 'SHOWN'], [$rows[0]->sku, (int) $rows[0]->old_qty, (int) $rows[0]->qty, $rows[0]->status]); StockSend::runAll(); $this->assertSame(1, DB::table('stock_sends')->count(), 'the same answer is not written twice');
        $d = $this->getJson("/api/stock-send/{$this->shop}")->assertOk()->json(); $st = collect($d['rows'])->pluck('state', 'sku')->all(); $this->assertSame(['SS-A' => 'DOWN', 'SS-FREE' => 'NOT_LINKED', 'SS-NEVER' => 'NO_STOCK', 'SS-DROP' => 'NOT_OURS', 'SS-B' => 'SAME'], $st, 'no product, never any stock, a supplier\'s goods: never touched; FBA is Amazon\'s');
        // no connection: it cannot go further
        $this->assertStringContainsString('not there yet', $this->act(['do' => 'STAGE', 'stage' => 'FEW', 'listings' => [$la]], 422)['message']);
        StockSend::$senders = fn (int $s) => $this->mall;
        $this->assertStringContainsString('five', $this->act(['do' => 'STAGE', 'stage' => 'ON'], 422)['message'], 'never the whole shop before the first try');
        $this->act(['do' => 'STAGE', 'stage' => 'FEW', 'listings' => [$lc]], 422); $this->act(['do' => 'STAGE', 'stage' => 'FEW', 'listings' => []], 422);
        // five listings: only the ticked one goes
        $this->act(['do' => 'STAGE', 'stage' => 'FEW', 'listings' => [$la]]); $this->assertSame(['SS-A' => 10], $this->mall->got);
        StockService::adjust(1, $b, $this->bin, -2, 'Damage'); StockSend::runAll(); $this->assertSame(['SS-A' => 10], $this->mall->got, 'B is not one of the five');
        // the whole shop: the change of B goes, A is not sent again
        $this->act(['do' => 'STAGE', 'stage' => 'ON']); $this->assertSame(['SS-A' => 10, 'SS-B' => 2], $this->mall->got); $c = $this->mall->calls; StockSend::runAll(); $this->assertSame($c, $this->mall->calls, 'nothing changed – the marketplace is not called');
        $l = DB::table('stock_sends')->where('sku', 'SS-B')->where('status', 'SENT')->first(); $this->assertSame([4, 2], [(int) $l->old_qty, (int) $l->qty], 'old and new are kept');
        $this->assertSame('SENT', DB::table('stock_push_queue')->where('fk_id_listing', $lb)->orderByDesc('id')->value('status'), 'Inventory sharing sees it');
        // out of stock: it goes out by itself, so no "upload the file" task
        StockService::adjust(1, $b, $this->bin, -3, 'Damage'); \App\Services\ListingQty::pushZero($b); $this->assertFalse(TaskEngine::isOpen('LIST_OOS_PUSH', [$this->shop])); 
        // STOP: nothing leaves; only the Owner lets it go on
        $this->postJson('/api/stock-send/stop', ['on' => 1])->assertOk(); $this->assertSame(0, StockSend::runAll()); $this->assertSame(2, $this->mall->got['SS-B']);
        $this->postJson('/api/stock-send/stop', ['on' => 0])->assertOk(); $this->assertSame(1, StockSend::runAll()); $this->assertSame(0, $this->mall->got['SS-B']);
        // nobody without the right
        $this->actingAs($this->makeUser('PACKER')); $this->assertContains($this->postJson("/api/stock-send/{$this->shop}", ['do' => 'STAGE', 'stage' => 'OFF'])->status(), [403, 422]);
    }

    public function test_the_brakes_refusals_and_the_nightly_check(): void
    {
        StockSend::$senders = fn (int $s) => $this->mall; $p = []; $l = [];
        for ($i = 1; $i <= 10; $i++) [$p[$i], $l[$i]] = $this->item(sprintf('SB-%02d', $i), 6, 5);
        $this->act(['do' => 'STAGE', 'stage' => 'SHOW']); $this->act(['do' => 'STAGE', 'stage' => 'FEW', 'listings' => [$l[1]]]); StockService::adjust(1, $p[1], $this->bin, -1, 'Damage'); StockSend::runAll(); $this->assertSame(['SB-01' => 4], $this->mall->got); $this->act(['do' => 'STAGE', 'stage' => 'ON']);
        // 5 of 10 would go to 0 at once: it stops itself, sends nothing, a person is told
        for ($i = 2; $i <= 6; $i++) StockService::adjust(1, $p[$i], $this->bin, -6, 'Damage'); StockSend::runAll();
        $this->assertSame(['SB-01' => 4], $this->mall->got); $d = $this->getJson("/api/stock-send/{$this->shop}")->json(); $this->assertSame('5 of 10 listings would go to 0 at once', $d['held']); $this->assertTrue(TaskEngine::isOpen('STOCK_SEND_HELD', [$this->shop]));
        StockSend::runAll(); $this->assertSame(['SB-01' => 4], $this->mall->got, 'it stays stopped');
        $this->assertStringContainsString('5 sent', $this->act(['do' => 'RELEASE'])['message']); $this->assertSame(0, $this->mall->got['SB-04']); $this->assertFalse(TaskEngine::isOpen('STOCK_SEND_HELD', [$this->shop]));
        // refused: three tries (5 and 10 minutes apart), then a task; not tried again and again
        $this->mall->refuse = ['SB-07']; StockService::adjust(1, $p[7], $this->bin, -2, 'Damage'); StockSend::runAll(); $r = fn () => DB::table('stock_sends')->where('sku', 'SB-07')->orderByDesc('id')->first(); $this->assertSame(['WAIT', 1, 'Unknown SKU'], [$r()->status, (int) $r()->tries, $r()->error]);
        $c = $this->mall->calls; StockSend::runAll(); $this->assertSame($c, $this->mall->calls, 'not before 5 minutes'); $this->travel(6)->minutes(); StockSend::runAll(); $this->travel(11)->minutes(); StockSend::runAll();
        $this->assertSame(['FAILED', 3], [$r()->status, (int) $r()->tries]); $this->assertTrue(TaskEngine::isOpen('STOCK_SEND_FAILED', [$this->shop])); $c = $this->mall->calls; StockSend::runAll(); $this->assertSame($c, $this->mall->calls);
        $this->mall->refuse = []; $this->assertStringContainsString('1 sent', $this->act(['do' => 'AGAIN'])['message']); $this->assertSame(3, $this->mall->got['SB-07']); $this->assertFalse(TaskEngine::isOpen('STOCK_SEND_FAILED', [$this->shop]));
        // the marketplace does not answer at all: no line is blamed, it goes when it answers again
        $this->mall->down = true; StockService::adjust(1, $p[8], $this->bin, -1, 'Damage'); StockSend::runAll(); StockSend::runAll(); $this->assertFalse(TaskEngine::isOpen('STOCK_SEND_FAILED', [$this->shop, 'DOWN'])); StockSend::runAll(); $this->assertTrue(TaskEngine::isOpen('STOCK_SEND_FAILED', [$this->shop, 'DOWN']));
        $w = DB::table('stock_sends')->where('sku', 'SB-08')->where('status', 'WAIT')->get(); $this->assertSame([1, 0], [$w->count(), (int) $w[0]->tries]);
        // the newest quantity goes, once
        StockService::adjust(1, $p[8], $this->bin, -1, 'Damage'); $this->mall->down = false; StockSend::runAll(); $this->assertSame(3, $this->mall->got['SB-08']); $this->assertFalse(TaskEngine::isOpen('STOCK_SEND_FAILED', [$this->shop, 'DOWN'])); $this->assertSame(1, DB::table('stock_sends')->where('sku', 'SB-08')->where('status', 'SENT')->count());
        // every night the marketplace is asked: somebody typed 99 there by hand → it is put right
        $this->travel(1)->minutes(); $this->mall->shows = [$l[9] => 99, $l[10] => 5]; unset($this->mall->got['SB-10']); $this->assertSame(1, StockSend::runAll(true)); $this->assertSame(5, $this->mall->got['SB-09']); $this->assertArrayNotHasKey('SB-10', $this->mall->got);
    }

    public function test_a_bundle_goes_by_its_scarcest_part_and_waits_when_a_part_is_unknown(): void
    {
        [$a] = $this->item('SK-A', 9); [$b] = $this->item('SK-B', 5); [$c] = $this->item('SK-C', null); $bun = fn (string $s, array $parts) => tap($this->f('t_product_listings', ['fk_id_ent' => 1, 'fk_id_product' => $a, 'fk_id_branch' => $this->shop, 'fk_id_marketplace' => $this->mp, 'marketplace_sku' => $s, 'pack_qty' => 1, 'f_bundle' => 1, 'status' => 'ACTIVE', 'f_active' => 1]), function ($id) use ($parts) { foreach ($parts as $p => $q) DB::table('t_listing_components')->insert(['fk_id_listing' => $id, 'fk_id_product' => $p, 'qty_per_unit' => $q, 'f_active' => 1]); });
        $bun('SET-1', [$a => 1, $b => 2]); $bun('SET-2', [$a => 1, $c => 1]); $x = collect(StockSend::plan(1, $this->shop))->keyBy('sku');
        $this->assertSame([2, 'FIRST'], [$x['SET-1']['qty'], $x['SET-1']['state']]); $this->assertSame([null, 'NO_STOCK'], [$x['SET-2']['qty'], $x['SET-2']['state']]);
    }
}
