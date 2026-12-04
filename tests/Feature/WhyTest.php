<?php

namespace Tests\Feature;

use App\Services\Why;
use Tests\TestCase;

/**
 * THE BIG PLAN 5.3: "why" on every number. tests/fixtures/figures.json is the sweep of every number tile of every screen
 * (tools/dev/audit-figures.cjs, 199 screens). Each tile must have its own rule (not the general one) and open its records –
 * its own link, a records screen from the why table, or the list right below it.
 */
class WhyTest extends TestCase
{
    public function test_every_tile_of_every_screen_has_its_why_and_opens_its_records(): void
    {
        $tiles = json_decode((string) file_get_contents(base_path('tests/fixtures/figures.json')), true);
        $this->assertGreaterThan(150, count($tiles));
        $js = (string) file_get_contents(public_path('app/app.js')); $miss = []; $dead = [];
        foreach ($tiles as $t) {
            $w = Why::find($t['route'], $t['label']);
            if (! $w['specific']) $miss[] = $t['route'] . ' · ' . $t['label'];
            if ($w['records'] === null && ! $t['own']) $dead[] = $t['route'] . ' · ' . $t['label'];
            if ($w['records'] && $w['records'] !== Why::BELOW) {
                $base = explode('?', $w['records'])[0];
                $this->assertTrue(str_starts_with($base, '#/list/') || str_contains($js, "'" . $base . "'") || str_contains($js, "'" . $base . '/'), "the records screen $base of {$t['label']} exists");
            }
        }
        $this->assertSame([], $miss, 'every tile has its own rule');
        $this->assertSame([], $dead, 'every tile opens its records');
    }

    public function test_the_rules_go_to_the_front_end_and_match_by_screen(): void
    {
        $this->actingAs($this->owner);
        $why = $this->getJson('/api/boot')->assertOk()->json('why');
        $this->assertCount(count(Why::RULES), $why);
        $this->assertSame('#/icc', Why::find('#/forecasts?tab=demand', 'Order now')['records']);
        $this->assertSame('#/bank', Why::find('#/forecast', 'In the banks now')['records']);
        $this->assertSame(Why::BELOW, Why::find('#/forecast', 'At the end')['records'], '#/forecast is not #/forecasts');
        $this->assertSame(Why::BELOW, Why::find('#/expenses', 'Booked in 2026-12')['records']);
        $this->assertFalse(Why::find('#/nowhere', 'Anything')['specific']);
        foreach (Why::RULES as [$s, $re]) $this->assertNotFalse(@preg_match('/' . $re . '/iu', 'x'), "pattern $re is valid");
    }
}
