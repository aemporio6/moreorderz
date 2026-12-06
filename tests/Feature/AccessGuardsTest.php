<?php

namespace Tests\Feature;

use App\Services\AccessCards;
use App\Services\AccessReview;
use App\Services\Duties;
use App\Services\PartnerAccess;
use App\Services\Perm;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 11.9 separation of duties, 11.10 monthly access review, 11.11 partner access follows his agreement. */
class AccessGuardsTest extends TestCase
{
    public function test_one_person_on_both_sides_of_a_pair_is_shown_and_rung_once(): void
    {
        $va = $this->makeUser('VA');
        Perm::setUser($va->id, 'money.EXPENSE', 'GRANTED', 'test', null, $this->owner->id); Perm::setUser($va->id, 'money.approve', 'GRANTED', 'test', null, $this->owner->id);
        $c = Duties::conflicts(DB::table('t_users')->find($va->id)); $this->assertContains('PAY_APPROVE', array_column($c, 'key'));
        $this->assertSame([], Duties::conflicts(DB::table('t_users')->find($this->owner->id)));
        $this->assertNotEmpty(AccessCards::card($va->id)['duties']);
        $this->assertGreaterThanOrEqual(1, Duties::sweep()); $this->assertSame(0, Duties::sweep());
        $this->actingAs($this->owner); $this->assertNotNull(collect($this->getJson('/api/risk-activity')->assertOk()->json('duties'))->firstWhere('user_id', $va->id));
    }

    public function test_unused_rights_are_suggested_after_30_days_and_removed_with_one_press(): void
    {
        $va = $this->makeUser('VA'); DB::table('sys_audit_log')->where('table_name', 't_users')->where('record_id', $va->id)->update(['created_at' => now()->subDays(60)]);
        $this->actingAs($va); $this->postJson('/api/area-use', ['route' => '#/list/bank?x=1'])->assertOk();
        $area = DB::table('sys_area_use')->where('user_id', $va->id)->value('area'); $this->assertNotNull($area);
        $this->assertFalse(AccessReview::list()['ready']);      // still collecting
        DB::table('sys_area_use')->insert(['user_id' => $this->owner->id, 'area' => 'money', 'd' => now()->subDays(40)->format('Y-m-d'), 'hits' => 1]);
        $l = AccessReview::list(); $this->assertTrue($l['ready']);
        $mine = collect($l['rows'])->where('user_id', $va->id); $this->assertNotEmpty($mine); $this->assertNull($mine->firstWhere('area', $area));      // the area he used is not suggested
        $x = $mine->first(); $this->actingAs($va); $this->postJson('/api/access-review', ['user_id' => $va->id, 'area' => $x['area']])->assertStatus(403);
        $this->actingAs($this->owner); $this->postJson('/api/access-review', ['user_id' => $va->id, 'area' => $x['area']])->assertOk();
        $this->assertSame('hidden', collect(AccessCards::card($va->id)['areas'])->firstWhere('key', $x['area'])['level']);
    }

    public function test_a_partner_whose_agreement_ended_turns_view_only_by_itself_once(): void
    {
        $p = $this->makeUser('PARTNER'); $inv = (int) DB::table('t_account')->insertGetId(\App\Services\RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Test', 'sur_name' => 'Partner']));
        DB::table('fin_partner_users')->insert(['user_id' => $p->id, 'investor_id' => $inv, 'created_at' => now()]);
        $ag = DB::table('fin_investor_agreements')->insertGetId(\App\Services\RecordService::fillNotNull('fin_investor_agreements', ['investor_id' => $inv, 'company_id' => 1, 'scope' => 'POOL', 'status' => 'ACTIVE', 'effective_from' => now()->subYear()->format('Y-m-d'), 'effective_to' => null]));
        $this->assertSame(0, PartnerAccess::sweep());
        DB::table('fin_investor_agreements')->where('id', $ag)->update(['status' => 'ENDED', 'effective_to' => now()->subDay()->format('Y-m-d')]);
        $this->assertSame(1, PartnerAccess::sweep()); $this->assertSame(1, (int) DB::table('t_users')->where('id', $p->id)->value('view_only')); $this->assertSame(0, PartnerAccess::sweep());
        $this->assertTrue(DB::table('sys_audit_log')->where('reason', 'like', 'Partner agreement ended%')->exists());
    }
}
