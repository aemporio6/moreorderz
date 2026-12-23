<?php

namespace Tests\Feature;

use App\Services\PartnerCapital as PC;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 20-12: partner capital by ventures – turnover is not capital; profit by capital × days; joins bring a share of the pool capital; FIXED %; every split to the penny. */
class PartnerCapitalTest extends TestCase
{
    private function party(string $first): int
    {
        return (int) DB::table('t_account')->insertGetId(\App\Services\RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => $first, 'sur_name' => 'Test', 'f_active' => 1]));
    }

    public function test_largest_remainder_split_adds_to_the_penny(): void
    {
        $this->assertSame(['a' => 501, 'b' => 300, 'c' => 200], PC::split(1001, ['a' => 50, 'b' => 30, 'c' => 20]));
        $this->assertSame(['a' => -34, 'b' => -33, 'c' => -33], PC::split(-100, ['a' => 1, 'b' => 1, 'c' => 1]));
        $this->assertSame(1000, array_sum(PC::split(1000, ['x' => 1, 'y' => 1, 'z' => 1])));
    }

    public function test_the_pool_ventures_joins_and_whose_money_ran_from_which_date(): void
    {
        $this->actingAs($this->owner); $a = $this->party('Alpha'); $b = $this->party('Bravo'); $c = $this->party('Charlie');
        $pool = $this->postJson('/api/partner-capital/venture', ['name' => 'Pool', 'method' => 'CAPITAL', 'start' => '2025-12-31'])->assertOk()->json('id');
        $tik = $this->postJson('/api/partner-capital/venture', ['name' => 'TikTok', 'parent_id' => $pool, 'method' => 'CAPITAL', 'start' => '2026-03-01'])->assertOk()->json('id');
        $amz = $this->postJson('/api/partner-capital/venture', ['name' => 'Amazon', 'method' => 'FIXED', 'start' => '2026-01-01'])->assertOk()->json('id');
        $ev = fn (array $d) => $this->postJson('/api/partner-capital/event', $d + ['source' => 'SNAPSHOT'])->assertOk()->json('id');
        $ev(['venture_id' => $pool, 'party_id' => $a, 'kind' => 'OPEN', 'date' => '2026-01-01', 'amount' => 17000]);
        $ev(['venture_id' => $pool, 'party_id' => $b, 'kind' => 'OPEN', 'date' => '2026-01-01', 'amount' => 38055]);
        // a typed-by-hand figure needs its reason
        $this->postJson('/api/partner-capital/event', ['venture_id' => $pool, 'party_id' => $a, 'kind' => 'IN', 'date' => '2026-01-05', 'amount' => 10, 'source' => 'MANUAL'])->assertStatus(422);
        $ev(['venture_id' => $pool, 'kind' => 'PROFIT', 'date' => '2026-01-15', 'amount' => 1000]);
        $r = PC::compute(1)['rows'][$pool];
        $this->assertSame([30878, 69122], [$r[$a]['2026-01']['profit'], $r[$b]['2026-01']['profit']], '17,000 : 38,055 of the whole month');
        // the pool's cash ran out; from 15 Feb Alpha's money paid the buying → from that date his capital and share grow
        $ev(['venture_id' => $pool, 'party_id' => $a, 'kind' => 'IN', 'date' => '2026-02-15', 'amount' => 5000]);
        $ev(['venture_id' => $pool, 'kind' => 'PROFIT', 'date' => '2026-02-28', 'amount' => 2000]);
        $r = PC::compute(1)['rows'][$pool];
        $capA = 1700000 + 30878; $capB = 3805500 + 69122; $wA = $capA * 14 + ($capA + 500000) * 14; $wB = $capB * 28;
        $this->assertSame(PC::split(200000, [$a => $wA, $b => $wB]), [$a => $r[$a]['2026-02']['profit'], $b => $r[$b]['2026-02']['profit']]);
        $this->assertGreaterThan(round(200000 * $capA / ($capA + $capB)), $r[$a]['2026-02']['profit'], 'his share grew from the day his money ran');
        // Alpha joins TikTok with half of his pool capital on 1 March; Bravo joins with a quarter on 16 March
        $this->postJson('/api/partner-capital/member', ['venture_id' => $tik, 'party_ids' => [$a], 'from' => '2026-03-01', 'join_pct' => 50])->assertOk();
        $this->postJson('/api/partner-capital/member', ['venture_id' => $tik, 'party_ids' => [$b], 'from' => '2026-03-16', 'join_pct' => 25])->assertOk();
        $ev(['venture_id' => $tik, 'kind' => 'PROFIT', 'date' => '2026-03-31', 'amount' => 600]);
        $x = PC::compute(1); $poolA = $x['rows'][$pool][$a]['2026-03']; $tikA = $x['rows'][$tik][$a]['2026-03']; $tikB = $x['rows'][$tik][$b]['2026-03'];
        $this->assertSame(-$tikA['join'], $poolA['join'], 'what left the pool entered TikTok');
        $this->assertSame(60000, $tikA['profit'] + $tikB['profit']);
        $this->assertGreaterThan($tikB['profit'], $tikA['profit'], 'Alpha was in TikTok the whole month, Bravo half of it');
        $this->assertTrue($x['proofs'][0]['ok'], 'capital = opening + in − out + profit');
        $this->assertSame(1700000 + 3805500 + 500000 + 100000 + 200000 + 60000, $x['total']);
        // FIXED % venture, members 50 / 30 / 20
        $this->postJson('/api/partner-capital/member', ['venture_id' => $amz, 'party_ids' => [$a], 'fixed_pct' => 50, 'from' => '2026-01-01'])->assertOk();
        $this->postJson('/api/partner-capital/member', ['venture_id' => $amz, 'party_ids' => [$b], 'fixed_pct' => 30, 'from' => '2026-01-01'])->assertOk();
        $this->postJson('/api/partner-capital/member', ['venture_id' => $amz, 'party_ids' => [$c], 'fixed_pct' => 20, 'from' => '2026-01-01'])->assertOk();
        $p = $ev(['venture_id' => $amz, 'kind' => 'PROFIT', 'date' => '2026-01-31', 'amount' => 10.01]);
        $r = PC::compute(1)['rows'][$amz];
        $this->assertSame([501, 300, 200], [$r[$a]['2026-01']['profit'], $r[$b]['2026-01']['profit'], $r[$c]['2026-01']['profit']]);
        // a wrong fact is taken out, never changed – both stay in the history
        $this->postJson("/api/partner-capital/event/$p/reverse", ['why' => ''])->assertStatus(422);
        $this->postJson("/api/partner-capital/event/$p/reverse", ['why' => 'typed twice'])->assertOk();
        $this->assertArrayNotHasKey($amz, PC::compute(1)['capital'] ?: []);
        $this->assertSame(2, DB::table('pc_events')->where('venture_id', $amz)->count());
        // the screen: a partner sees only himself; partnership products are there
        $d = $this->getJson('/api/partner-capital')->assertOk()->json();
        $this->assertTrue($d['can_edit']); $this->assertContains('Dehumidifier', array_column($d['products'], 'name'));
        $u = $this->makeUser('PARTNER'); DB::table('fin_partner_users')->insert(['user_id' => $u->id, 'investor_id' => $a, 'created_at' => now()]);
        $d = $this->actingAs($u)->getJson('/api/partner-capital')->assertOk()->json();
        $this->assertFalse($d['can_edit']); $this->assertSame([$a], array_values(array_unique(array_column($d['statement'], 'party_id'))));
        $this->postJson('/api/partner-capital/event', ['venture_id' => $pool, 'party_id' => $a, 'kind' => 'IN', 'date' => '2026-04-01', 'amount' => 1, 'source' => 'BANK'])->assertStatus(403);
    }

    public function test_pool_cash_runs_out_and_the_funder_pays_from_that_date(): void
    {
        $this->actingAs($this->owner); $a = $this->party('Alpha'); $b = $this->party('Bravo');
        $pool = $this->postJson('/api/partner-capital/venture', ['name' => 'Pool', 'start' => '2025-12-31', 'opening_cash' => 1000, 'funder_party_id' => $a])->assertOk()->json('id');
        $cash = fn ($d, $amt, $src = 'REPORT') => $this->postJson('/api/partner-capital/cash', ['venture_id' => $pool, 'date' => $d, 'amount' => $amt, 'source' => $src])->assertOk()->json('id');
        $this->postJson('/api/partner-capital/cash', ['venture_id' => $pool, 'date' => '2026-01-03', 'amount' => -5, 'source' => 'MANUAL'])->assertStatus(422);      // typed needs a reason
        $cash('2026-01-05', 400); $cash('2026-01-20', -900); $cash('2026-02-03', 300); $cash('2026-02-10', -1100);      // Jan end 500 · Feb: 800, then −300
        $x = $cash('2026-02-11', -50); $this->postJson("/api/partner-capital/cash/$x/mark", ['kind' => 'PARTNER'])->assertOk();      // partner money – not pool cash
        $c = collect($this->getJson('/api/partner-capital')->assertOk()->json('cash'))->firstWhere('venture_id', $pool);
        $this->assertSame([50000, -30000], array_column($c['months'], 'end'));
        $this->assertSame([['date' => '2026-02-10', 'amount' => 30000]], $c['ran_out']); $this->assertSame(['amount' => -30000, 'date' => '2026-02-10'], $c['lowest']);
        $this->postJson("/api/partner-capital/venture/$pool/fund")->assertOk();      // his money in from that date
        $e = DB::table('pc_events')->where('venture_id', $pool)->where('kind', 'IN')->first();
        $this->assertSame([$a, '2026-02-10', 30000, 'CALC'], [(int) $e->party_id, $e->event_date, (int) $e->amount_p, $e->source]);
        $c = collect($this->getJson('/api/partner-capital')->json('cash'))->firstWhere('venture_id', $pool);
        $this->assertSame([], $c['ran_out']); $this->assertSame(0, $c['now']); $this->assertSame(30000, $c['months'][1]['funded']);
        $this->postJson("/api/partner-capital/venture/$pool/fund")->assertOk()->assertJsonFragment(['message' => 'The pool never ran out – nothing to make.']);
        // taking a cash line out works it out again
        $this->postJson("/api/partner-capital/cash/$x/reverse", ['why' => 'typed twice'])->assertOk();
        $this->assertSame(1, DB::table('pc_cash')->whereNotNull('reverses_id')->count());
    }

    public function test_owner_stock_sold_in_partnership_accounts_cost_share_owner(): void
    {
        $this->actingAs($this->owner); $o = $this->party('Owner');
        $this->assertSame(1000, PC::owed('COST', 10, 3000, 100, null));      // units × landed
        $this->assertSame(2000, PC::owed('SHARE', 10, 3000, 100, 50));      // landed + half the profit
        $this->assertSame(3000, PC::owed('OWNER', 10, 3000, 100, null));      // all after fees
        $pid = $this->postJson('/api/partner-capital/product', ['name' => 'Handles X', 'words' => 'handle x', 'owner_party_id' => $o, 'treatment' => 'COST', 'landed_each' => 1.5, 'owner_share_pct' => 40])->assertOk()->json('id');
        $shop = (int) DB::table('t_branches')->insertGetId(\App\Services\RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_no' => 'S9', 'shop_name' => 'Test shop'])); $i = 0;
        $v = $this->postJson('/api/partner-capital/venture', ['name' => 'Shop venture', 'start' => '2026-01-01', 'shops' => [$shop]])->assertOk()->json('id');
        foreach ([['2026-03-04', 2, 20, 15, 'Confirmed'], ['2026-03-09', 1, 10, 7.5, 'Confirmed'], ['2026-03-12', 5, 50, 40, 'Cancelled'], ['2026-04-02', 4, 40, 30, 'Confirmed']] as [$d, $q, $amt, $net, $st])
            DB::table('t_sales')->insert(\App\Services\RecordService::fillNotNull('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'd_order' => $d, 'order_no' => 'ORD-' . (++$i), 'sku' => 'HANDLE-X-2', 'product_info' => 'Handle X pack', 'qty' => $q, 'total_amount' => $amt, 'total_amount_gbp' => $amt, 'net_after_charges' => $net, 'status' => $st]));
        $this->postJson('/api/partner-capital/owner-sales/pull')->assertOk();
        $r = DB::table('pc_owner_sales')->where('product_id', $pid)->orderBy('month')->get();
        $this->assertSame([['2026-03', 3, 2250, 450], ['2026-04', 4, 3000, 600]], $r->map(fn ($x) => [$x->month, (int) $x->units, (int) $x->net_p, (int) $x->owed_p])->all());
        $this->postJson("/api/partner-capital/product/$pid/treatment", ['treatment' => 'SHARE'])->assertOk();      // switched: every month worked out again
        $this->assertSame([1170, 1560], DB::table('pc_owner_sales')->where('product_id', $pid)->orderBy('month')->pluck('owed_p')->map(fn ($x) => (int) $x)->all());
        $this->postJson('/api/partner-capital/owner-sales', ['product_id' => $pid, 'month' => '2026-05', 'units' => 10, 'net' => 30, 'treatment' => 'OWNER', 'source' => 'SNAPSHOT'])->assertOk();
        $this->assertSame(3000, (int) DB::table('pc_owner_sales')->where('month', '2026-05')->value('owed_p'));
        $d = $this->getJson('/api/partner-capital')->assertOk()->json(); $this->assertCount(3, $d['owner_sales']);
    }

    public function test_a_paper_on_the_desk_fills_a_partner_capital_line_and_stays_with_it(): void
    {
        $this->actingAs($this->owner); $a = $this->party('Zebulon');
        $pool = $this->postJson('/api/partner-capital/venture', ['name' => 'Pool', 'start' => '2025-12-31', 'opening_cash' => 100])->assertOk()->json('id');
        $this->postJson('/api/partner-capital/event', ['venture_id' => $pool, 'party_id' => $a, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 100, 'source' => 'SNAPSHOT'])->assertOk();
        $pid = (int) DB::table('mo_intake')->insertGetId(\App\Services\RecordService::fillNotNull('mo_intake', ['fk_id_ent' => 1, 'name' => 'payout.pdf', 'status' => 'NEW', 'sha256' => str_repeat('a', 64), 'text' => "Marketplace payout statement\nTransferred to you on 05/03/2026\nTotal £1,234.50\nZebulon Test", 'created_at' => now(), 'updated_at' => now()]));
        $r = DB::table('mo_intake')->find($pid);
        $t = PC::paperTargets(1, $r, 'Bank statement', ['total' => ['value' => '1234.50'], 'date' => ['value' => '2026-03-05']]);
        $cash = collect($t)->firstWhere('do', 'cash'); $in = collect($t)->firstWhere('do', 'event');
        $this->assertSame(['venture_id' => $pool, 'date' => '2026-03-05', 'amount' => 1234.5], array_intersect_key($cash['preset'], array_flip(['venture_id', 'date', 'amount'])));
        $this->assertSame(['IN', $a], [$in['preset']['kind'], $in['preset']['party_id']]);      // his name is on the paper
        $this->postJson('/api/partner-capital/cash', $cash['preset'] + ['paper_id' => $pid])->assertOk();
        $this->assertSame($pid, (int) DB::table('pc_cash')->where('venture_id', $pool)->value('paper_id'));
        $this->assertSame('DONE', DB::table('mo_intake')->where('id', $pid)->value('status'));      // kept in Documents
        $this->assertSame($pid, collect($this->getJson('/api/partner-capital')->json('cash'))->first()['lines'][0]['paper']);
    }

    public function test_a_new_partner_is_made_here_and_partners_come_first(): void
    {
        $this->actingAs($this->owner);
        $this->postJson('/api/partner-capital/party', ['name' => ' '])->assertStatus(422);
        $id = $this->postJson('/api/partner-capital/party', ['name' => 'Quentin  Leaver'])->assertOk()->json('id');
        $this->assertSame($id, $this->postJson('/api/partner-capital/party', ['name' => 'quentin leaver'])->assertOk()->json('id'));      // never twice
        $pool = $this->postJson('/api/partner-capital/venture', ['name' => 'Pool', 'start' => '2025-12-31'])->assertOk()->json('id');
        $this->postJson('/api/partner-capital/event', ['venture_id' => $pool, 'party_id' => $id, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 50, 'source' => 'SNAPSHOT'])->assertOk();
        $p = $this->getJson('/api/partner-capital')->assertOk()->json('partners');
        $this->assertSame([$id, true], [$p[0]['id'], $p[0]['is_partner']]);
    }

    public function test_ventures_on_the_pools_money_share_by_pool_capital_and_keep_it_in_the_pool(): void
    {
        $this->actingAs($this->owner); $a = $this->party('Alpha'); $b = $this->party('Bravo');
        $pool = $this->postJson('/api/partner-capital/venture', ['name' => 'Pool', 'start' => '2025-12-31', 'opening_cash' => 1500, 'opening_goods' => 2500])->assertOk()->json('id');
        $this->postJson('/api/partner-capital/venture', ['name' => 'Bad', 'method' => 'POOL', 'start' => '2026-01-01'])->assertStatus(422);      // needs its pool
        $amz = $this->postJson('/api/partner-capital/venture', ['name' => 'Amazon', 'parent_id' => $pool, 'method' => 'POOL', 'start' => '2026-01-01'])->assertOk()->json('id');
        $vt = $this->postJson('/api/partner-capital/venture', ['name' => 'Trading', 'parent_id' => $pool, 'method' => 'POOL', 'start' => '2026-01-01'])->assertOk()->json('id');
        $this->postJson('/api/partner-capital/member', ['venture_id' => $amz, 'party_ids' => [$a, $b], 'from' => '2026-01-01'])->assertOk();
        $this->postJson('/api/partner-capital/member', ['venture_id' => $vt, 'party_ids' => [$a], 'from' => '2026-01-01'])->assertOk();
        $ev = fn (array $d) => $this->postJson('/api/partner-capital/event', $d + ['source' => 'SNAPSHOT'])->assertOk();
        $ev(['venture_id' => $pool, 'party_id' => $a, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 1000]); $ev(['venture_id' => $pool, 'party_id' => $b, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 3000]);
        $ev(['venture_id' => $amz, 'kind' => 'PROFIT', 'date' => '2026-01-15', 'amount' => 400]); $ev(['venture_id' => $vt, 'kind' => 'PROFIT', 'date' => '2026-01-20', 'amount' => 50]);
        $d = $this->getJson('/api/partner-capital')->assertOk()->json(); $V = collect($d['ventures'])->keyBy('id');
        $this->assertSame([100000, 300000], [collect($V[$pool]['partners'])->firstWhere('id', $a)['capital'], collect($V[$pool]['partners'])->firstWhere('id', $b)['capital']]);      // the pool's money is not moved
        $this->assertSame(40000, $V[$amz]['capital']);      // the venture's own profit is its own capital (as Partner Audit keeps Vartleaves beside Amazon)
        $this->assertSame([10000, 30000], [collect($V[$amz]['partners'])->firstWhere('id', $a)['profit'], collect($V[$amz]['partners'])->firstWhere('id', $b)['profit']]);
        $this->assertEquals(25, collect($V[$amz]['partners'])->firstWhere('id', $a)['pct']); $this->assertSame(45000, $d['totals']['profit']);
        $this->assertSame([[$a, 5000]], collect($V[$vt]['partners'])->map(fn ($p) => [$p['id'], $p['profit']])->all());
        $this->assertSame(250000, $V[$pool]['opening_goods']); $this->assertTrue($d['proofs'][0]['ok']);
    }

    public function test_a_partner_stops_earning_on_his_exit_date(): void
    {
        $this->actingAs($this->owner); $a = $this->party('Alpha'); $b = $this->party('Bravo');
        $pool = $this->postJson('/api/partner-capital/venture', ['name' => 'Pool', 'start' => '2025-12-31'])->assertOk()->json('id');
        $ev = fn (array $d) => $this->postJson('/api/partner-capital/event', $d + ['source' => 'SNAPSHOT'])->assertOk();
        $ev(['venture_id' => $pool, 'party_id' => $a, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 1000]); $ev(['venture_id' => $pool, 'party_id' => $b, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 1000]);
        $this->postJson('/api/partner-capital/member', ['venture_id' => $pool, 'party_ids' => [$a], 'from' => '2025-12-31'])->assertOk();
        $this->postJson('/api/partner-capital/member', ['venture_id' => $pool, 'party_ids' => [$b], 'from' => '2025-12-31', 'to' => '2026-04-15'])->assertOk();      // B leaves on 15 April
        $ev(['venture_id' => $pool, 'kind' => 'PROFIT', 'date' => '2026-04-30', 'amount' => 300]); $ev(['venture_id' => $pool, 'kind' => 'PROFIT', 'date' => '2026-05-31', 'amount' => 100]);
        $rows = collect($this->getJson('/api/partner-capital')->json('statement'));
        $apr = $rows->where('month', '2026-04')->pluck('profit', 'party_id'); $may = $rows->where('month', '2026-05')->pluck('profit', 'party_id');
        $this->assertSame([20000, 10000], [$apr[$a], $apr[$b]]);      // A 30 days, B 15 days of the same capital
        $this->assertSame(10000, $may[$a]); $this->assertFalse(isset($may[$b]) && $may[$b] !== 0);
    }

    public function test_money_taken_out_counts_to_the_end_of_its_day(): void
    {
        $this->actingAs($this->owner);
        foreach (['2026-04-15' => [20000, 10000], '2026-04-30' => [15000, 15000]] as $day => $want) {      // 15 of 30 days · the whole month when he takes it on the last day
            $a = $this->party('Alpha' . $day); $b = $this->party('Bravo' . $day);
            $pool = $this->postJson('/api/partner-capital/venture', ['name' => 'Pool ' . $day, 'start' => '2025-12-31'])->assertOk()->json('id');
            $ev = fn (array $d) => $this->postJson('/api/partner-capital/event', $d + ['venture_id' => $pool, 'source' => 'SNAPSHOT'])->assertOk();
            $ev(['party_id' => $a, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 1000]); $ev(['party_id' => $b, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 1000]);
            $ev(['party_id' => $b, 'kind' => 'OUT', 'date' => $day, 'amount' => 1000]); $ev(['kind' => 'PROFIT', 'date' => '2026-04-30', 'amount' => 300]);
            $r = \App\Services\PartnerCapital::compute(1);
            $this->assertSame($want, [$r['rows'][$pool][$a]['2026-04']['profit'], $r['rows'][$pool][$b]['2026-04']['profit']], $day);
            $this->assertSame([], array_filter($r['proofs'], fn ($x) => ! $x['ok']));
        }
    }

    public function test_vat_by_quarter_and_platform_and_each_ventures_share(): void
    {
        $this->actingAs($this->owner);
        $mp = (int) DB::table('cat_marketplaces')->value('id') ?: (int) DB::table('cat_marketplaces')->insertGetId(\App\Services\RecordService::fillNotNull('cat_marketplaces', ['marketplace_short' => 'TestMP']));
        $s1 = (int) DB::table('t_branches')->insertGetId(\App\Services\RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_no' => 'V1', 'shop_name' => 'One', 'iso_branch' => 'V1', 'fk_id_marketplace' => $mp]));
        $s2 = (int) DB::table('t_branches')->insertGetId(\App\Services\RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_no' => 'V2', 'shop_name' => 'Two', 'iso_branch' => 'V2', 'fk_id_marketplace' => $mp]));
        $d = date('Y-m-d'); $i = 0;
        foreach ([[$s1, 300], [$s2, 100]] as [$b, $amt]) DB::table('t_sales')->insert(\App\Services\RecordService::fillNotNull('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $b, 'd_order' => $d, 'order_no' => 'VAT-' . (++$i), 'sku' => 'X', 'qty' => 1, 'total_amount' => $amt, 'total_amount_gbp' => $amt, 'status' => 'Confirmed']));
        DB::table('fin_settlement_lines')->insert(\App\Services\RecordService::fillNotNull('fin_settlement_lines', ['company_id' => 1, 'branch_id' => $s1, 'amount' => 50, 'currency' => 'GBP', 'posted_date' => $d, 'bucket' => 'TAX', 'row_hash' => 'vat-test-1']));
        $this->postJson('/api/partner-capital/venture', ['name' => 'Shop one', 'start' => '2026-01-01', 'shops' => [$s1]])->assertOk();
        $v = $this->getJson('/api/partner-capital')->assertOk()->json('vat'); $this->assertArrayNotHasKey('error', $v, (string) ($v['error'] ?? '')); $p = $v['periods'][0];
        $this->assertSame(50.0, (float) $p['output_vat']); $this->assertSame(400.0, (float) array_sum(array_column($p['platforms'], 'sales')));
        $this->assertSame([75.0, 37.5], [(float) $p['ventures'][0]['share_pct'], (float) $p['ventures'][0]['vat_share']]);      // 300 of 400 sales → 75% of the net 50
    }

    public function test_what_if_sits_on_top_of_actual_and_is_cleared_without_touching_it(): void
    {
        $this->actingAs($this->owner); $a = $this->party('Alpha'); $b = $this->party('Bravo');
        $pool = $this->postJson('/api/partner-capital/venture', ['name' => 'Pool', 'start' => '2025-12-31'])->assertOk()->json('id');
        $ev = fn (array $d) => $this->postJson('/api/partner-capital/event', $d + ['source' => 'SNAPSHOT'])->assertOk();
        $ev(['venture_id' => $pool, 'party_id' => $a, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 100]); $ev(['venture_id' => $pool, 'party_id' => $b, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 100]);
        $ev(['venture_id' => $pool, 'party_id' => $a, 'kind' => 'IN', 'date' => '2026-02-01', 'amount' => 50, 'scenario' => 1]);      // what if Alpha puts in 50
        $this->assertSame(20000, $this->getJson('/api/partner-capital')->json('total'));      // Actual untouched
        $d = $this->getJson('/api/partner-capital?scenario=1')->assertOk()->json(); $this->assertSame(25000, $d['total']);
        $this->assertSame([$a, 10000, 15000, 5000], array_values(array_intersect_key(collect($d['compare']['rows'])->firstWhere('id', $a), array_flip(['id', 'actual', 'whatif', 'diff']))));
        $this->postJson('/api/partner-capital/what-if/clear', ['scenario' => 1])->assertOk();
        $this->assertSame(20000, $this->getJson('/api/partner-capital?scenario=1')->json('total'));
    }

    public function test_a_shared_cost_is_split_between_ventures_to_the_penny(): void
    {
        $this->actingAs($this->owner);
        $v1 = $this->postJson('/api/partner-capital/venture', ['name' => 'One', 'start' => '2026-01-01'])->assertOk()->json('id');
        $v2 = $this->postJson('/api/partner-capital/venture', ['name' => 'Two', 'start' => '2026-01-01'])->assertOk()->json('id');
        $v3 = $this->postJson('/api/partner-capital/venture', ['name' => 'Three', 'start' => '2026-01-01'])->assertOk()->json('id');
        $this->postJson('/api/partner-capital/shared-cost', ['amount' => 100, 'month' => '2026-03', 'ventures' => [$v1], 'basis' => 'EQUAL', 'note' => 'x'])->assertStatus(422);      // two or more
        $this->postJson('/api/partner-capital/shared-cost', ['amount' => 100, 'month' => '2026-03', 'ventures' => [$v1, $v2], 'basis' => 'FIXED', 'pcts' => [$v1 => 50, $v2 => 40], 'note' => 'x'])->assertStatus(422);      // must add to 100
        $p = $this->postJson('/api/partner-capital/shared-cost', ['preview' => 1, 'amount' => 100, 'month' => '2026-03', 'ventures' => [$v1, $v2, $v3], 'basis' => 'EQUAL'])->assertOk()->json();
        $this->assertSame([3334, 3333, 3333], array_column($p['parts'], 'amount')); $this->assertTrue($p['proof']);
        $this->assertSame(0, DB::table('pc_events')->count());      // a preview books nothing
        $this->postJson('/api/partner-capital/shared-cost', ['amount' => 100, 'month' => '2026-03', 'ventures' => [$v1, $v2, $v3], 'basis' => 'EQUAL'])->assertStatus(422);      // what it is
        $this->postJson('/api/partner-capital/shared-cost', ['amount' => 100, 'month' => '2026-03', 'ventures' => [$v1, $v2, $v3], 'basis' => 'EQUAL', 'note' => 'Software'])->assertOk();
        $e = DB::table('pc_events')->where('kind', 'PROFIT')->get();
        $this->assertSame(-10000, (int) $e->sum('amount_p')); $this->assertSame(['2026-03-31'], $e->pluck('event_date')->unique()->values()->all()); $this->assertSame(1, $e->pluck('ref')->unique()->count());
    }

    public function test_every_total_is_checked_a_second_way_with_confidence_and_whose_money(): void
    {
        $this->actingAs($this->owner); $a = $this->party('Alpha'); $b = $this->party('Bravo');
        $pool = $this->postJson('/api/partner-capital/venture', ['name' => 'Pool', 'start' => '2025-12-31', 'opening_cash' => 1000, 'funder_party_id' => $a])->assertOk()->json('id');
        $tik = $this->postJson('/api/partner-capital/venture', ['name' => 'Inside', 'parent_id' => $pool, 'start' => '2026-01-01'])->assertOk()->json('id');
        $ev = fn (array $d, $src = 'REPORT') => $this->postJson('/api/partner-capital/event', $d + ['source' => $src, 'note' => 'n'])->assertOk()->json('id');
        $ev(['venture_id' => $pool, 'party_id' => $a, 'kind' => 'OPEN', 'date' => '2026-01-01', 'amount' => 600], 'SNAPSHOT');
        $ev(['venture_id' => $pool, 'party_id' => $b, 'kind' => 'OPEN', 'date' => '2026-01-01', 'amount' => 400], 'SNAPSHOT');
        $ev(['venture_id' => $pool, 'party_id' => $a, 'kind' => 'IN', 'date' => '2026-02-10', 'amount' => 300], 'BANK');
        $ev(['venture_id' => $pool, 'kind' => 'PROFIT', 'date' => '2026-01-31', 'amount' => 100.01]);
        $ev(['venture_id' => $pool, 'kind' => 'PROFIT', 'date' => '2026-02-28', 'amount' => 33.33]);
        $x = $ev(['venture_id' => $pool, 'party_id' => $b, 'kind' => 'OUT', 'date' => '2026-03-01', 'amount' => 50], 'MANUAL');
        $this->postJson("/api/partner-capital/event/$x/reverse", ['why' => 'typed twice'])->assertOk();      // a taken-out line counts nowhere
        foreach ([['2026-01-05', -200], ['2026-01-20', 80], ['2026-02-02', -30]] as [$d, $amt]) $this->postJson('/api/partner-capital/cash', ['venture_id' => $tik, 'date' => $d, 'amount' => $amt, 'source' => 'REPORT'])->assertOk();
        $j = $this->getJson('/api/partner-capital')->assertOk()->json();
        $this->assertGreaterThanOrEqual(8, count($j['proofs']), 'many checks, not one');
        $this->assertTrue(collect($j['proofs'])->every(fn ($p) => $p['ok']), 'every check equal to the penny');
        $this->assertTrue(collect($j['proofs'])->contains(fn ($p) => str_contains($p['check'], 'profit shared out')));
        // confidence: report 133.34 + bank 300 of all 1,433.34 (the 1,000 opening is a snapshot; the reversed 50 is left out)
        $this->assertSame(143334, $j['confidence']['all']); $this->assertSame(43334, $j['confidence']['straight']); $this->assertSame(30.2, $j['confidence']['pct']);
        $c = collect($j['cash'])->firstWhere('venture_id', $pool);
        $this->assertSame([['date' => '2026-02-10', 'amount' => 30000, 'ref' => '', 'at_start' => false]], $c['funder_in']);
        $ev(['venture_id' => $pool, 'party_id' => $a, 'kind' => 'IN', 'date' => '2026-01-01', 'amount' => 8.02], 'SNAPSHOT');      // his part of money held for 2025 – not money he paid in
        $f = collect($this->getJson('/api/partner-capital')->json('cash'))->firstWhere('venture_id', $pool)['funder_in'];
        $this->assertSame([true, false], array_column($f, 'at_start'));
        $this->assertSame([['id' => $tik, 'name' => 'Inside', 'peak_used' => 20000, 'on' => '2026-01-05']], $c['inside']);      // −200 +80 −30 → used up to 200 at once (5 Jan)
        $this->assertSame(['amount' => 80000, 'date' => '2026-01-05'], $c['lowest'], 'the inside venture spends the pool\'s cash: 1,000 − 200');
        $this->assertSame(85000, $c['now']); $this->assertSame([$tik, $tik, $tik], array_column($c['lines'], 'venture_id'));
    }
}
