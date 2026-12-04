<?php

namespace Tests\Feature;

use App\Services\Ask;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 5.1: ask in words – understood in English and Roman Urdu, answered with the tool's own figures, only reads, rights respected. */
class AskTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    public function test_the_words_are_understood(): void
    {
        $cases = ['What should I order this week?' => 'order', 'kya mangwana hai?' => 'order', 'which products are running out' => 'order', 'Why did eKatcher profit fall?' => 'profit',
            'nuksan kyun hua' => 'profit', 'sales this month' => 'sales', 'november ki bikri' => 'sales', 'How much cash in the next weeks?' => 'cash', 'stock of DEMO-BOWL' => 'stock',
            'what orders are late' => 'send', 'What should I do today?' => 'today', 'any alarms?' => 'alarms', 'is everything all right?' => 'checks', 'what do you suggest' => 'decide', 'hello there' => null];
        foreach ($cases as $q => $want) $this->assertSame($want, Ask::intent($q), $q);
        $p = Ask::period('profit last month'); $this->assertSame(date('Y-m-01', strtotime('first day of last month')), $p['from']); $this->assertSame(date('Y-m-01', strtotime('first day of -2 month')), $p['prev_from']);
        $this->assertSame('this week', Ask::period('order this week')['label']);
    }

    public function test_why_profit_fell_is_answered_from_the_figures_and_nothing_is_changed(): void
    {
        $this->actingAs($this->owner);
        $shop = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '71', 'shop_name' => 'eKatcher', 'iso_branch' => 'EK71', 'f_active' => 1, 'fk_id_marketplace' => 1]);
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'ASK-1', 'product_name_vendor' => 'Ask lamp', 'f_active' => 1]);
        $sale = fn (string $d, float $v, string $no) => $this->f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'fk_id_marketplace' => 1, 'fk_product_id' => $p, 'order_no' => $no, 'sku' => 'ASK-1', 'sale_source' => 'active', 'status' => 'Confirmed', 'd_order' => $d, 'qty' => 1, 'total_amount' => $v, 'total_amount_gbp' => $v]);
        $before = date('Y-m-10', strtotime('first day of -2 month')); $last = date('Y-m-10', strtotime('first day of last month'));
        $sale($before, 100, 'ASK-O1'); $sale($before, 100, 'ASK-O2'); $sale($last, 60, 'ASK-O3');
        $pos = DB::table('t_src_po')->count(); $audit = DB::table('sys_audit_log')->count();

        $a = $this->postJson('/api/ask', ['q' => 'Why did eKatcher profit fall last month?'])->assertOk()->json();
        $this->assertSame('profit', $a['intent']); $this->assertTrue($a['reads_only']);
        $this->assertStringContainsString('Profit of eKatcher last month: 60.00', $a['title']);
        $this->assertStringContainsString('down 140.00', $a['title']);
        $this->assertStringStartsWith('Sales: took 140.00', $a['lines'][0]['text']);
        $this->assertStringContainsString('The biggest reason: sales: took 140.00', $a['note']);
        $this->assertStringContainsString('ASK-1', collect($a['lines'])->pluck('text')->implode(' | '));
        $this->assertStringContainsString('#/profit?by=product', $a['actions'][0]['url']);

        $s = $this->postJson('/api/ask', ['q' => 'stock of ASK-1'])->assertOk()->json();
        $this->assertSame('stock', $s['intent']); $this->assertStringContainsString('ASK-1 · Ask lamp: 0 units', $s['title']);
        $x = $this->postJson('/api/ask', ['q' => 'who painted the moon'])->assertOk()->json();
        $this->assertSame('search', $x['intent']); $this->assertNotEmpty($x['examples']);

        $this->assertSame($pos, DB::table('t_src_po')->count()); $this->assertSame($audit, DB::table('sys_audit_log')->count(), 'asking never writes a record');
        $this->assertSame(3, DB::table('sys_ask_log')->count()); $this->assertSame(1, DB::table('sys_ask_log')->where('answered', 0)->count(), 'the not-understood question is kept to teach it');
        $this->assertCount(3, $this->getJson('/api/ask')->assertOk()->json('recent'));
    }

    public function test_what_to_order_comes_from_the_order_board_and_money_needs_the_right(): void
    {
        $this->actingAs($this->owner);
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'ASK-ORD', 'product_name_vendor' => 'Order me', 'f_active' => 1, 'icc_status' => 'RED', 'icc_run_at' => now(), 'icc_order_qty' => 120, 'icc_stock_out' => date('Y-m-d', strtotime('+3 days'))]);
        $a = $this->postJson('/api/ask', ['q' => 'kya mangwana hai?'])->assertOk()->json();
        $this->assertSame('order', $a['intent']); $this->assertSame('1 product to order', $a['title']);
        $this->assertSame('Order 120 × ASK-ORD · Order me', $a['lines'][0]['text']);
        $this->assertSame('#/direct-po?product=' . $p . '&qty=120', $a['lines'][0]['link']);

        $w = $this->makeUser('WAREHOUSE'); $this->actingAs($w);
        $this->assertSame('This answer needs the money right', $this->postJson('/api/ask', ['q' => 'why did profit fall'])->json('title'));
        $this->assertSame('This answer needs the money right', $this->postJson('/api/ask', ['q' => 'how much cash'])->json('title'));
        $o = $this->postJson('/api/ask', ['q' => 'what should I order'])->json();
        $this->assertFalse(collect($o['figures'])->contains('label', 'Cash needed'), 'no money figure without the money right');
    }
}
