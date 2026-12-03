<?php

namespace Tests\Feature;

use App\Services\DqScore;
use App\Services\Registry;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Deep audit 04-12 (Buy & Receive): the "Company" box of a record is the workspace, login boxes offer logins, a form is scored on its own table, a supplier's bank accounts show on the supplier. */
class DeepAuditBuyingTest extends TestCase
{
    public function test_the_company_box_of_a_record_is_the_workspace_and_never_a_legal_company(): void
    {
        $this->assertSame(0, DB::table('sys_registry')->whereIn('column_name', ['fk_id_ent', 'fk_id_enterprise'])->where('source', 'table:cat_company_house')->count());
        $this->actingAs($this->owner);
        $f = collect(Registry::fields('t_src_direct'))->firstWhere('field_name', 'company');
        $this->assertContains('1', array_column(Registry::options($f, 1), 0), 'the workspace is offered');
        $this->assertSame(1, (int) Registry::defaultValue($f, ['ent' => 1, 'user' => $this->owner->id]), 'and it is the default');
        // a legal-company box gets the main legal company of the workspace – or nothing, never the workspace number
        $b = collect(Registry::fields('brand'))->firstWhere('field_name', 'company'); DB::table('cat_company_house')->where('fk_id_ent', 1)->update(['f_tenant_main' => 0, 'f_active' => 0]);
        $this->assertNull(Registry::defaultValue($b, ['ent' => 1]));
        $co = (int) DB::table('cat_company_house')->insertGetId(RecordService::fillNotNull('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Audit Main Ltd', 'f_active' => 1, 'f_tenant_main' => 1]));
        $this->assertSame($co, Registry::defaultValue($b, ['ent' => 1]));
        // a number that is not a workspace is never stored as the workspace of a record
        $l = (int) DB::table('cat_inventory_locations')->insertGetId(RecordService::fillNotNull('cat_inventory_locations', ['fk_id_ent' => 1, 'location_name' => 'Audit shelf', 'f_active' => 1]));
        $this->postJson("/api/record/location/$l", ['values' => ['company' => 987654]]);
        $this->assertSame(1, (int) DB::table('cat_inventory_locations')->where('id', $l)->value('fk_id_ent'), 'the record stays in its workspace');
        $s = (int) DB::table('t_src_suppliers')->insertGetId(RecordService::fillNotNull('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_name' => 'Audit Two', 'supplier_code' => 'SUP-AUD-2', 'f_active' => 1]));
        $rec = $this->getJson("/api/page/supplier/$s")->assertOk()->json();
        $this->assertArrayHasKey('Bank accounts', $rec['sections'], 'the supplier page shows its bank accounts');
        $this->assertSame(0, DB::table('sys_registry')->where('form_key', 'supplier')->where('table_name', 't_account_banks')->count(), 'no dead bank boxes on the supplier form');
    }

    public function test_login_boxes_offer_logins_and_a_form_is_scored_on_its_own_table(): void
    {
        $this->actingAs($this->owner);
        foreach ([['t_src_po', 'approved_by'], ['t_src_grn', 'received_by'], ['src_research', 'fk_id_owner'], ['pick_task', 'assigned_to']] as [$fk, $col]) {
            $f = collect(Registry::fields($fk))->first(fn ($x) => $x['column_name'] === $col); $this->assertSame('table:t_users', $f['source'], "$fk.$col");
            $this->assertContains((string) $this->owner->id, array_column(Registry::options($f, 1), 0), "$fk.$col offers the login");
        }
        $m = DqScore::masterForms();
        foreach (['product' => 't_product_vendors', 'supplier' => 't_src_suppliers', 'src_cycle' => 't_src_cycles', 'task' => 'tasks'] as $form => $t) if (isset($m[$form])) $this->assertSame($t, $m[$form], $form);
        $this->assertSame('text', collect(Registry::fields('t_src_landed_cost'))->firstWhere('field_name', 'lc_code')['type']);
    }
}
