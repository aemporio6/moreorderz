<?php

namespace Tests\Feature;

use App\Services\RiskActivity;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 11.4: the Owner's Risk activity page – each person on 🔴 screens and records, and the odd things ring the bell once. */
class RiskActivityTest extends TestCase
{
    public function test_night_work_many_deletes_exports_new_place_and_long_stays_are_seen_and_rung_once(): void
    {
        $va = $this->makeUser('VA'); $own = $this->owner;
        $n = now('Asia/Karachi')->setTime(2, 30); if ($n->isFuture()) $n = $n->subDay(); $night = $n->setTimezone('UTC')->format('Y-m-d H:i:s');      // the last 02:30 – always within a day
        $d = now('Asia/Karachi')->setTime(12, 0); if ($d->isFuture()) $d = $d->subDay(); $day = $d->setTimezone('UTC')->format('Y-m-d H:i:s');      // the last midday in Pakistan – never night, whatever hour the test runs
        $log = fn ($u, $t, $a, $at, $c = []) => DB::table('sys_audit_log')->insert(['fk_id_ent' => 1, 'table_name' => $t, 'record_id' => 5, 'action' => $a, 'changes_json' => json_encode($c), 'reason' => 'test', 'user_id' => $u, 'ip' => '1.1.1.1', 'created_at' => $at]);
        $log($va->id, 'fin_expenses', 'UPDATE', $night);
        for ($i = 0; $i < 10; $i++) $log($va->id, 't_products', 'DELETE', $day);
        $log($va->id, 'fin_bank_transactions', 'EXPORT', $day, ['rows' => 900]);
        $log($own->id, 'fin_expenses', 'DELETE', $night);      // the Owner himself is never on this page
        DB::table('sys_risk_visits')->insert([['user_id' => $va->id, 'fk_id_ent' => 1, 'route' => '#/bank', 'title' => 'Bank', 'level' => 'HIGH', 'ip' => '9.9.9.9', 'started_at' => now()->subDays(20), 'seconds' => 60],
            ['user_id' => $va->id, 'fk_id_ent' => 1, 'route' => '#/bank', 'title' => 'Bank', 'level' => 'HIGH', 'ip' => '8.8.8.8', 'started_at' => now()->subHours(3), 'seconds' => 2400]]);
        $kinds = array_column(RiskActivity::odd(7), 'kind');
        foreach (['NIGHT', 'DELETES', 'BIG_EXPORT', 'NEW_PLACE', 'LONG_STAY'] as $k) $this->assertContains($k, $kinds, $k);
        $this->assertStringContainsString('02:30', collect(RiskActivity::odd(7))->where('user_id', $va->id)->where('kind', 'NIGHT')->pluck('text')->implode(' | '));      /* run at night (Pakistan) the other actions of this test are night work too – another group */
        $this->actingAs($own); $p = $this->getJson('/api/risk-activity?days=7')->assertOk()->json();
        $row = collect($p['people'])->firstWhere('user_id', $va->id);
        $this->assertSame([10, 1, 1, 1], [$row['deletes'], $row['exports'], $row['night'], $row['high_changes']]);
        $this->assertNull(collect($p['people'])->firstWhere('user_id', $own->id));
        $n = RiskActivity::sweep(); $this->assertGreaterThanOrEqual(4, $n); $this->assertSame(0, RiskActivity::sweep());      // rung once
        $this->actingAs($va); $this->getJson('/api/risk-activity')->assertStatus(403);
        $this->assertStringContainsString('pageRiskActivity(', (string) file_get_contents(public_path('app/app.js')));
    }
}
