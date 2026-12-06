<?php

namespace Tests\Feature;

use App\Services\RiskMap;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 11.1 / 11.2 (owner 06-12 20:53): low / medium / high risk per screen; visits to high-risk screens kept and shown to the Owner. */
class RiskMapTest extends TestCase
{
    public function test_levels_visits_and_the_owners_changes(): void
    {
        $this->assertSame('LOW', RiskMap::level('#/today'));
        $this->assertSame('HIGH', RiskMap::level('#/rec/fin_withdrawal/3'));
        $this->assertSame('HIGH', RiskMap::level('#/security'));
        $this->assertSame('MEDIUM', RiskMap::level('#/list/products'));
        $m = $this->makeUser('MANAGER');
        $id = $this->actingAs($m)->postJson('/api/risk/visit', ['route' => '#/security', 'title' => 'Security'])->assertOk()->json('id');
        $this->assertNotNull($id);
        $this->postJson('/api/risk/visit', ['route' => '#/security', 'id' => $id, 'seconds' => 42])->assertOk();
        $this->assertSame(42, (int) DB::table('sys_risk_visits')->where('id', $id)->value('seconds'));
        $this->assertNull($this->postJson('/api/risk/visit', ['route' => '#/today'])->json('id'), 'a low screen is not kept');
        $this->getJson('/api/risk-map')->assertForbidden();
        $this->assertNull($this->actingAs($this->owner)->postJson('/api/risk/visit', ['route' => '#/security'])->json('id'), 'never the Owner himself');
        $d = $this->getJson('/api/risk-map')->assertOk()->json();
        $this->assertSame($m->id, $d['visits'][0]['user_id']);
        $this->postJson('/api/risk-map', ['key' => '#/today', 'level' => 'HIGH'])->assertOk();
        \App\Services\Settings::flush(); $this->assertSame('HIGH', RiskMap::level('#/today'));
        $this->actingAs($m)->postJson('/api/risk-map', ['key' => '#/today', 'level' => 'LOW'])->assertForbidden();
        $this->assertArrayHasKey('risk', $this->actingAs($this->owner)->getJson('/api/boot')->json());
        $js = (string) file_get_contents(public_path('app/app.js'));
        foreach (['function riskOf(route)', 'High-risk area.', 'async function pageRiskMap('] as $x) $this->assertStringContainsString($x, $js);
    }

    public function test_a_save_on_a_high_risk_screen_keeps_the_picture_of_the_screen(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $img = 'data:image/png;base64,' . base64_encode((string) file_get_contents(base_path(\App\Services\Brand::SEAL)));
        $m = $this->makeUser('MANAGER');
        $id = $this->actingAs($m)->postJson('/api/risk/evidence', ['route' => '#/rec/fin_withdrawal/5', 'key' => 'fin_withdrawal', 'id' => 5, 'image' => $img])->assertOk()->json('id');
        $this->assertNotNull($id); $this->assertSame(5, (int) DB::table('sys_risk_evidence')->where('id', $id)->value('record_id'));
        $this->assertNull($this->postJson('/api/risk/evidence', ['route' => '#/today', 'image' => $img])->json('id'), 'only high-risk screens');
        $this->postJson('/api/risk/evidence', ['route' => '#/security', 'image' => 'data:image/png;base64,AAAA'])->assertStatus(422);
        $this->get("/api/risk/evidence/$id")->assertForbidden();
        $this->actingAs($this->owner); $this->get("/api/risk/evidence/$id")->assertOk();
        $this->assertSame($id, $this->getJson('/api/risk-map')->json('evidence.0.id'));
        $js = (string) file_get_contents(public_path('app/app.js')); foreach (['function rkWatch(path, opt)', 'html2canvas/1.4.1'] as $x) $this->assertStringContainsString($x, $js);
    }
}
