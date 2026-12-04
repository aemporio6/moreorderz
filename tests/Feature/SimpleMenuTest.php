<?php

namespace Tests\Feature;

use Tests\TestCase;

/** THE BIG PLAN 1.3: the simple menu – Today and the 7 jobs for everybody; "Everything" only for the Owner (or whoever is given menu.everything). */
class SimpleMenuTest extends TestCase
{
    public function test_simple_menu_for_everybody_everything_only_for_the_owner_or_by_right(): void
    {
        $o = $this->actingAs($this->owner)->getJson('/api/boot')->assertOk()->json();
        $this->assertSame(['Today', 'Buy', 'Receive', 'Listings', 'Send orders', 'Returns', 'Money', 'Close month'], array_column($o['menu_jobs'], 'name'));
        $this->assertTrue($o['everything']);
        $sections = array_column($o['menu'], 'name'); $inJobs = array_merge(...array_column($o['menu_jobs'], 'sections'));
        foreach (['Buying', 'Selling', 'Dispatch', 'Money', 'Month Close & Audit', 'Products & Listings'] as $s) { $this->assertContains($s, $sections); $this->assertContains($s, $inJobs, "$s is in a job"); }
        $va = $this->makeUser('VA');
        $v = $this->actingAs($va)->getJson('/api/boot')->assertOk()->json();
        $this->assertFalse($v['everything'], 'a VA gets only the simple menu'); $this->assertNotEmpty($v['menu_jobs']);
        \Illuminate\Support\Facades\DB::table('mo_user_perms')->insert(['user_id' => $va->id, 'perm_code' => 'menu.everything', 'effect' => 'GRANTED', 'reason' => 'given by the Owner', 'created_at' => now()]);
        $ref = new \ReflectionProperty(\App\Services\Perm::class, 'userPerms'); $ref->setValue(null, []);
        $this->assertTrue($this->actingAs($va)->getJson('/api/boot')->json('everything'), 'the Owner can give the full menu to a person');
    }
}
