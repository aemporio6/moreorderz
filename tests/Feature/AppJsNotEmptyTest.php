<?php

namespace Tests\Feature;

use Tests\TestCase;

/** 10-12 07:24: app.js was once written empty by a slip and every screen stayed on "Opening MoreOrderz…" – never again. */
class AppJsNotEmptyTest extends TestCase
{
    public function test_app_js_and_css_are_whole(): void
    {
        $js = (string) file_get_contents(public_path('app/app.js')); $css = (string) file_get_contents(public_path('app/app.css'));
        $this->assertGreaterThan(500000, strlen($js)); $this->assertGreaterThan(20000, strlen($css));
        $this->assertStringContainsString('async function pageList', $js); $this->assertStringContainsString('function fmtCell', str_replace('const fmtCell', 'function fmtCell', $js));
    }
}
