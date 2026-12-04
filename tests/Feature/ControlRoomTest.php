<?php

namespace Tests\Feature;

use App\Services\ControlRoom;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 1.5: the Control room – read-only checks, kept, reds to the Today of the people who fix them. */
class ControlRoomTest extends TestCase
{
    public function test_check_now_keeps_a_run_and_a_get_never_writes(): void
    {
        $before = DB::table('sys_control_runs')->count();
        $g = $this->actingAs($this->owner)->getJson('/api/control')->assertOk()->json();
        $this->assertSame($before, DB::table('sys_control_runs')->count(), 'opening the page never runs or writes');
        $this->assertCount(count(ControlRoom::CHECKS), $g['rows']);

        $d = $this->postJson('/api/control/run')->assertOk()->json();
        $this->assertSame($before + 1, DB::table('sys_control_runs')->count(), 'Check now keeps the run');
        $this->assertNotNull($d['run_at']);
        foreach ($d['rows'] as $r) { $this->assertContains($r['status'], ['ok', 'warn', 'red'], $r['key'] . ' ran'); $this->assertNotEmpty($r['fix']); }
        $this->assertSame($d['reds'], count(array_filter($d['rows'], fn ($r) => $r['status'] === 'red')));
        $this->assertNotEmpty($this->getJson('/api/control')->json('history'));
    }

    public function test_fba_skus_of_the_last_report_without_a_product_are_counted(): void
    {
        $f = fn ($t, $d) => \App\Services\RecordService::fillNotNull($t, $d);
        $br = (int) DB::table('t_branches')->insertGetId($f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '9', 'shop_name' => 'FBA shop', 'iso_branch' => 'F9', 'f_active' => 1]));
        DB::table('t_product_vendors')->insert($f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'AUDIT-LINKED-1', 'f_active' => 1]));
        foreach (['AUDIT-NOT-LINKED-1', 'AUDIT-LINKED-1'] as $k) DB::table('fin_fba_stock_snapshots')->insert($f('fin_fba_stock_snapshots', ['branch_id' => $br, 'snapshot_date' => date('Y-m-d'), 'sku' => $k]));
        $r = collect($this->actingAs($this->owner)->postJson('/api/control/run')->assertOk()->json('rows'))->firstWhere('key', 'fba_linked');
        $this->assertSame(['warn', '1 not linked'], [$r['status'], $r['value']], json_encode($r));
    }

    public function test_a_red_goes_to_the_today_of_who_fixes_it_and_nobody_else(): void
    {
        $res = ['trial_balance' => ['status' => 'red', 'value' => 'differs by 5.00', 'detail' => 'Audit: debits are not credits'], 'events' => ['status' => 'ok', 'value' => 'none', 'detail' => 'fine']];
        DB::table('sys_control_runs')->insert(['fk_id_ent' => 1, 'run_at' => now(), 'results_json' => json_encode($res), 'reds' => 1, 'warns' => 0, 'ms' => 1]);
        $fin = $this->makeUser('FINANCE'); $va = $this->makeUser('VA');
        $l = collect($this->actingAs($fin)->getJson('/api/today')->json('lines'))->firstWhere('kind', 'control');
        $this->assertNotNull($l, 'finance fixes the books'); $this->assertStringContainsString('Books balance', $l['title']); $this->assertSame('#/ledger', $l['url']);
        $this->assertNull(collect($this->actingAs($va)->getJson('/api/today')->json('lines'))->firstWhere('kind', 'control'), 'a VA never gets the books');
        $this->getJson('/api/control')->assertStatus(403);
        $this->postJson('/api/control/run')->assertStatus(403);
        $this->assertSame('red', collect($this->actingAs($this->owner)->getJson('/api/control')->json('rows'))->firstWhere('key', 'trial_balance')['status']);
        $this->assertSame('none', collect($this->getJson('/api/control')->json('rows'))->firstWhere('key', 'bank')['status'], 'a check not in the run says so');
    }
}
