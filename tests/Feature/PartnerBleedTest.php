<?php

namespace Tests\Feature;

use App\Services\PartnerCapital;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 23-12 23:00: profit, bleeding and expenses by month, account, product and stock – nothing twice, to the penny, and never in a partner's capital. */
class PartnerBleedTest extends TestCase
{
    private int $v;

    private function world(): void
    {
        $this->actingAs($this->owner); $a = (int) DB::table('t_account')->insertGetId(\App\Services\RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Alpha', 'sur_name' => 'Test', 'f_active' => 1]));
        $this->v = $this->postJson('/api/partner-capital/venture', ['name' => 'Shops', 'start' => '2025-12-31'])->assertOk()->json('id');
        $this->postJson('/api/partner-capital/event', ['venture_id' => $this->v, 'party_id' => $a, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 300, 'source' => 'SNAPSHOT'])->assertOk();
        foreach (['Shop T' => ['2026-01' => -40, '2026-02' => 100.10], 'Shop A' => ['2026-02' => 50]] as $n => $ms) foreach ($ms as $m => $x) $this->postJson('/api/partner-capital/people/do/figure', ['account' => $n, 'month' => $m, 'profit' => $x])->assertOk();
        foreach ([['Rent', 10, 'COUNTED'], ['Labels', 5.05, 'ADD'], ['Seen', 7, 'NOTE']] as [$i, $x, $s]) $this->postJson('/api/partner-capital/people/do/cost', ['venture_id' => $this->v, 'item' => $i, 'type' => 'Other', 'amount' => $x, 'account' => 'Shop T', 'from' => '2026-02', 'to' => '2026-02', 'state' => $s])->assertOk();
        $this->go('loss', ['rows' => [['kind' => 'Refunds & returns', 'account' => 'Shop T', 'month' => '2026-02', 'amount' => 20.01, 'state' => 'COUNTED', 'ref' => 'r1'], ['kind' => 'Money got back', 'account' => 'Shop T', 'month' => '2026-02', 'amount' => -4, 'state' => 'COUNTED'],
            ['side' => 'EXPENSE', 'kind' => 'Ads', 'account' => 'Shop A', 'month' => '2026-02', 'amount' => 30, 'state' => 'COUNTED'], ['kind' => 'Written off', 'month' => '2026-02', 'from' => '2026-01', 'product' => 'Brush', 'group' => 'Home', 'units' => 6, 'amount' => 9, 'state' => 'NOTE']]])->assertOk();
    }
    private function go(string $w, array $d) { return $this->postJson("/api/partner-capital/bleeding/$w", $d); }
    private function see(array $f = []): array { return $this->getJson('/api/partner-capital/bleeding?' . http_build_query($f))->assertOk()->json(); }

    public function test_earned_minus_expenses_minus_bleeding_is_the_profit_left(): void
    {
        $this->world(); $x = $this->see(['by' => 'account']); $t = collect($x['rows'])->keyBy('key')['Shop T'];
        $this->assertSame([6010, 1000, 1601, 400, 505, 700], [$t['figure'], $t['exp_in'], $t['loss_in'], $t['back'], $t['after'], $t['note']]);
        $this->assertSame([6010 + 1000 + 1601, 6010 - 505], [$t['before'], $t['left']]); $this->assertSame($t['left'], $t['before'] - $t['exp_in'] - $t['after'] - $t['loss_in']);
        foreach (['month', 'account', 'month_account'] as $by) { $y = $this->see(['by' => $by]); foreach (['before', 'left', 'loss_in', 'note'] as $k) $this->assertSame($y['total'][$k], array_sum(array_column($y['rows'], $k)), "$by $k"); }
        $this->assertSame(['2026-01', '2026-02', '2026-01 – 2026-02'], array_column($this->see()['rows'], 'key'), 'the line of two months stands last');
        $feb = $this->see(['from' => '2026-02', 'to' => '2026-02']); $this->assertSame(1, $feb['left_out'], 'the line of Jan – Feb is not put into February'); $this->assertSame([], $feb['stock']);
        $this->assertSame([['Brush', 6, 900]], array_map(fn ($s) => [$s['product'], $s['units'], $s['amount']], $x['stock'])); $this->assertSame(['Shop A'], array_column($this->see(['by' => 'account', 'accounts' => 'Shop A'])['rows'], 'key'));
        $this->assertSame(30000, PartnerCapital::compute(1)['total'], 'nobody\'s capital moved');
    }

    /** Owner 24-12 00:14: a salary that is inside the written team expense is shown, but not counted beside it. */
    public function test_a_salary_inside_the_written_expense_is_not_counted_twice(): void
    {
        $this->world(); $was = $this->see()['total']; $who = $this->postJson('/api/partner-capital/people/do/person', ['name' => 'Karim'])->json('id');
        $this->postJson('/api/partner-capital/people/do/rule', ['person_id' => $who, 'venture_id' => $this->v, 'accounts' => ['Shop T'], 'fixed' => 6.67, 'from' => '2026-01', 'to' => '2026-02', 'state' => 'COUNTED'])->assertOk(); $now = $this->see()['total'];
        $this->assertSame($was['exp_in'] + 667, $now['exp_in'], 'January has no written expense: it counts there; February has one: it is a part of it'); $this->assertSame($was['left'], $now['left']);
        $this->assertSame(1334, collect($this->getJson('/api/partner-capital/people')->json('lines'))->where('of', 'PAY')->sum('amount'));
    }

    public function test_products_and_the_rest_add_up_to_the_accounts(): void
    {
        $this->world(); $row = ['account' => 'Shop T', 'month' => '2026-02', 'product' => 'Brush', 'group' => 'Home', 'units' => 3, 'sales' => 60, 'fees' => 10, 'goods' => 12.5, 'ads' => 5, 'post' => 3.3, 'lost' => 1.1, 'ref' => 'p1'];
        $this->go('item', $row)->assertOk(); $this->go('item', $row)->assertOk(); $this->go('item', ['product' => 'Soap', 'sales' => 1, 'goods' => 9, 'ref' => 'p2'] + $row)->assertOk();
        $x = $this->see(['by' => 'product']); $this->assertSame(['Soap', 'Brush'], array_column($x['products'], 'product'), 'the loss first'); $this->assertSame(2810, $x['products'][1]['profit']); $this->assertSame(1, $x['product_total']['losing_n']);
        $this->assertSame($x['total']['left'], $x['product_total']['profit'] + $x['not_split']); $this->assertCount(1, $this->see(['by' => 'group'])['products']); $this->assertSame(['Soap'], array_column($this->see(['q' => 'soap'])['products'], 'product'));
        $this->go('item', ['sales' => 70] + $row)->assertOk(); $this->assertSame(3810, collect($this->see()['products'])->firstWhere('product', 'Brush')['profit'], 'a newer figure replaces the old line');
        $id = collect($this->see()['lines'])->firstWhere('kind', 'Written off')['id']; $this->go('out-loss', ['ids' => [$id], 'why' => ''])->assertStatus(422); $this->go('out-loss', ['ids' => [$id], 'why' => 'wrong'])->assertOk(); $this->assertSame([], $this->see()['stock']);
        $this->assertNotNull(DB::table('pc_losses')->where('id', $id)->value('out_at'), 'kept in the history');
    }

    public function test_the_tool_brings_its_own_products_and_only_owner_and_finance_see_it(): void
    {
        $this->world(); $this->go('pull', ['from' => '2026-01', 'to' => '2026-02'])->assertOk(); $this->go('loss', ['kind' => '', 'month' => '2026-02', 'amount' => 1])->assertStatus(422); $this->go('loss', ['kind' => 'Other loss', 'month' => 'x', 'amount' => 1])->assertStatus(422);
        foreach (['VA' => 403, 'MANAGER' => 403, 'FINANCE' => 200] as $role => $st) { $this->actingAs($this->makeUser($role)); $this->getJson('/api/partner-capital/bleeding')->assertStatus($st); $this->go('loss', ['kind' => 'Other loss', 'month' => '2026-02', 'amount' => 1])->assertStatus($st); }
    }

    /** Owner 24-12 03:16: dollars were taken for pounds – a line in another currency is turned into pounds by the rate of its month, and shows how. */
    public function test_dollars_are_never_taken_for_pounds(): void
    {
        $this->world(); $L = fn (array $x) => $x + ['side' => 'EXPENSE', 'kind' => 'Ads', 'account' => 'Shop T', 'month' => '2026-02', 'state' => 'COUNTED'];
        $this->go('loss', $L(['cur' => 'USD', 'amount' => 100]))->assertStatus(422); $this->go('loss', $L(['cur' => 'XXX', 'amount' => 100, 'per_gbp' => 2]))->assertStatus(422); $this->go('loss', $L(['cur' => 'USD', 'amount' => 100, 'per_gbp' => -1]))->assertStatus(422);
        $this->go('rate', ['cur' => 'USD', 'month' => '2026-02', 'per_gbp' => 1.25, 'source' => 'made up'])->assertOk(); $this->go('rate', ['cur' => 'CAD', 'month' => '2026-02', 'per_gbp' => 2])->assertOk(); $b = $this->see()['total'];
        $this->go('loss', $L(['cur' => 'USD', 'amount' => 100, 'ref' => 'u']))->assertOk(); $this->go('loss', $L(['cur' => 'USD', 'amount' => 100, 'ref' => 'u']))->assertOk(); $this->go('loss', $L(['cur' => 'CAD', 'amount' => 50, 'ref' => 'c']))->assertOk(); $this->go('loss', $L(['cur' => 'USD', 'amount' => 30, 'per_gbp' => 1.5, 'ref' => 'own']))->assertOk(); $this->go('loss', $L(['amount' => 7, 'ref' => 'g']))->assertOk();
        $x = $this->see(); $this->assertSame(8000 + 2500 + 2000 + 700, $x['total']['exp_in'] - $b['exp_in']); $this->assertSame($b['left'], $x['total']['left'], 'the profit itself is not changed'); $u = collect($x['lines'])->where('cur', 'USD')->firstWhere('foreign', 10000); $this->assertSame([8000, 1.25], [$u['amount'], (float) $u['per']]);
        $fx = collect($x['fx'])->keyBy('cur'); $this->assertSame([13000, 10000, 2], [$fx['USD']['foreign'], $fx['USD']['gbp'], $fx['USD']['n']]); $this->assertSame([5000, 2500], [$fx['CAD']['foreign'], $fx['CAD']['gbp']]);
        $this->go('rate', ['cur' => 'USD', 'month' => '2026-02', 'per_gbp' => 2])->assertOk()->assertJsonFragment(['message' => '1 rate(s) saved, 1 line(s) worked out again.']); $this->assertSame(5000 + 2500 + 2000 + 700, $this->see()['total']['exp_in'] - $b['exp_in'], 'the line with its own rate stays');
        $this->go('item', ['account' => 'Shop T', 'month' => '2026-02', 'product' => 'Dollar mug', 'units' => 1, 'cur' => 'USD', 'sales' => 20, 'fees' => 4])->assertOk(); $this->assertSame(800, collect($this->see()['products'])->firstWhere('product', 'Dollar mug')['profit']); $this->assertSame(1, DB::table('pc_losses')->whereNotNull('out_at')->where('out_why', 'like', '%rate%')->count(), 'the old line is in the history');
    }

    /** Owner 23-12 23:45: one file with every line and total, so another tool can be given exactly the same. */
    public function test_everything_goes_into_one_file_and_every_total_adds_up(): void
    {
        $this->world(); $who = $this->postJson('/api/partner-capital/people/do/person', ['name' => 'Karim'])->json('id');
        $this->postJson('/api/partner-capital/people/do/rule', ['person_id' => $who, 'venture_id' => $this->v, 'accounts' => ['Shop T'], 'pct' => 25, 'from' => '2026-02', 'fixed' => 3.33, 'state' => 'ADD'])->assertOk(); $this->postJson('/api/partner-capital/people/do/book', [])->assertOk();
        $r = $this->get('/api/partner-capital/export')->assertOk(); $t = tempnam(sys_get_temp_dir(), 'x') . '.xlsx'; file_put_contents($t, $r->getContent()); $b = \PhpOffice\PhpSpreadsheet\IOFactory::load($t); @unlink($t); $k = $b->getSheetByName('Checks'); $seen = [];
        for ($i = 2; $i <= $k->getHighestRow(); $i++) { $n = $k->getCell("A$i")->getValue(); $seen[$n] = [$k->getCell("C$i")->getValue(), $k->getCell("D$i")->getValue()]; if ($k->getCell("F$i")->getValue() !== null) $this->assertEquals(0, $k->getCell("F$i")->getCalculatedValue(), "row $i $n"); }
        $lines = collect($this->getJson('/api/partner-capital/people')->json('lines')); $off = $lines->where('state', 'ADD')->sum('amount'); $this->assertGreaterThan(0, $off);
        $this->assertEquals($off / 100, $seen['Taken off here'][1]); $this->assertEquals(PartnerCapital::compute(1)['total'] / 100, $seen['Partners\' capital'][1]); $this->assertEquals(30000 - $off, PartnerCapital::compute(1)['total']);
        $this->assertSame([DB::table('pc_losses')->count(), $lines->count()], [$seen['Bleeding'][0], $seen['Pay and expenses'][0]]);
        $this->actingAs($this->makeUser('MANAGER')); $this->get('/api/partner-capital/export')->assertStatus(403);
    }
}
