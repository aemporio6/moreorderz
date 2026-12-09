<?php

namespace Tests\Feature;

use App\Services\RecordFace;
use App\Services\RecordService;
use App\Services\Registry;
use App\Services\ShipmentMatch;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 02:23: a paper is known by its face (cartons, amount, supplier, goods), found by any of it, and recognised by the agent. */
class RecordFaceTest extends TestCase
{
    private function shipment(string $code, int $cartons, float $kg, float $cbm, ?string $container = null): int
    {
        $sup = (int) (DB::table('t_src_suppliers')->where('supplier_name', 'Face Test Supplier')->value('id') ?: DB::table('t_src_suppliers')->insertGetId(RecordService::fillNotNull('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_name' => 'Face Test Supplier', 'supplier_code' => 'FTS', 'f_active' => 1])));
        return (int) DB::table('t_src_shipments')->insertGetId(RecordService::fillNotNull('t_src_shipments', ['fk_id_ent' => 1, 'shipment_code' => $code, 'fk_id_supplier' => $sup, 'actual_cartons' => $cartons, 'total_gross_weight' => $kg, 'total_cbm' => $cbm, 'container_number' => $container, 'status' => 'IN_TRANSIT', 'f_active' => 1, 'fk_id_po' => 0]));
    }

    public function test_a_paper_has_a_face_and_is_found_by_any_part_of_it(): void
    {
        $this->actingAs($this->owner);
        $a = $this->shipment('SH-26-901', 247, 1850, 12.5); $b = $this->shipment('SH-26-902', 93, 640, 4.2);
        $face = RecordFace::of('t_src_shipments', $a);
        $this->assertStringContainsString('SH-26-901', $face); $this->assertStringContainsString('Face Test Supplier', $face);
        $this->assertStringContainsString('247 cartons', $face); $this->assertStringContainsString('1,850 kg', $face); $this->assertStringContainsString('12.5 CBM', $face);
        $this->assertNull(RecordFace::expr('cat_country'), 'a plain list keeps its own name');
        $f = ['source' => 'table:t_src_shipments', 'type' => 'select', 'field_name' => 'fk_id_shipment', 'column_name' => 'fk_id_shipment'];
        $by = fn (string $q) => array_map(fn ($o) => (int) $o[0], Registry::options($f, 1, $q));
        $this->assertSame([$a], $by('247 cartons'), 'found by its cartons');
        $this->assertSame([$b], $by('640 kg'), 'found by its weight');
        $this->assertContains($a, $by('Face Test')); $this->assertContains($b, $by('Face Test'));
        $this->assertStringContainsString('247 cartons', collect(Registry::options($f, 1, 'SH-26-901'))->first()[1], 'the dropdown shows the face');
        $this->assertSame([$a], $by('cartons 247'), 'words in any order');
        $this->assertSame([$a], $by('1850'), '1850 finds 1,850 kg');
        $sf = RecordService::formOfTable('t_src_shipments');
        $hit = $this->getJson('/api/capture/find?' . http_build_query(['kind' => $sf, 'q' => '247 face']))->assertOk()->json('items');
        $this->assertSame($a, $hit[0]['entity_id'], 'the agent finds a paper by any part of its face'); $this->assertStringContainsString('247 cartons', $hit[0]['title']);
    }

    public function test_the_agent_recognises_a_shipping_invoice_by_its_figures_or_says_it_is_new(): void
    {
        $this->actingAs($this->owner);
        $a = $this->shipment('SH-26-911', 247, 1850, 12.5); $this->shipment('SH-26-912', 100, 900, 6, 'MSKU1234567');
        $sup = DB::table('t_src_suppliers')->where('supplier_name', 'Face Test Supplier')->first();
        $text = "COMMERCIAL INVOICE\nTotal packages: 247 CTNS\nG.W. 1,850.00 KGS  Measurement 12.50 CBM\nTotal USD 9,193.00";
        [$p, $facts] = ShipmentMatch::propose(1, $text, ['amount' => 9193.0, 'date' => null], $sup, 'Commercial invoice');
        $this->assertSame($a, $p[0]['entity_id']); $this->assertGreaterThanOrEqual(60, $p[0]['score']);
        $this->assertStringContainsString('247 cartons', $p[0]['why']); $this->assertStringContainsString('247 cartons', $p[0]['title'], 'the face, not a bare number');
        $this->assertSame('247 cartons, 1,850 kg, 12.5 CBM', $facts['shipping']);
        [$p2] = ShipmentMatch::propose(1, "Container MSKU1234567 arrived at the port", [], null, 'Other');
        $this->assertSame(99, $p2[0]['score'], 'a written container number decides');
        [$p3] = ShipmentMatch::propose(1, "Packing list 55 cartons 300 kgs 2.1 CBM", [], null, 'Packing list');
        $new = collect($p3)->firstWhere('action', 'form');
        $this->assertNotNull($new); $this->assertSame(55, $new['preset']['actual_cartons']);
        $this->assertSame([[], []], ShipmentMatch::propose(1, 'Thanks for your order', [], null, 'Other'), 'not a shipping paper: nothing');
    }
}
