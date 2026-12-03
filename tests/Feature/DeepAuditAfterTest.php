<?php

namespace Tests\Feature;

use App\Http\Controllers\AppController;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** After the deep audit (04-12), the "noted for later" list: a step of a purchase belongs to one; a GET never writes; one menu line per screen; a partner's own screens only for a partner login. */
class DeepAuditAfterTest extends TestCase
{
    public function test_a_step_needs_its_purchase_and_takes_the_cycle_from_the_po(): void
    {
        $this->actingAs($this->owner); $f = fn ($t, $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $this->postJson('/api/record/t_src_qc', ['values' => ['qty_submitted' => 5]])->assertStatus(422)->assertJsonValidationErrors(['fk_id_po']);
        $cy = $f('t_src_cycles', ['fk_id_ent' => 1, 'cycle_code' => 'CYC-AUD-1', 'f_active' => 1, 'skipped_steps' => 'qc,samples']);
        $po = $f('t_src_po', ['fk_id_ent' => 1, 'fk_id_cycle' => $cy, 'po_code' => 'PO-AUD-1', 'po_number' => 'PO-AUD-1', 'f_active' => 1]);
        // reading the cycle never writes
        $f('t_src_samples', ['fk_id_cycle' => $cy, 'f_active' => 1]); $n = DB::table('sys_audit_log')->count();
        $this->getJson('/api/buying')->assertOk();
        $this->assertSame('qc,samples', DB::table('t_src_cycles')->where('id', $cy)->value('skipped_steps'), 'a GET never writes');
        $this->assertSame($n, DB::table('sys_audit_log')->where('action', '<>', 'LOGIN')->count() + DB::table('sys_audit_log')->where('action', 'LOGIN')->count());
        // saving a step: the cycle comes from its PO, and the skipped steps that now have a record are un-skipped – stored now
        $id = (int) $this->postJson('/api/record/t_src_qc', ['values' => ['fk_id_po' => $po, 'qty_submitted' => 5]])->assertOk()->json('id');
        $this->assertSame($cy, (int) DB::table('t_src_qc')->where('id', $id)->value('fk_id_cycle'));
        $this->assertSame('', (string) DB::table('t_src_cycles')->where('id', $cy)->value('skipped_steps'));
    }

    public function test_one_menu_line_per_screen_and_partner_screens_only_with_a_portal(): void
    {
        $this->actingAs($this->owner);
        foreach (AppController::menu('OWNER') as $sec) { $r = array_column(array_filter($sec['items'], fn ($i) => ! $i['soon']), 'route'); $this->assertSame(count($r), count(array_unique($r)), 'section ' . ($sec['name'] ?? '') . ' has one line per screen'); }
        $all = collect(AppController::menu('OWNER'))->flatMap(fn ($s) => array_column($s['items'], 'route'))->all();
        $this->assertNotContains('#/my-portal', $all); $this->assertNotContains('#/my-invoices', $all); $this->assertNotContains('#/my-sales', $all);
        $acc = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Portal', 'sur_name' => 'Partner']));
        DB::table('t_inv_parties')->insert(RecordService::fillNotNull('t_inv_parties', ['fk_id_ent' => 1, 'fk_id_account' => $acc, 'f_portal_access' => 1, 'f_active' => 1]));
        DB::table('t_users')->where('id', $this->owner->id)->update(['fk_id_account' => $acc]); $this->actingAs($this->owner->fresh());
        $this->assertContains('#/my-portal', collect(AppController::menu('OWNER'))->flatMap(fn ($s) => array_column($s['items'], 'route'))->all(), 'a login with a partner portal sees his own screens');
        $this->assertStringContainsString('Also called: Reconciliation', (string) collect(AppController::menu('OWNER'))->flatMap(fn ($s) => $s['items'])->firstWhere('route', '#/bank')['about']);
    }
}
