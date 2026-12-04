<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Owner 04-12 17:43 (8.2a): typing in a search never dims or stops the screen. Checked in a browser (a list's search typed letter by letter
 * with pauses: the "Working…" layer never showed, a spinner showed in the box, every letter stayed, the box kept the cursor). This keeps the rules.
 */
class SearchTypingTest extends TestCase
{
    public function test_the_rules_that_keep_typing_free_are_in_place(): void
    {
        $js = (string) file_get_contents(public_path('app/app.js')); $css = (string) file_get_contents(public_path('app/app.css'));
        $this->assertStringContainsString("if (on && typingNow()) { a.classList.add('is-searching'); \$('#loader').style.display = 'none'; return; }", $js, 'no dimming while typing');
        $this->assertStringContainsString("const liveQ = st._fq && \$('#lQ') ? \$('#lQ').value : null;", $js, 'letters typed while the answer came are kept');
        $this->assertStringContainsString('if (liveQ !== null) q.value = liveQ;', $js);
        $this->assertStringContainsString('input.is-searching{', $css, 'a spinner in the box instead');
        $this->assertStringContainsString("inp.oninput = () => { clearTimeout(timer); timer = setTimeout(run, 80); };", $js, 'the top search shows its answers while typing');
    }
}
