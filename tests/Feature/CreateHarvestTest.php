<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 07-12 00:33: whatever we build that makes something is pulled into + Add by itself – each screen reports its own make-buttons. */
class CreateHarvestTest extends TestCase
{
    public function test_a_screens_make_buttons_appear_in_add_by_themselves_and_only_for_people_who_have_the_screen(): void
    {
        $this->actingAs($this->owner);
        $this->postJson('/api/create-harvest', ['route' => '#/shop-month/148/2026-11', 'screen' => 'Shop month file', 'items' => [
            ['label' => '+ Add file', 'id' => ''], ['label' => 'Book 50.00', 'id' => ''], ['label' => 'Month close', 'id' => ''], ['label' => 'Show history', 'id' => ''], ['label' => 'Add <x>', 'id' => 'bad id!'], ['label' => 'Add', 'id' => 'pfAdd'], ['label' => 'Add shipment▾? GuideNew shipment'], ['label' => 'Add the first one']]])->assertOk()->assertJson(['kept' => 4]);
        $this->assertSame('#/shop-month/2026-11', DB::table('sys_create_harvest')->value('route'));      // the screen, not the record
        $this->assertNull(DB::table('sys_create_harvest')->where('label', 'Add <x>')->value('btn_id'));
        $this->postJson('/api/create-harvest', ['route' => '#/shop-month/1/2026-11', 'items' => [['label' => 'Add file']]])->assertJson(['kept' => 0]);      // once per screen
        $this->postJson('/api/create-harvest', ['route' => 'javascript:alert(1)', 'items' => [['label' => 'Add file']]])->assertJson(['kept' => 0]);
        $c = collect($this->getJson('/api/boot')->json('create'));
        $f = $c->firstWhere('title', 'Add file – Shop month file'); $this->assertNotNull($f); $this->assertSame('Add file', $f['click']);
        $this->assertNull($c->firstWhere('title', 'Month close – Shop month file')); $this->assertNotNull($c->firstWhere('title', 'Book – Shop month file')); $this->assertNotNull($c->firstWhere('title', 'Add new – Shop month file'));
        $va = $this->makeUser('VA'); $this->actingAs($va);
        $this->assertNull(collect($this->getJson('/api/boot')->json('create'))->firstWhere('title', 'Add file – Shop month file'));      // not on a VA's menu
        $js = (string) file_get_contents(public_path('app/app.js')); $this->assertStringContainsString('crHarvest(want)', $js); $this->assertStringContainsString("api('create-harvest'", $js);
    }

    /** Owner 09-12 23:23: + Add has a value for every kind of variation (from the central list) and a new kind; the small screen adds it once. */
    public function test_add_has_variation_values_from_the_central_list(): void
    {
        $this->actingAs($this->owner);
        $titles = array_column(\App\Http\Controllers\AppController::createCatalogue('OWNER'), 'screen', 'title');
        $axes = \App\Services\VariationBuilder::axes(); $this->assertNotEmpty($axes);
        foreach ($axes as $a) $this->assertSame('#/variation-value/' . $a['axis'], $titles['Variation value – ' . $a['label']] ?? null, $a['label']);
        $this->assertSame('#/variation-value/AXIS', $titles['Kind of variation (new)'] ?? null);
        $ax = $axes[0]['axis'];
        $this->postJson("/api/variation-axes/$ax/value", ['label' => 'Zz Test Shade'])->assertOk()->assertJsonPath('message', 'Added to the list');
        $this->postJson("/api/variation-axes/$ax/value", ['label' => 'zz test shade'])->assertOk()->assertJsonPath('message', 'Already in the list – chosen');
    }
}
