<?php

namespace Tests\Feature;

use App\Services\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 11.5 (owner 06-12 20:53): giving a high-risk power asks twice – a mis-press changes nothing. */
class RiskConfirmTest extends TestCase
{
    public function test_a_high_risk_power_needs_the_second_yes(): void
    {
        DB::table('sys_settings')->updateOrInsert(['setting_key' => 'RISK_CONFIRM', 'fk_id_ent' => 0], ['setting_value' => 'ON']); Settings::flush();
        $this->actingAs($this->owner); $va = $this->makeUser('VA');
        $r = $this->postJson("/api/access-cards/$va->id", ['areas' => ['money' => 'edit']])->assertStatus(428)->json();
        $this->assertSame('RISK_CONFIRM', $r['need']); $this->assertStringContainsString('Money: may change everything there', $r['items'][0]);
        $this->assertNotSame('edit', collect($this->getJson("/api/access-cards/$va->id")->json('card.areas'))->firstWhere('key', 'money')['level'], 'nothing given yet');
        $this->postJson("/api/access-cards/$va->id", ['areas' => ['money' => 'edit'], 'risk_confirm' => 'wrong'])->assertStatus(428);
        $this->postJson("/api/access-cards/$va->id", ['areas' => ['money' => 'edit'], 'risk_confirm' => $r['token']])->assertOk();
        $this->assertSame('edit', collect($this->getJson("/api/access-cards/$va->id")->json('card.areas'))->firstWhere('key', 'money')['level']);
        $this->postJson("/api/access-cards/$va->id", ['areas' => ['stock' => 'view']])->assertOk();      // a low-risk change saves at once
    }

    public function test_the_role_change_wizard_shows_gets_and_loses_and_can_drop_the_shops(): void
    {
        $this->actingAs($this->owner); $va = $this->makeUser('VA');
        $shop = (int) DB::table('t_branches')->value('id');
        if ($shop) DB::table('mo_user_scopes')->insert(['user_id' => $va->id, 'kind' => 'SHOP', 'ref_id' => $shop, 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $p = $this->getJson("/api/access-cards/$va->id/role-preview?role=FINANCE")->assertOk()->json();
        $this->assertSame(['VA', 'FINANCE'], [$p['from'], $p['to']]); $this->assertTrue($p['risky']);
        $this->assertContains('Money', array_column($p['gets'], 'area'));
        $this->getJson("/api/access-cards/$va->id/role-preview?role=NOPE")->assertStatus(422);
        $this->postJson("/api/access-cards/$va->id", ['role' => 'FINANCE', 'keep_shops' => false])->assertOk();
        $this->assertSame('FINANCE', DB::table('t_users')->where('id', $va->id)->value('role_code'));
        $this->assertSame(0, DB::table('mo_user_scopes')->where('user_id', $va->id)->where('kind', 'SHOP')->count());
        $this->assertStringContainsString('role-preview?role=', (string) file_get_contents(public_path('app/app.js')));
    }
}
