<?php

namespace Tests\Feature;

use App\Services\LabelDesigner;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** MR-0050: the brand's legal texts are kept once on the brand and flow onto labels. */
class BrandLegalLabelTest extends TestCase
{
    public function test_brand_texts_reach_the_label_and_the_company_stands_in_for_the_responsible_person(): void
    {
        $co = (int) DB::table('cat_company_house')->insertGetId(RecordService::fillNotNull('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Legal Co Ltd', 'trading_address' => '1 Mill Lane, Leeds', 'f_active' => 1]));
        $b = (int) DB::table('cat_brands')->insertGetId(RecordService::fillNotNull('cat_brands', ['fk_id_ent' => 1, 'brand_name' => 'LEGAL LEAVES', 'website' => 'https://www.legal-leaves.example', 'fk_id_company_house' => $co, 'f_active' => 1]));
        DB::table('cat_brands')->where('id', $b)->update(['compliance_marks' => 'UKCA · CE', 'legal_line' => 'Keep away from fire', 'responsible_person' => null]);
        $p = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'LG-1', 'product_name_vendor' => 'Legal brush', 'fk_id_brand' => $b, 'f_active' => 1]));
        $none = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'LG-0', 'product_name_vendor' => 'No brand', 'f_active' => 1])); DB::table('t_product_vendors')->where('id', $none)->update(['fk_id_brand' => null]);
        $v = LabelDesigner::values(1, $p);
        $this->assertSame(['LEGAL LEAVES', 'www.legal-leaves.example', 'Legal Co Ltd, 1 Mill Lane, Leeds', 'UKCA · CE', 'Keep away from fire'], [$v['brand'], $v['website'], $v['responsible'], $v['marks'], $v['legal']]);
        DB::table('cat_brands')->where('id', $b)->update(['responsible_person' => "EU Rep GmbH\nHauptstr. 1, Berlin"]); $this->assertSame('EU Rep GmbH, Hauptstr. 1, Berlin', LabelDesigner::values(1, $p)['responsible']);
        $this->assertSame(['', '', ''], [($n = LabelDesigner::values(1, $none))['brand'], $n['responsible'], $n['legal']]);
        $design = ['w' => 100, 'h' => 50, 'text' => '', 'barcode' => 'NONE', 'barcode_field' => 'sku', 'fields' => [['field' => 'sku', 'size' => 'big', 'caption' => false], ['field' => 'responsible', 'size' => 'small', 'caption' => true], ['field' => 'marks', 'size' => 'small', 'caption' => false], ['field' => 'website', 'size' => 'small', 'caption' => false]]];
        $html = LabelDesigner::pages(1, [$p], $design, 1)[0]; foreach (['Responsible person: ', 'EU Rep GmbH, Hauptstr. 1, Berlin', 'UKCA · CE', 'www.legal-leaves.example'] as $t) $this->assertStringContainsString($t, $html);
        $this->assertStringNotContainsString('Responsible', LabelDesigner::pages(1, [$none], $design, 1)[0], 'nothing to print: the line is left out');
        $this->actingAs($this->owner); $this->assertContains('legal_line', collect($this->getJson('/api/form/cat_brands')->assertOk()->json('sections'))->flatMap(fn ($s) => $s['fields'])->pluck('name')->all(), 'the brand form has the legal texts');
    }
}
