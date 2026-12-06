<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Phase 13.2b (owner 07-12 02:56): the team writes feedback from the very page; numbered FB-n; Owner moves it on; the writer confirms or reopens. */
class FeedbackTest extends TestCase
{
    public function test_a_va_writes_from_a_page_the_owner_finishes_it_and_the_va_confirms_or_reopens(): void
    {
        Storage::fake('local'); $va = $this->makeUser('VA'); $va2 = $this->makeUser('VA');
        $png = 'data:image/png;base64,' . base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        $this->actingAs($va);
        $r = $this->postJson('/api/feedback', ['kind' => 'BUG', 'urgency' => 'NOW', 'text' => 'Shop filter missing here', 'route' => '#/shop-month/5/2026-11', 'screen' => 'Shop month file', 'record' => 'Shop month file #5', 'picture' => $png, 'expected' => 'A marketplace dropdown on top', 'details' => ['area' => 'Money', 'part' => 'Filter / dropdown', 'problem' => 'Needs a filter / dropdown', 'bad' => 'x', 'often' => str_repeat('y', 300)]])->assertOk()->json();
        $id = $r['id']; $this->assertSame('FB-' . $id, $r['ref']);
        $this->postJson('/api/feedback', ['text' => 'x'])->assertStatus(422);
        $this->assertTrue(DB::table('tm_messages')->where('user_id', $this->owner->id)->where('text', 'like', "FB-$id (urgent)%")->exists());
        $this->getJson("/api/feedback/$id/picture")->assertOk();
        $this->postJson("/api/feedback/$id/move", ['to' => 'DONE'])->assertStatus(422);      // only the Owner / developer
        $this->actingAs($va2); $this->assertSame([], $this->getJson('/api/feedback?status=')->json('rows')); $this->getJson("/api/feedback/$id/picture")->assertStatus(404);
        $this->actingAs($this->owner);
        $l = $this->getJson('/api/feedback?status=OPEN')->assertOk()->json(); $this->assertTrue($l['boss']); $this->assertSame('Shop month file #5', $l['rows'][0]['record']); $this->assertSame(['area' => 'Money', 'part' => 'Filter / dropdown', 'problem' => 'Needs a filter / dropdown'], $l['rows'][0]['details']); $this->assertSame('A marketplace dropdown on top', $l['rows'][0]['expected']);
        $this->assertArrayHasKey('part', $this->getJson('/api/feedback/meta')->assertOk()->json('fields'));
        $this->postJson("/api/feedback/$id/move", ['to' => 'WORKING'])->assertOk();
        $this->postJson("/api/feedback/$id/move", ['to' => 'DONE', 'note' => 'Filter added', 'commit' => 'abc1234'])->assertOk();
        $this->assertTrue(DB::table('tm_messages')->where('user_id', $va->id)->where('text', 'like', "FB-$id is done%")->exists());
        $this->actingAs($va);
        $this->postJson("/api/feedback/$id/move", ['to' => 'REOPENED'])->assertStatus(422);      // must say what
        $this->postJson("/api/feedback/$id/move", ['to' => 'REOPENED', 'note' => 'Still no marketplace filter'])->assertOk();
        $this->assertSame('REOPENED', DB::table('sys_feedback')->where('id', $id)->value('status'));
        $this->actingAs($this->owner); $this->postJson("/api/feedback/$id/move", ['to' => 'DONE', 'note' => 'Now with marketplace'])->assertOk();
        $this->actingAs($va); $this->postJson("/api/feedback/$id/move", ['to' => 'CONFIRMED'])->assertOk();
        $this->assertNotNull(DB::table('sys_feedback')->where('id', $id)->value('confirmed_at'));
        $js = (string) file_get_contents(public_path('app/app.js')); $this->assertStringContainsString('fbButton()', $js); $this->assertStringContainsString('pageFeedback(', $js); $this->assertStringContainsString('webkitSpeechRecognition', $js);
    }
}
