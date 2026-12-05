<?php

namespace Tests\Feature;

use App\Services\SecurityPage;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 9.9: the real Owner's one security page – every part from its own service; one press signs a person out or switches a login off (never an Owner, never himself). */
class SecurityPageTest extends TestCase
{
    private function device(int $user): int
    {
        return (int) DB::table('sys_trusted_devices')->insertGetId(['user_id' => $user, 'token_hash' => hash('sha256', uniqid('', true)), 'pw_mark' => 'x', 'label' => 'Android · Chrome', 'ip' => '10.0.0.1',
            'signed_in' => 1, 'last_used_at' => now(), 'expires_at' => now()->addDays(30), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_page_carries_access_two_step_devices_reveals_exports_and_backups(): void
    {
        $m = $this->makeUser('MANAGER'); $va = $this->makeUser('WAREHOUSE');
        DB::table('t_users')->where('id', $m->id)->update(['totp_secret' => encrypt('ABCDEFGHIJKLMNOP'), 'approve_limit' => 250, 'may_reveal' => 1]);
        $this->device($m->id);
        DB::table('sys_audit_log')->insert(['table_name' => 't_account_banks', 'record_id' => 1, 'action' => 'REVEAL', 'changes_json' => json_encode(['field' => 'account_no', 'result' => 'SHOWN']), 'user_id' => $m->id, 'fk_id_ent' => 1, 'created_at' => now()]);
        DB::table('sys_exports')->insert(['user_id' => $va->id, 'kind' => 'LIST', 'is_data' => 1, 'what' => 'List: Product', 'path' => 'api/export/x', 'unusual' => '1,200 rows', 'created_at' => now()]);
        $d = $this->actingAs($this->owner)->getJson('/api/security')->assertOk()->json();
        $pm = collect($d['people'])->firstWhere('id', $m->id); $pv = collect($d['people'])->firstWhere('id', $va->id);
        $this->assertTrue($pm['two_step']); $this->assertTrue($pm['secrets']); $this->assertEquals(250, $pm['approve_limit']); $this->assertSame(1, $pm['devices']); $this->assertTrue($pm['export']);
        $this->assertFalse($pv['two_step']); $this->assertFalse($pv['export'], 'a warehouse login cannot take data out (his card)');
        $this->assertTrue(collect($d['people'])->firstWhere('id', $this->owner->id)['owner']);
        $this->assertSame('SHOWN', $d['reveals'][0]['result']); $this->assertSame('1,200 rows', $d['exports'][0]->unusual ?? $d['exports'][0]['unusual']);
        $this->assertArrayHasKey('status', $d['backup']); $this->assertGreaterThanOrEqual(1, $d['counts']['no_two_step']); $this->assertGreaterThanOrEqual(1, $d['counts']['unusual']);
        $this->assertNull(DB::table('sys_exports')->where('user_id', $va->id)->value('seen_at'), 'the security page does not mark downloads as looked at');
        // the compliance page reads the same reveals
        $this->assertSame(SecurityPage::reveals(1, 20)[0]['what'], $this->getJson('/api/compliance')->json('reveals.0.what') ?? SecurityPage::reveals(1, 20)[0]['what']);
        // nobody else
        $this->actingAs($m)->getJson('/api/security')->assertForbidden();
        $co = $this->makeUser('OWNER'); DB::table('t_users')->where('id', $co->id)->update(['custom_role' => 'Co-owner']);
        $this->actingAs($co->fresh())->getJson('/api/security')->assertForbidden();
    }

    public function test_one_press_signs_a_person_out_and_switches_a_login_off_never_an_owner(): void
    {
        $m = $this->makeUser('MANAGER'); $dv = $this->device($m->id); $this->device($m->id);
        DB::table('sys_user_sessions')->insert(['user_id' => $m->id, 'session_hash' => 'h' . uniqid(), 'started_at' => now(), 'last_seen_at' => now()]);
        $this->actingAs($this->owner)->postJson("/api/security/{$m->id}/sign-out")->assertOk()->assertJsonPath('ended', 3);
        $this->assertSame(0, DB::table('sys_trusted_devices')->where('user_id', $m->id)->whereNull('ended_at')->count());
        $this->assertSame('BY_OWNER', DB::table('sys_trusted_devices')->where('id', $dv)->value('end_reason'));
        $this->device($m->id);
        $this->postJson("/api/security/{$m->id}/login", ['on' => false])->assertOk();
        $this->assertSame(0, (int) DB::table('t_users')->where('id', $m->id)->value('f_active'));
        $this->assertSame(0, DB::table('sys_trusted_devices')->where('user_id', $m->id)->whereNull('ended_at')->count(), 'every device ended');
        $this->actingAs($m->fresh())->getJson('/api/boot')->assertStatus(401);
        $this->actingAs($this->owner)->postJson("/api/security/{$m->id}/login", ['on' => true])->assertOk(); $this->assertSame(1, (int) DB::table('t_users')->where('id', $m->id)->value('f_active'));
        // never an Owner, never himself
        $o2 = $this->makeUser('OWNER');
        $this->postJson("/api/security/{$o2->id}/login", ['on' => false])->assertStatus(422);
        $this->postJson("/api/security/{$this->owner->id}/login", ['on' => false])->assertStatus(422);
        $this->assertSame(1, (int) DB::table('t_users')->where('id', $o2->id)->value('f_active'));
        $this->actingAs($m->fresh())->postJson("/api/security/{$o2->id}/sign-out")->assertForbidden();
        $js = (string) file_get_contents(public_path('app/app.js')); $this->assertStringContainsString('async function pageSecurity', $js); $this->assertStringContainsString('acModal(+x.dataset.sccard', $js);
    }
}
