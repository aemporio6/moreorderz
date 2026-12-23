<?php

namespace Tests\Feature;

use App\Services\PartnerHoldings as PH;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 23-12: where the goods and the money are now – the whole and each partner's part, to the penny. */
class PartnerHoldingsTest extends TestCase
{
    private function party(string $n): int { return (int) DB::table('t_account')->insertGetId(\App\Services\RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => $n, 'sur_name' => 'Test', 'f_active' => 1])); }

    public function test_every_line_and_every_partner_adds_up_to_his_capital(): void
    {
        $this->actingAs($this->owner); [$a, $b, $c] = [$this->party('Alpha'), $this->party('Bravo'), $this->party('Charlie')];
        $pool = $this->postJson('/api/partner-capital/venture', ['name' => 'Pool', 'start' => '2025-12-31'])->assertOk()->json('id');
        $shop = $this->postJson('/api/partner-capital/venture', ['name' => 'Shops', 'start' => '2025-12-31', 'parent_id' => $pool])->assertOk()->json('id');
        $ev = fn ($v, $p, $amt) => $this->postJson('/api/partner-capital/event', ['venture_id' => $v, 'party_id' => $p, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => $amt, 'source' => 'SNAPSHOT'])->assertOk();
        $ev($pool, $a, 333.33); $ev($pool, $b, 500.01); $ev($pool, $c, 166.67); $ev($shop, $a, 100.10); $ev($shop, $b, 50.05);      // 1,150.16 in all; Charlie is not in the shops
        $add = fn (array $d) => $this->postJson('/api/partner-capital/holdings', $d + ['date' => '2026-01-31', 'venture_id' => $pool, 'source' => 'REPORT']);
        $add(['kind' => 'GOODS', 'place' => 'Our warehouse', 'item' => 'Brush', 'units' => 300, 'amount' => 700.77])->assertOk();
        $add(['kind' => 'GOODS', 'place' => 'At Amazon (FBA)', 'amount' => 333.33])->assertOk();
        $add(['kind' => 'MONEY', 'place' => 'Held by TikTok', 'amount' => 90.01, 'venture_id' => $shop])->assertOk();
        $add(['kind' => 'DUE', 'place' => 'VAT', 'amount' => 73.95])->assertOk();
        $id = $add(['kind' => 'MONEY', 'place' => 'In the bank', 'amount' => 50])->assertOk()->json('id');
        $p = $this->getJson('/api/partner-capital/holdings')->assertOk()->json('pools.0');
        $this->assertSame([115016, 110016, 5000], [$p['capital'], $p['held'], $p['gap']], 'what is missing is said, not hidden');
        $this->assertSame(5000, array_sum(array_column($p['partners'], 'gap')));
        $this->postJson("/api/partner-capital/holdings/$id/reverse", ['why' => 'bank balance was 100'])->assertOk();
        $add(['kind' => 'MONEY', 'place' => 'In the bank', 'amount' => 100])->assertOk();
        $p = $this->getJson('/api/partner-capital/holdings')->json('pools.0');
        $this->assertSame([115016, 0], [$p['held'], $p['gap']]);
        foreach ($p['partners'] as $x) $this->assertSame([$x['capital'], 0], [$x['held'], $x['gap']], $x['name']);
        foreach ($p['rows'] as $r) $this->assertSame($r['amount'], array_sum($r['parts']), $r['place']);
        $tik = collect($p['rows'])->firstWhere('place', 'Held by TikTok'); $this->assertArrayNotHasKey($c, $tik['parts'], 'a venture\'s money belongs to its own partners only');
        $this->assertSame(-7395, collect($p['rows'])->firstWhere('place', 'VAT')['amount']);
        $this->assertSame(110016 + 7395 - 5000 - 9001, $p['kinds']['GOODS']['total']);
        // a partner sees his own column only
        $mine = PH::show(1, null, $c)['pools'][0]; $this->assertSame([$c], array_column($mine['partners'], 'id')); foreach ($mine['rows'] as $r) $this->assertSame([], array_diff(array_keys($r['parts']), [$c]));
        $this->assertSame([], PH::show(1, '2020-01-01')['pools']);
    }

    public function test_reasons_rights_and_bringing_from_the_tool(): void
    {
        $this->actingAs($this->owner); $a = $this->party('Alpha');
        $pool = $this->postJson('/api/partner-capital/venture', ['name' => 'Pool', 'start' => '2025-12-31', 'opening_cash' => 250])->assertOk()->json('id');
        $this->postJson('/api/partner-capital/event', ['venture_id' => $pool, 'party_id' => $a, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 250, 'source' => 'SNAPSHOT'])->assertOk();
        $this->postJson('/api/partner-capital/holdings', ['venture_id' => $pool, 'date' => '2026-01-31', 'kind' => 'MONEY', 'place' => 'In the bank', 'amount' => 5, 'source' => 'MANUAL'])->assertStatus(422);
        $this->postJson("/api/partner-capital/holdings/pull/$pool")->assertOk(); $this->postJson("/api/partner-capital/holdings/pull/$pool")->assertOk();
        $rows = collect($this->getJson('/api/partner-capital/holdings')->json('pools.0.rows'));
        $this->assertSame([25000], $rows->where('place', 'In the bank')->pluck('amount')->values()->all(), 'brought twice, counted once');
        $this->actingAs($this->makeUser('VA')); $this->postJson('/api/partner-capital/holdings', ['venture_id' => $pool, 'date' => '2026-01-31', 'kind' => 'MONEY', 'place' => 'x', 'amount' => 5, 'source' => 'BANK'])->assertStatus(403);
    }

    public function test_only_owner_finance_and_the_partner_himself_can_read_it(): void
    {
        foreach (['VA' => 403, 'WAREHOUSE' => 403, 'FINANCE' => 200] as $role => $st) { $this->actingAs($this->makeUser($role)); foreach (['', '/holdings'] as $x) $this->getJson('/api/partner-capital' . $x)->assertStatus($st); }
        $this->actingAs($this->owner)->getJson('/api/partner-capital/holdings')->assertOk();
    }
}
