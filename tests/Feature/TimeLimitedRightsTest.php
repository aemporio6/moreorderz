<?php

namespace Tests\Feature;

use App\Services\AccessCards;
use App\Services\Perm;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 11.8: "Money for 3 days" – rights given for a while go back by themselves, in the history, and both sides are told. */
class TimeLimitedRightsTest extends TestCase
{
    public function test_a_right_given_for_days_works_until_its_last_day_then_goes_back_by_itself(): void
    {
        $va = $this->makeUser('VA'); $this->actingAs($this->owner);
        $tick = collect(AccessCards::card($va->id)['ticks'])->first(fn ($t) => $t['state'] === 'off');
        $this->postJson("/api/access-cards/{$va->id}", ['ticks' => [$tick['key'] => true], 'for_days' => 3, 'risk_confirm' => ''])->assertOk();
        $tmp = AccessCards::card($va->id)['temporary']; $this->assertCount(1, $tmp); $this->assertSame(date('Y-m-d', strtotime('+3 days')), $tmp[0]['until']);
        $code = DB::table('mo_user_perms')->where('user_id', $va->id)->value('perm_code'); $fresh = DB::table('t_users')->find($va->id);
        $this->assertTrue(Perm::has($fresh, $code)); $this->assertSame(0, AccessCards::expire());      // still inside its days
        DB::table('mo_user_perms')->where('user_id', $va->id)->update(['until' => date('Y-m-d', strtotime('-1 day'))]); Perm::flush();
        $this->assertFalse(Perm::has($fresh, $code));      // the day after: no longer counted
        $this->assertSame(1, AccessCards::expire()); $this->assertSame(0, DB::table('mo_user_perms')->where('user_id', $va->id)->count());
        $this->assertTrue(DB::table('sys_audit_log')->where('table_name', 'mo_user_perms')->where('action', 'DELETE')->where('reason', 'like', 'Time-limited access ended%')->exists());
        $this->assertTrue(DB::table('tm_messages')->where('user_id', $va->id)->where('channel', 'INAPP')->where('text', 'like', 'Your time-limited access ended%')->exists());
        $this->assertSame(0, AccessCards::expire());
        $this->assertStringContainsString('ac-for', (string) file_get_contents(public_path('app/app.js')));
    }
}
