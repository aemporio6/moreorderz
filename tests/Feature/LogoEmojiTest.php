<?php

namespace Tests\Feature;

use App\Services\Logos;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 06-12 14:22: the logos as emoji inside writing, and all of them as small icons in one download. */
class LogoEmojiTest extends TestCase
{
    public function test_codes_become_names_outside_the_tool_and_the_pack_holds_every_logo(): void
    {
        $png = (string) file_get_contents(base_path(\App\Services\Brand::SEAL));
        DB::table('sys_logos')->insert(\App\Services\RecordService::fillNotNull('sys_logos', ['fk_id_ent' => 0, 'kind' => 'APP', 'name' => 'Test Chat App', 'f_active' => 1, 'image' => $png, 'mime' => 'image/png', 'created_at' => now(), 'updated_at' => now()]));
        $this->assertSame('test-chat-app', Logos::slug('Test Chat App'));
        $this->assertSame('Send it on Test Chat App to MoreOrderz :nothing-here:', Logos::plain('Send it on :test-chat-app: to :moreorderz: :nothing-here:', 1));
        $this->actingAs($this->owner);
        $r = $this->get('/api/logos/pack')->assertOk(); $zip = $r->getContent();
        foreach (['MoreOrderz icons/72 px/moreorderz.png', 'MoreOrderz icons/128 px/test-chat-app.png', 'HOW TO USE.txt', ':test-chat-app:'] as $x) $this->assertTrue(str_contains($zip, $x), "$x missing");
        $js = (string) file_get_contents(public_path('app/app.js'));
        foreach (['function emoDecorate(root)', 'function emoPanel(el)', "emoDecorate(\$('#main'))"] as $x) $this->assertStringContainsString($x, $js);
    }
}
