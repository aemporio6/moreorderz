<?php

namespace Tests\Feature;

use App\Services\MoneyService as Money;
use App\Services\PriceService;
use App\Services\RecordService;
use App\Services\SalesService as Sales;
use App\Services\ShopMonth;
use App\Services\StockService as Stock;
use App\Services\TaskEngine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Phase 12 (owner 06-12 22:26 / 22:29): the shop month file – papers, rent / handling, ratios and the watch checks for leaks. */
class ShopMonthTest extends TestCase
{
    private int $shop; private int $p; private int $bank; private string $m;

    protected function setUp(): void
    {
        parent::setUp();
        $this->m = date('Y-m', strtotime(date('Y-m-01') . ' -2 month'));
        $f = fn ($t, $d) => DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $mp = $f('cat_marketplaces', ['fk_id_ent' => 1]);
        $this->p = $f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'BOWL-01', 'product_name_vendor' => 'Dog bowl', 'stock' => 0, 'f_active' => 1, 'e_product_type' => 'pool']);
        $bin = $f('cat_inventory_locations', ['location_name' => 'A-A-01', 'kind' => 'BIN', 'fk_id_ent' => 1, 'f_sellable' => 1, 'f_active' => 1, 'pick_seq' => 1]);
        $this->shop = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => 'S1', 'iso_branch' => 'S1', 'shop_name' => 'Shop A', 'f_active' => 1, 'fk_id_main_location' => $bin, 'fulfilment_channel' => 'SELF']);
        Stock::receive(1, [['product' => $this->p, 'qty' => 100, 'location' => $bin, 'unit_cost' => 4.00, 'received_date' => $this->m . '-01']], 'GRN', 1);
        PriceService::set($this->p, $mp, 8, 20.00, $this->m . '-01');
        $this->bank = Money::createBank(1, ['bank_name' => 'Bank One', 'account_label' => 'Main', 'currency' => 'GBP', 'opening_balance' => 100, 'opening_date' => $this->m . '-01']);
        Sales::intake($this->shop, [['order_no' => 'ORD-1', 'd_order' => $this->m . '-05', 'sku' => 'BOWL-01', 'qty' => 1, 'sale_rate' => 20], ['order_no' => 'ORD-2', 'd_order' => $this->m . '-06', 'sku' => 'BOWL-01', 'qty' => 1, 'sale_rate' => 20]]);
        Sales::confirmMonth($this->shop, $this->m, true);
    }

    private function line(string $order, string $type, string $amountType, string $bucket, float $amount): void
    {
        DB::table('fin_settlement_lines')->insert(RecordService::fillNotNull('fin_settlement_lines', ['company_id' => 1, 'branch_id' => $this->shop, 'settlement_id' => 'ST1', 'order_id' => $order, 'transaction_type' => $type, 'amount_type' => $amountType,
            'bucket' => $bucket, 'amount' => $amount, 'currency' => 'GBP', 'posted_date' => $this->m . '-15', 'row_hash' => md5($order . $type . $amountType . $amount . microtime())]));
    }

    private function w(array $p, string $code): array { return collect($p['watch'])->firstWhere('code', $code); }

    public function test_hidden_refund_money_outside_the_books_and_stock_gone_without_a_sale_turn_red_and_open_one_task(): void
    {
        $this->line('ORD-1', 'Order', 'NET_SALES', 'SALE', 20); $this->line('ORD-2', 'Order', 'NET_SALES', 'SALE', 20);
        $p = ShopMonth::page(1, $this->shop, $this->m);
        $this->assertSame([0, 'GREEN', 'GREEN'], [$p['red'], $this->w($p, 'HIDDEN_REFUND')['status'], $this->w($p, 'MONEY_NOT_IN_SALES')['status']]);
        // eBay: the refund sits only in the transaction report – the sale still shows as sold
        $this->line('ORD-1', 'Refund', 'NET_SALES', 'REFUND', -12.5);
        $this->line('ORD-9', 'Order', 'NET_SALES', 'SALE', 30);      // paid for, but not in the sales
        DB::table('t_stock_movements')->insert(['fk_id_product' => $this->p, 'movement_type' => 'adjustment', 'qty_change' => -3, 'stock_after' => 95, 'created_by' => $this->owner->id, 'created_at' => $this->m . '-20 10:00:00', 'fk_id_ent' => 1, 'unit_cost_gbp' => 4, 'notes' => 'count fix']);
        $p = ShopMonth::page(1, $this->shop, $this->m);
        $h = $this->w($p, 'HIDDEN_REFUND');
        $this->assertSame(['RED', 1, 12.5], [$h['status'], $h['count'], $h['amount']]);
        $this->assertStringContainsString('partial refund', $h['lines'][0]['note']);
        $this->assertSame(['RED', 30.0], [$this->w($p, 'MONEY_NOT_IN_SALES')['status'], $this->w($p, 'MONEY_NOT_IN_SALES')['amount']]);
        $s = $this->w($p, 'STOCK_OUT_NO_SALE'); $this->assertSame(['RED', 12.0], [$s['status'], $s['amount']]); $this->assertSame(-3, $s['lines'][0]['qty']);
        $this->assertSame(3, $p['red']); $this->assertEquals(54.5, $p['at_risk']);
        $this->assertTrue(TaskEngine::isOpen('SHOP_WATCH', [$this->shop, $this->m]));
        $this->assertSame(3, (int) DB::table('shop_month_runs')->where('fk_id_branch', $this->shop)->where('period', $this->m)->value('red'));
        // the refund is put on the sale: no longer hidden
        DB::table('t_sales')->where('fk_id_branch', $this->shop)->where('order_no', 'ORD-1')->update(['refund_loss_amount' => 12.5, 'refunded_at' => $this->m . '-16 09:00:00']);
        $this->assertSame('GREEN', $this->w(ShopMonth::page(1, $this->shop, $this->m), 'HIDDEN_REFUND')['status']);
    }

    public function test_papers_rent_handling_ratios_pdf_and_the_api(): void
    {
        Storage::fake('local'); $this->actingAs($this->owner);
        $p = $this->getJson("/api/shop-month/{$this->shop}/{$this->m}")->assertOk()->json();
        $doc = collect($p['docs'])->keyBy('kind');
        $this->assertSame('MISSING', $doc['STORE_SCREENSHOT']['state']); $this->assertSame(40.0, (float) $p['figures']['sales']);
        $this->assertEquals(80.0, collect($p['ratios'])->firstWhere('key', 'gross_margin_pct')['value']);
        $r = $this->post("/api/shop-month/{$this->shop}/{$this->m}/upload", ['kind' => 'STORE_SCREENSHOT', 'file' => UploadedFile::fake()->image('hub.png')], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame('FILE', collect($r['docs'])->firstWhere('kind', 'STORE_SCREENSHOT')['state']);
        $id = (int) DB::table('shop_month_docs')->value('id'); $this->get("/api/shop-month/doc/$id")->assertOk();
        $this->postJson("/api/shop-month/{$this->shop}/{$this->m}/upload", ['kind' => 'NOPE'])->assertStatus(422);
        // rent and handling: set on the shop, booked once as a real expense of the month
        $this->postJson("/api/shop-month/fixed/{$this->shop}", ['monthly_rent' => 50, 'handling_per_order' => 1.5])->assertOk();
        $f = ShopMonth::fixed(1, $this->shop, $this->m); $this->assertSame([50.0, 3.0, 2], [$f['rent']['to_book'], $f['handling']['to_book'], $f['orders']]);
        $this->postJson("/api/shop-month/{$this->shop}/{$this->m}/book", ['code' => 'SHOP_RENT', 'bank' => $this->bank])->assertOk();
        $this->postJson("/api/shop-month/{$this->shop}/{$this->m}/book", ['code' => 'SHOP_RENT', 'bank' => $this->bank])->assertStatus(422);
        $p = $this->getJson("/api/shop-month/{$this->shop}/{$this->m}")->json();
        $this->assertSame(50.0, (float) $p['fixed']['rent']['booked']); $this->assertEqualsWithDelta(50.0, (float) $p['figures']['shop_expenses'], 0.01);
        $this->get("/api/shop-month/{$this->shop}/{$this->m}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $o = $this->getJson('/api/shop-month')->assertOk()->json(); $this->assertNotEmpty($o['shops']);
        $this->assertSame($this->m, $this->getJson("/api/shop-month/history/{$this->shop}")->assertOk()->json('rows.0.month'));
        $titles = array_column($this->getJson('/api/boot')->assertOk()->json('create'), 'title');      // owner 06-12 22:39: what a screen makes is in + Add / Create too
        foreach (['Add a logo (small picture for the text, like an emoji)', 'Add a paper to a shop month file (screenshot, report, bank proof)'] as $t) $this->assertContains($t, $titles);
        $va = $this->makeUser('VA'); $this->actingAs($va); $this->getJson("/api/shop-month/{$this->shop}/{$this->m}")->assertStatus(403);
        $this->assertStringContainsString('pageShopMonth(', (string) file_get_contents(public_path('app/app.js')));
    }
}
