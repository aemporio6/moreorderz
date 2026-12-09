<?php

namespace Tests\Feature;

use Tests\TestCase;

/** 09-12: a // comment once cut the dropdown line, so every dropdown was blank live. The upgrade line must keep its key, and no // comment may sit before code on it. */
class DropdownCodeGuardTest extends TestCase
{
    public function test_the_dropdown_upgrade_line_is_whole(): void
    {
        $js = (string) file_get_contents(public_path('app/app.js'));
        $this->assertMatchesRegularExpression('/function apUpgrade\(el, mp, defs, isText\) \{\n[^\n]*\bkey = apScreen\(\)/', $js);
        preg_match('/function apUpgrade\(el, mp, defs, isText\) \{\n([^\n]*)/', $js, $m);
        $this->assertStringNotContainsString('//', explode('key = apScreen()', $m[1])[0], 'a // comment before the key ends the line');
        preg_match('/function apMulti\(el\) \{[^\n]*\n([^\n]*)/', $js, $n);
        $this->assertStringContainsString("el.style.display = 'none'", $n[1]);
        $this->assertStringContainsString('function hsInit(', $js);
        foreach (['function ptInit(', 'function autoTableFilter('] as $f) $this->assertStringContainsString($f, $js);      /* page tools + filters on every table (owner 09-12 23:18) */
        $this->assertStringNotContainsString("ht = setTimeout(() => { if (FLY && !el.classList.contains('on')) sub(el)", $js, 'menu windows open on a click only (owner 23:18)');      // the floating side scrollbar of wide lists (owner 09-12 20:34)
    }
}
