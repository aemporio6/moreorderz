<?php

namespace Tests\Feature;

use App\Services\Fx;
use App\Services\FxMove;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 27-11 09:33: the deal's rate is locked; the move since then is shown in money (nothing is changed). */
class FxMoveTest extends TestCase
{
    public function test_rate_moved_since_the_deal(): void
    {
        $this->actingAs($this->owner);
        $cny = (int) (DB::table('cat_currency')->where('currency_code', 'CNY')->value('id') ?: DB::table('cat_currency')->insertGetId(RecordService::fillNotNull('cat_currency', ['currency_code' => 'CNY', 'currency_name' => 'Yuan'])));
        Fx::set('CNY', now()->toDateString(), 0.12, 'ECB');
        $po = (int) DB::table('t_src_po')->insertGetId(RecordService::fillNotNull('t_src_po', ['fk_id_ent' => 1, 'po_code' => 'PO-FXM-1', 'po_date' => now()->subDays(30)->toDateString(), 'fk_id_currency' => $cny, 'po_total' => 10000, 'exchange_rate' => 0.10, 'f_active' => 1]));
        DB::table('t_src_payment_terms')->insert(RecordService::fillNotNull('t_src_payment_terms', ['fk_id_ent' => 1, 'fk_id_po' => $po, 'term_no' => 1, 'milestone' => 'BALANCE', 'planned_amount' => 7000, 'paid_amount' => 0, 'remaining_amount' => 7000, 'f_active' => 1]));
        $prod = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'FXM-1', 'product_name_vendor' => 'Fx mug', 'f_active' => 1]));
        DB::table('fin_lots')->insert(RecordService::fillNotNull('fin_lots', ['company_id' => 1, 'sku' => 'FXM-1', 'po_id' => $po, 'received_date' => now()->subDays(5)->toDateString(), 'qty' => 100, 'qty_left' => 50, 'unit_cost_gbp' => 2, 'fk_id_product' => $prod, 'lot_code' => 'L-FXM']));
        DB::table('t_src_investments')->insert(RecordService::fillNotNull('t_src_investments', ['fk_id_ent' => 1, 'invest_code' => 'INV-FXM', 'invest_amount' => 5000, 'fk_id_currency' => $cny, 'exchange_rate' => 0.10, 'base_amount' => 500, 'invest_date' => now()->subDays(30)->toDateString()]));
        $m = FxMove::page(1);
        $p = collect($m['pos'])->firstWhere('code', 'PO-FXM-1'); $this->assertEquals([700.0, 840.0, 140.0, 20.0], [$p['left_deal'], $p['left_today'], $p['move'], $p['pct']]);      // still to pay costs 140 more
        $l = collect($m['lots'])->firstWhere('code', 'L-FXM'); $this->assertEquals([100.0, 120.0, 20.0], [$l['cost'], $l['again'], $l['move']]);
        $i = collect($m['investments'])->firstWhere('code', 'INV-FXM'); $this->assertEquals([500.0, 600.0, 100.0], [$i['was'], $i['is'], $i['move']]);
        $this->assertEquals(0.10, (float) DB::table('t_src_po')->where('id', $po)->value('exchange_rate'), 'the locked rate is untouched');
        $this->assertNotNull($this->getJson('/api/fx')->assertOk()->json('moves.totals'));
    }
}
