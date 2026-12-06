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
}
