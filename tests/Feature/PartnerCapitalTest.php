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
}
