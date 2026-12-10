<?php

namespace Tests\Feature;

use App\Services\RecordService;
use App\Services\ScreenFilters;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 06:48: the PO list says which order each row is (no opening), every filter is there (product, forwarder, shipping, ETA, paid, received, QC, dates, amounts), and "Approved by" lists every Owner. */
class PoListFiltersTest extends TestCase
{
    public function test_po_list_face_filters_and_approvers(): void
    {
        $this->actingAs($this->owner);
        $sup = DB::table('t_src_suppliers')->insertGetId(['fk_id_ent' => 1, 'supplier_name' => 'Zz Face Supplier']);
        $po = DB::table('t_src_po')->insertGetId(['fk_id_ent' => 1, 'po_number' => 'PO-ZZFACE', 'po_date' => date('Y-m-d'), 'fk_id_supplier' => $sup, 'po_total' => 9193, 'status' => 'CONFIRMED', 'f_active' => 1, 'approved_by' => 'zz approver', 'notes' => "Order ref: Zz-Ref-13Jun2024\nmore"]);
        $other = DB::table('t_src_po')->insertGetId(['fk_id_ent' => 1, 'po_number' => 'PO-ZZOTHER', 'po_date' => date('Y-m-d'), 'fk_id_supplier' => $sup, 'po_total' => 10, 'status' => 'CONFIRMED', 'f_active' => 1]);
        DB::table('t_src_po_lines')->insert(['fk_id_ent' => 1, 'fk_id_po' => $po, 'sku' => 'ZZ-FACE-SKU', 'qty_ordered' => 247, 'unit_price' => 1, 'line_total' => 247, 'f_active' => 1]);
        $fw = DB::table('t_src_forwarders')->insertGetId(array_filter(['fk_id_ent' => 1, 'forwarder_name' => 'Zz Forwarder'], fn ($k) => \Illuminate\Support\Facades\Schema::hasColumn('t_src_forwarders', $k), ARRAY_FILTER_USE_KEY));
        DB::table('t_src_shipments')->insert(['fk_id_ent' => 1, 'shipment_code' => 'SH-ZZ', 'fk_id_po' => $po, 'fk_id_forwarder' => $fw, 'shipping_mode' => 'SEA', 'eta' => date('Y-m-d', strtotime('-2 days')), 'f_active' => 1]);
        $form = 't_src_po';
        $list = RecordService::list($form, ['q' => 'PO-ZZFACE']);
        $this->assertSame('po_card', $list['columns'][0]['name']);      // 07:21: the PO row says what it is, what is next, the money
        $c = $list['rows'][0]['po_card'];
        $this->assertStringContainsString('Zz Face Supplier', $c['meta']); $this->assertStringContainsString('Zz-Ref-13Jun2024', $c['meta']);
        $this->assertSame(247, $c['units']); $this->assertSame('9,193 ' . $list['rows'][0]['po_money']['cur'], $c['amount']);      // 07:44: amount under the number $this->assertStringContainsString('ZZ-FACE-SKU', $c['goods']); $this->assertStringContainsString('Wait for it to arrive', $c['next']); $this->assertTrue($c['late']);
        $this->assertSame(0, $list['rows'][0]['po_money']['pct']); $this->assertEquals(9193, $list['rows'][0]['po_money']['left']);
        $this->assertContains('On the way', $list['rows'][0]['po_chips']); $this->assertContains('Late', $list['rows'][0]['po_chips']);
        $this->assertStringContainsString('Zz-Ref-13Jun2024', \App\Services\RecordFace::of('t_src_po', $po));      // the dropdown face carries it too
        $idle = DB::table('t_src_suppliers')->insertGetId(['fk_id_ent' => 1, 'supplier_name' => 'Zz Idle Supplier']);
        $keys = array_column(ScreenFilters::forList($form), null, 'key');
        foreach (['v_product', 'v_forwarder', 'v_shipping', 'v_eta', 'v_paid', 'v_received'] as $k) $this->assertArrayHasKey($k, $keys, $k);
        $this->assertContains('Zz Forwarder', array_column($keys['v_forwarder']['options'], 1));
        $this->assertContains((string) $idle, array_column($keys['fk_id_supplier']['options'], 0));      // every supplier from the back end, even one with no PO (0)
        $second = $this->makeUser('OWNER'); DB::table('t_users')->where('id', $second->id)->update(['display_name' => 'Zz Second Owner']);
        $ap = array_column(ScreenFilters::forList($form)[array_search('approved_by', array_column(ScreenFilters::forList($form), 'key'))]['options'] ?? [], 1);
        $this->assertContains('Zz Second Owner', $ap);      // an Owner who approved nothing yet is there
        $rq = collect(ScreenFilters::forList('t_src_cycles'))->firstWhere('key', 'requested_by');      // 06:52: every person filter has every Owner, by id
        if ($rq) $this->assertContains([(string) $second->id, 'Zz Second Owner'], array_map(fn ($o) => [$o[0], $o[1]], $rq['options']));
        $ids = fn (array $f) => array_column(RecordService::list($form, ['filter' => $f, 'per_page' => 250])['rows'], 'id');
        $this->assertContains($po, $ids(['v_forwarder' => [(string) $fw]])); $this->assertNotContains($other, $ids(['v_forwarder' => [(string) $fw]]));
        $this->assertContains($po, $ids(['v_eta' => ['late']]));
        $this->assertContains($other, $ids(['v_shipping' => ['none']])); $this->assertNotContains($po, $ids(['v_shipping' => ['none']]));
        $this->assertContains($po, $ids(['v_product' => ['sku:ZZ-FACE-SKU']]));
        $this->assertContains($other, $ids(['v_paid' => ['none']]));
        $row = collect(RecordService::list($form, ['q' => 'PO-ZZFACE'])['rows'])->firstWhere('id', $po);      // 07:15: where it is + paid, worked out
        $this->assertSame('On the way', $row['stage']); $this->assertSame('Not paid', $row['paid_state']);
        $this->assertContains($po, $ids(['v_stage' => ['On the way']])); $this->assertNotContains($po, $ids(['v_stage' => ['Draft']]));
        $f2 = array_column(ScreenFilters::forList($form), null, 'key');
        $this->assertContains('Shipping', $f2['v_eta']['groups']); $this->assertContains('Money', $f2['v_paid']['groups']);      // 07:24: Buying / Shipping / Money / Goods groups
        $this->assertTrue($f2['v_stage']['shown']); $this->assertTrue($f2['d_po_date']['shown']);      // the asked-for filters are in the bar, not under More
        $this->assertSame('t_src_suppliers', \App\Services\Registry::table($f2['fk_id_supplier']['add'] ?? ''));      // + Add in the filter
        $this->assertTrue(DB::table('cat_payment_terms')->where('term_short', '30/50/20 TT')->exists());
        $this->assertSame(3, DB::table('cat_payment_term_lines')->where('fk_id_payment_term', DB::table('cat_payment_terms')->where('term_short', '30/50/20 TT')->value('id'))->count());
    }
}
