<?php

namespace Tests\Feature;

use App\Services\OwnerWatch;
use App\Services\RecordService;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 16-12 15:54: the Owners are told on WhatsApp – sign-in, stuck at the sign-in, high-risk screen – nobody is stopped. */
class OwnerWatchTest extends TestCase
{
    private function f(string $t, array $d): int { return DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function toBoss(): array { return DB::table('tm_messages')->where('channel', 'WHATSAPP')->where('to_address', '447700900021')->orderBy('id')->pluck('text')->all(); }

    public function test_sign_in_stuck_and_danger_reach_the_owner_once_an_hour(): void
    {
        DB::table('sys_settings')->updateOrInsert(['setting_key' => 'OWNER_WATCH', 'fk_id_ent' => 0], ['setting_value' => 'ALL']); Settings::flush();
        $acc = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => 'OW1', 'first_name' => 'Boss', 'f_active' => 1, 'whatsapp_number' => '+447700900021']);
        DB::table('t_users')->where('id', $this->owner->id)->update(['fk_id_account' => $acc]);
        $va = $this->makeUser('VA'); $va = $va->fresh();

        OwnerWatch::signedIn($va, 'Android · Chrome', false); OwnerWatch::signedIn($va, 'Android · Chrome', false);
        $m = $this->toBoss(); $this->assertCount(1, $m, 'the first sign-in of the day only'); $this->assertStringContainsString('🔑', $m[0]); $this->assertStringContainsString('signed in', $m[0]);
        OwnerWatch::signedIn($va, 'Windows · Edge', true);
        $this->assertStringContainsString('NEW device', last($this->toBoss()));

        // 3 wrong passwords in 15 minutes → ⚠️ once
        foreach ([1, 2, 3, 4] as $i) { DB::table('sys_login_attempts')->insert(['login_id' => $va->login_id, 'ip' => '1.1.1.1', 'f_success' => 0, 'created_at' => now()]); OwnerWatch::failed($va->login_id, $va); }
        $stuck = array_values(array_filter($this->toBoss(), fn ($t) => str_contains($t, '⚠️')));
        $this->assertCount(1, $stuck); $this->assertStringContainsString('wrong password 3 times', $stuck[0]); $this->assertStringContainsString('/#/security', $stuck[0]);

        // a high-risk screen: told, the visit is still written (his work goes on)
        $id = \App\Services\RiskMap::visit($va, '#/list/bank', 'Bank accounts', '1.1.1.1');
        $this->assertGreaterThan(0, (int) $id);
        $this->assertStringContainsString('🔴', last($this->toBoss())); $this->assertStringContainsString('Bank accounts', last($this->toBoss()));

        // an Owner's own sign-in is never reported; OFF = nothing
        $n = count($this->toBoss()); OwnerWatch::signedIn($this->owner, 'Mac', true); $this->assertCount($n, $this->toBoss());
        DB::table('sys_settings')->updateOrInsert(['setting_key' => 'OWNER_WATCH', 'fk_id_ent' => 0], ['setting_value' => 'OFF']); Settings::flush();
        OwnerWatch::danger($va, '#/partners', 'Partners'); $this->assertCount($n, $this->toBoss());
    }
}
