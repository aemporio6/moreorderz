<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * THE BIG PLAN 6.1: phone first. tests/fixtures/phone.json is the phone sweep (tools/dev/audit-phone.cjs) of the work screens at
 * iPhone 390×844 and Samsung S25 Ultra 412×915: no sideways scroll, every tap target ≥ 44 px, inputs ≥ 16 px, the main action in the
 * bottom bar, tables as cards. This test keeps the sweep's result and the rules that make it.
 */
class PhoneFirstTest extends TestCase
{
    public function test_the_phone_sweep_passed_on_every_work_screen_and_both_phones(): void
    {
        $rows = json_decode((string) file_get_contents(base_path('tests/fixtures/phone.json')), true);
        $need = ['#/today', '#/capture', '#/work', '#/putaway', '#/inbound', '#/approvals', '#/orders', '#/paths', '#/path/send', '#/ask', '#/stock/counts', '#/returns',
            '#/inventory', '#/inventory/<id>', '#/sales', '#/customers', '#/forecasts', '#/alarms'];      // 8.1c
        foreach (['iPhone', 'S25 Ultra'] as $dev) $this->assertEqualsCanonicalizing($need, array_column(array_filter($rows, fn ($r) => $r['dev'] === $dev), 'route'), "every work screen swept on $dev");
        foreach ($rows as $r) {
            $at = $r['dev'] . ' ' . $r['route'];
            $this->assertLessThanOrEqual(0, $r['sideways'], "$at scrolls sideways");
            $this->assertSame(0, $r['small'], "$at has tap targets under 44 px");
            $this->assertSame(0, $r['tinyIn'], "$at has inputs under 16 px");
            $this->assertTrue($r['bar'] && count($r['barBtns']) === 2, "$at has the bottom bar with the main action");
            $this->assertTrue($r['cards'], "$at shows tables as cards");
            if ($r['pthTop'] !== null) $this->assertGreaterThan($r['h'] / 2, $r['pthTop'], "$at: the path bar sits at the bottom, in thumb reach");      // 8.1d
            $this->assertNotContains('Cash · 13 weeks', $r['barBtns'], "$at: a tab of the same screen is not the main action");
        }
    }

    public function test_the_rules_that_make_it_are_in_place(): void
    {
        $css = (string) file_get_contents(public_path('app/app.css')); $js = (string) file_get_contents(public_path('app/app.js'));
        $this->assertStringContainsString('#main .btn,#main a.btn,#main button.chip,#main a.chip,#main .seg button,.modal .btn,.ph-bar .btn,.pth-bar .btn{min-height:44px', $css);
        $this->assertStringContainsString('font-size:16px!important', $css);
        $this->assertStringContainsString('.ph-bar{position:fixed', $css);
        $this->assertStringContainsString('env(safe-area-inset-bottom', $css);
        foreach (['#/today', '#/capture', '#/work', '#/putaway', '#/approvals'] as $r) $this->assertMatchesRegularExpression('/const PHONE_FIRST = \[[^\]]*\'' . preg_quote($r, '/') . '\'/', $js);
        $this->assertStringContainsString('try { phoneFirst(); } catch (e) {}', $js);
        $this->assertStringContainsString("id=\"tdMore\"", $js, '8.1e: Today on a phone folds the long list');
        $this->assertStringContainsString('body.has-phbar .pth-bar{bottom:calc(74px', $css, '8.1d: the path bar above the action bar');
    }
}
