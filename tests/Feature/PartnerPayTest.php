<?php

namespace Tests\Feature;

use App\Services\PartnerCapital;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 23-12: every person's % is a setting with its own months; a change never touches the months before; nothing reaches the partners' profit until it is booked. */
class PartnerPayTest extends TestCase
{
    private int $v; private int $a; private int $b;

    private function world(): void
    {
        $this->actingAs($this->owner); foreach (['a' => 'Alpha', 'b' => 'Bravo'] as $k => $n) $this->$k = (int) DB::table('t_account')->insertGetId(\App\Services\RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => $n, 'sur_name' => 'Test', 'f_active' => 1]));
        $this->v = $this->postJson('/api/partner-capital/venture', ['name' => 'Shops', 'start' => '2025-12-31'])->assertOk()->json('id');
        foreach ([[$this->a, 300], [$this->b, 100]] as [$p, $x]) $this->postJson('/api/partner-capital/event', ['venture_id' => $this->v, 'party_id' => $p, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => $x, 'source' => 'SNAPSHOT'])->assertOk();
        foreach (['2026-01' => -40, '2026-02' => 100, '2026-03' => 200.10] as $m => $x) { $this->go('figure', ['account' => 'Shop T', 'month' => $m, 'profit' => $x, 'sales' => 1000])->assertOk(); $this->postJson('/api/partner-capital/event', ['venture_id' => $this->v, 'kind' => 'PROFIT', 'date' => $m . '-01', 'amount' => $x, 'source' => 'SNAPSHOT'])->assertOk(); }
    }
    private function go(string $w, array $d = [], ?int $id = null) { return $this->postJson("/api/partner-capital/people/do/$w" . ($id ? "/$id" : ''), $d); }
    private function lines(string $of = 'PAY'): array { return collect($this->getJson('/api/partner-capital/people')->assertOk()->json('lines'))->where('of', $of)->pluck('amount', 'month')->all(); }

    public function test_the_percent_is_a_setting_and_a_change_leaves_the_months_before(): void
    {
        $this->world(); $who = $this->go('person', ['name' => 'Karim'])->assertOk()->json('id');
        $rule = ['person_id' => $who, 'venture_id' => $this->v, 'accounts' => ['Shop T'], 'pct' => 25, 'from' => '2026-01'];
        $this->assertSame(7503, $this->go('preview', $rule)->assertOk()->json('total'));
        $this->assertSame(6503, $this->go('preview', ['loss' => 'CARRY'] + $rule)->json('total'), 'the 40 loss is earned back first');
        $this->assertSame([], $this->lines(), 'looking saves nothing');
        $id = $this->go('rule', $rule)->assertOk()->json('id'); $this->assertSame(['2026-01' => 0, '2026-02' => 2500, '2026-03' => 5003], $this->lines());
        $this->go('rule', ['pct' => 50, 'from' => '2026-03'] + $rule, $id)->assertOk(); $this->assertSame(['2026-01' => 0, '2026-02' => 2500, '2026-03' => 10005], $this->lines(), 'February keeps 25%');
        $this->go('person', ['name' => 'Kareem'], $who)->assertOk(); $this->assertSame(['Kareem'], collect($this->getJson('/api/partner-capital/people')->json('lines'))->pluck('person')->unique()->values()->all());
        $this->go('rule', ['pct' => 120] + $rule)->assertStatus(422); $this->go('rule', ['accounts' => []] + $rule)->assertStatus(422);
        $this->assertSame(66010, PartnerCapital::compute(1)['total'], 'only shown – nobody\'s capital moved');
    }

    public function test_booking_takes_it_off_once_follows_a_change_and_can_be_undone(): void
    {
        $this->world(); $who = $this->go('person', ['name' => 'Karim'])->json('id');
        $id = $this->go('rule', ['person_id' => $who, 'venture_id' => $this->v, 'accounts' => ['Shop T'], 'pct' => 25, 'from' => '2026-02', 'state' => 'ADD'])->assertOk()->json('id');
        $cost = $this->go('cost', ['venture_id' => $this->v, 'item' => 'Storage', 'type' => 'Storage', 'amount' => 10.01, 'from' => '2026-01', 'to' => '2026-03', 'state' => 'ADD'])->assertOk()->json('id');
        $this->go('cost', ['venture_id' => $this->v, 'item' => 'In already', 'amount' => 99, 'from' => '2026-01', 'state' => 'COUNTED'])->assertOk();
        $this->assertSame(-7503 - 3003, $this->go('book', ['preview' => 1])->json('total')); $this->assertSame(66010, PartnerCapital::compute(1)['total'], 'a preview changes nothing');
        $this->go('book')->assertOk(); $this->go('book')->assertOk(); $r = PartnerCapital::compute(1); $this->assertSame(66010 - 10506, $r['total'], 'booked twice, taken off once'); $this->assertSame([], array_filter($r['proofs'], fn ($x) => ! $x['ok']));
        $this->go('rule', ['person_id' => $who, 'venture_id' => $this->v, 'accounts' => ['Shop T'], 'pct' => 30, 'from' => '2026-03', 'state' => 'ADD'], $id)->assertOk(); $this->go('book')->assertOk();
        $this->assertSame(66010 - 2500 - 6003 - 3003, PartnerCapital::compute(1)['total']);
        $this->go('out-cost', ['why' => 'wrong'], $cost)->assertOk(); $this->go('book')->assertOk(); $this->assertSame(66010 - 8503, PartnerCapital::compute(1)['total'], 'taken out → the profit is back');
        foreach ($this->getJson('/api/partner-capital/people')->json('lines') as $l) if ($l['parts']) $this->assertSame($l['amount'], array_sum($l['parts']));
    }

    public function test_only_owner_and_finance_see_who_is_paid_what(): void
    {
        foreach (['VA' => 403, 'MANAGER' => 403, 'FINANCE' => 200] as $role => $st) { $this->actingAs($this->makeUser($role)); $this->getJson('/api/partner-capital/people')->assertStatus($st); }
        $this->actingAs($this->makeUser('VA')); $this->go('person', ['name' => 'X'])->assertStatus(403);
    }
}
