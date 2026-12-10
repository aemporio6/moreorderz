<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Owner 10-12 09:31: the phone agent shows the round MoreOrderz logo (not the letters MO), goes dull when idle, and its look is set inside the agent. */
class AgentLookTest extends TestCase
{
    public function test_the_agent_carries_the_logo_and_its_own_settings(): void
    {
        $d = base_path('tools/android/');
        $agent = file_get_contents($d . 'src/com/moreorderz/capture/Agent.java'); $look = file_get_contents($d . 'src/com/moreorderz/capture/Look.java'); $start = file_get_contents($d . 'src/com/moreorderz/capture/Start.java');
        $this->assertFileExists($d . 'res/drawable-nodpi/mo_seal.png');
        $this->assertStringContainsString('R.drawable.mo_seal', $agent, 'the bubble is the logo');
        $this->assertStringNotContainsString('setText("MO")', $agent, 'no letters MO any more');
        $this->assertStringContainsString('Look.idle(', $agent, 'dull when not in use, by his own number');
        foreach (['lk_size', 'lk_idle', 'lk_hide', 'lk_bpos', 'lk_bw', 'lk_bs', 'lk_bt'] as $k) $this->assertStringContainsString('"' . $k . '"', $look, $k);
        foreach (['"lk_size"', '"lk_idle"', '"lk_bw"', '"lk_bs"', '"lk_bt"', 'Look.hide(', 'Look.normal('] as $k) $this->assertStringContainsString($k, $start, 'the setting is on his screen: ' . $k);
        $this->assertStringContainsString('Look.place(', file_get_contents($d . 'src/com/moreorderz/capture/Seen.java'), 'the bar for selected words follows the same setting');
        $zip = new \ZipArchive(); $this->assertTrue($zip->open($d . 'MoreOrderzCapture.apk') === true); $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) $names[] = $zip->getNameIndex($i);
        $this->assertNotEmpty(preg_grep('~mo_seal\.png$~', $names), 'the built app carries the logo');
    }
}
