<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Owner 10-12 09:27: the loader is a ring of dots (no "Working…" words); the WhatsApp picture button answers plainly when WhatsApp is not connected. */
class WaPhotoLoaderTest extends TestCase
{
    public function test_loader_is_dots_and_whatsapp_picture_needs_a_connection(): void
    {
        $blade = (string) file_get_contents(resource_path('views/app.blade.php'));
        $this->assertStringContainsString('mo-dots', $blade); $this->assertStringNotContainsString('Working…', $blade);
        $this->assertFileExists(public_path('brand/moreorderz-seal-640.png'));
        $this->actingAs($this->owner);
        \Illuminate\Support\Facades\DB::table('api_connections')->where('adapter', 'WHATSAPP_CLOUD')->delete();
        $this->postJson('/api/brand-whatsapp-photo', [])->assertStatus(422)->assertJsonFragment(['message' => 'WhatsApp is not connected yet (System › API connections).']);
        $m = $this->makeUser('MANAGER'); $this->actingAs($m); $this->postJson('/api/brand-whatsapp-photo', [])->assertStatus(403);
    }
}
