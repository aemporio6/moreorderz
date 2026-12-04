<?php

namespace Tests\Feature;

use App\Services\PersonRoles;
use App\Services\Registry;
use Tests\TestCase;

/** Deep audit 04-12 (forms): a box that belongs to another record and that nothing fills is marked "dead" (not shown empty on a new record); a person's roles are typed on the form and saved. */
class DeepAuditFormsTest extends TestCase
{
    public function test_dead_boxes_are_marked_and_roles_are_typed_and_saved(): void
    {
        $this->actingAs($this->owner);
        $f = fn (string $form) => collect(Registry::definition($form, 'OWNER')['sections'])->flatMap(fn ($s) => $s['fields'])->keyBy('name');
        $party = $f('party');
        $this->assertFalse($party['roles']['readonly'], 'roles can be chosen'); $this->assertFalse($party['roles']['dead']);
        $this->assertTrue($party['display_name']['readonly'], 'a box that nothing fills is not typed'); $this->assertFalse($party['companies']['readonly'], '8.2b: companies are kept by PersonChildren – typed here'); $this->assertTrue($party['first_name']['stored']); $this->assertFalse($party['first_name']['dead']);
        $this->assertFalse($f('product')['stock']['required'], 'a figure worked out from the ledger is never asked for');
        $this->assertSame([5, 7], PersonRoles::given(['roles' => '5,7']), 'the Roles box of the person form is saved');
        foreach (['t_src_po', 'supplier', 'brand', 'location'] as $form) foreach ($f($form) as $n => $x) if ($x['required']) $this->assertFalse($x['dead'], "$form.$n is required and can be typed");
    }

    public function test_selling_a_record_is_headed_by_its_name_and_a_sale_is_not_asked_for_refund_details(): void
    {
        $this->actingAs($this->owner);
        $p = (int) \Illuminate\Support\Facades\DB::table('t_product_vendors')->insertGetId(\App\Services\RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'AUD-SKU-1', 'product_name_vendor' => 'Audit bowl', 'f_active' => 1]));
        $this->assertSame('AUD-SKU-1 · Audit bowl', $this->getJson('/api/page/' . config('mo.product_form', 'product') . "/$p")->assertOk()->json('title'));
        $sl = collect(Registry::fields('sale_line'))->keyBy('field_name');
        foreach (['refund_loss_nature', 'refund_loss_amount', 'refund_reason'] as $n) { $this->assertFalse((bool) $sl[$n]['required'], $n); $this->assertSame('refunded_at!=', $sl[$n]['required_if']); }
        foreach ([['customer_case', 'fk_id_t_users'], ['sale_refund_proposal', 'decided_by'], ['sale_line', 'refunded_by']] as [$f, $c]) $this->assertSame('table:t_users', collect(Registry::fields($f))->first(fn ($x) => $x['column_name'] === $c)['source'], "$f.$c");
        // a saved number whose record is gone says so – never a bare number
        $s = (int) \Illuminate\Support\Facades\DB::table('t_branches')->insertGetId(\App\Services\RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'f_active' => 1, 'fk_id_default_carrier' => 987654]));
        $f = collect($this->getJson("/api/page/shop/$s")->assertOk()->json('sections'))->flatten(1)->firstWhere('label', 'Default carrier');
        $this->assertStringContainsString('No longer in the list', (string) ($f['shown'] ?? ''));
    }

    public function test_an_empty_form_is_never_saved(): void
    {
        $this->actingAs($this->owner); $n = \Illuminate\Support\Facades\DB::table('cat_country')->count();
        $this->postJson('/api/record/cat_country', ['values' => []])->assertStatus(422);
        $this->postJson('/api/record/fin_opening_balance', ['values' => ['amount' => '']])->assertStatus(422);
        $this->assertSame($n, \Illuminate\Support\Facades\DB::table('cat_country')->count(), 'a country without a name is not made');
        $this->postJson('/api/record/cat_country', ['values' => ['country_name' => 'Auditland', 'iso_code' => 'AU9']])->assertOk();
    }
}
