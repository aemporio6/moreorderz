<?php

namespace Tests\Feature;

use App\Services\Choices;
use Tests\TestCase;

/** Owner 24-12 18:33 / 19:39: the new look, on every screen; a person may go back to the old one for himself. */
class LookTest extends TestCase
{
    public function test_the_new_look_is_everywhere_and_the_choice_wins(): void
    {
        $look = fn () => $this->actingAs($this->owner)->getJson('/api/boot')->assertOk()->json('look');
        $this->assertSame('NEW', $look());
        Choices::set('SCREEN_LOOK', 'NEW', 1); $this->assertSame('NEW', $look());
        Choices::set('SCREEN_LOOK', 'OLD', 1); $this->assertSame('OLD', $look());
        $this->assertStringContainsString('autoActions', (string) file_get_contents(public_path('app/mod/look.js')), 'every page head is put in the same order');
        foreach (['mod/look.js', 'look.css'] as $f) $this->assertFileExists(public_path('app/' . $f));
        $js = (string) file_get_contents(public_path('app/mod/look.js')); $this->assertStringContainsString('Go back to the old look', $js); $this->assertStringContainsString('All columns', $js, 'nothing is taken away: every column is one press behind');
    }
}
