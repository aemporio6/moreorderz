<?php

namespace Tests\Feature;

use App\Services\Choices;
use App\Services\Sandbox;
use Tests\TestCase;

/** Owner 24-12 18:33: the new look of Today and Sales – first on the practice copy only, the old one stays on the real app until he says so. */
class LookTest extends TestCase
{
    public function test_new_look_on_practice_only_and_the_choice_wins(): void
    {
        $look = fn () => $this->actingAs($this->owner)->getJson('/api/boot')->assertOk()->json('look');
        $this->assertSame(Sandbox::site() ? 'NEW' : 'OLD', $look());
        Choices::set('SCREEN_LOOK', 'NEW', 1); $this->assertSame('NEW', $look());
        Choices::set('SCREEN_LOOK', 'OLD', 1); $this->assertSame('OLD', $look());
        foreach (['mod/look.js', 'look.css'] as $f) $this->assertFileExists(public_path('app/' . $f));
        $js = (string) file_get_contents(public_path('app/mod/look.js')); $this->assertStringContainsString('Go back to the old look', $js); $this->assertStringContainsString('All columns', $js, 'nothing is taken away: every column is one press behind');
    }
}
