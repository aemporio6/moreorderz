<?php

namespace Tests\Feature;

use App\Services\LoginHelp;
use App\Services\PartnerOnboarding;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 08:41: a login that cannot get in is shown with its reason and one press that fixes it. */
class LoginHelpTest extends TestCase
{
    public function test_a_blocked_partner_is_listed_and_one_press_lets_him_in(): void
    {
        \App\Services\Choices::set('PARTNER_PAPERS_BEFORE_LOGIN', 'YES', 1);      // only the strict way can block
        $acc = DB::table('t_account')->insertGetId(\App\Services\RecordService::fillNotNull('t_account', ['first_name' => 'Zz', 'sur_name' => 'Blocked']));
        $p = $this->makeUser('PARTNER'); DB::table('t_users')->where('id', $p->id)->update(['fk_id_account' => $acc, 'display_name' => 'Zz Blocked']);
        $row = collect(LoginHelp::problems())->firstWhere('id', (int) $p->id);
        $this->assertNotNull($row); $this->assertSame('ONBOARDING', $row['fix'][0]); $this->assertStringContainsString('partner papers', $row['problem']);
        $this->actingAs($this->owner);
        $this->assertContains((int) $p->id, array_column($this->getJson('/api/security')->assertOk()->json('login_help'), 'id'));
        $this->postJson("/api/security/{$p->id}/login-fix", ['fix' => 'ONBOARDING'])->assertOk();
        $this->assertNull(PartnerOnboarding::blocked(DB::table('t_users')->where('id', $p->id)->first()));
        $this->assertNull(collect(LoginHelp::problems())->firstWhere('id', (int) $p->id));      // gone from the list
        $m = $this->makeUser('MANAGER'); $this->actingAs($m); $this->postJson("/api/security/{$p->id}/login-fix", ['fix' => 'ONBOARDING'])->assertStatus(403);
    }
}
