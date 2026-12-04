<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 2.1: the capture screen – in, read, corrected, placed (Do it / Keep it / + Add) – the same through the device door. */
class CaptureTest extends TestCase
{
    public function test_capture_in_the_tool_place_keep_and_add(): void
    {
        $this->actingAs($this->owner);
        $kinds = collect($this->getJson('/api/capture/kinds')->assertOk()->json('kinds'));
        $this->assertSame('t_src_po', $kinds->firstWhere('label', 'Purchase order')['form']);
        $this->assertTrue($kinds->firstWhere('label', 'Supplier')['add_here']); $this->assertFalse($kinds->firstWhere('label', 'Purchase order')['add_here']);

        $p = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'CAP-SKU-1', 'product_name_vendor' => 'Capture lamp', 'f_active' => 1])); \App\Services\SearchIndex::put('t_product_vendor', 't_product_vendors', $p, 1);
        $x = $this->postJson('/api/capture', ['text' => "Supplier chat: price for CAP-SKU-1 is 4.20 USD, 500 pcs, ship 12 Dec", 'title' => 'chat'])->assertOk()->json('items.0');
        $this->assertSame('CAPTURE', DB::table('mo_intake')->where('id', $x['id'])->value('source'));
        $this->postJson("/api/capture/{$x['id']}/text", ['text' => 'Supplier chat: price for CAP-SKU-1 is 4.30 USD'])->assertOk();
        $this->assertSame(['Supplier chat: price for CAP-SKU-1 is 4.30 USD', 'corrected'], array_values((array) DB::table('mo_intake')->where('id', $x['id'])->first(['text', 'read_by'])));
        $f = $this->getJson('/api/capture/find?q=CAP-SKU-1&kind=t_product_vendor')->assertOk()->json('items');
        $this->assertSame($p, $f[0]['entity_id'] ?? null, json_encode($f));
        $done = $this->postJson("/api/capture/{$x['id']}/place", ['action' => 'attach', 'entity' => 't_product_vendor', 'entity_id' => $p])->assertOk()->json();
        $this->assertStringEndsWith("/#/rec/t_product_vendor/$p", $done['link']); $this->assertNotEmpty($done['undo']['id'], 'Undo comes with it');
        $this->assertTrue(DB::table('sys_document_links')->where(['entity' => 't_product_vendor', 'entity_id' => $p])->exists());

        $k = $this->postJson('/api/capture', ['text' => 'tracking 1Z999AA10123456784'])->json('items.0');
        $this->postJson("/api/capture/{$k['id']}/place", ['action' => 'keep'])->assertOk()->assertJsonPath('kept', true);
        $this->assertSame('NEW', DB::table('mo_intake')->where('id', $k['id'])->value('status'), 'Keep it = waits under To place');

        $a = $this->postJson("/api/capture/{$k['id']}/add", ['kind' => 't_src_suppliers', 'name' => 'Capture Supplier Ltd'])->assertOk()->json();
        $this->assertSame('Capture Supplier Ltd', DB::table('t_src_suppliers')->where('id', $a['made'])->value('supplier_name'));
        $this->assertSame('DONE', DB::table('mo_intake')->where('id', $k['id'])->value('status'));
        $k2 = $this->postJson('/api/capture', ['text' => 'another'])->json('items.0');
        $this->postJson("/api/capture/{$k2['id']}/add", ['kind' => 't_src_po', 'name' => 'PO x'])->assertOk()->assertJsonPath('needs_form', true);
        $this->postJson('/api/capture', ['text' => ''])->assertStatus(422);
    }

    public function test_the_phone_and_the_chrome_extension_use_it_through_the_device_door(): void
    {
        $tok = $this->actingAs($this->owner)->postJson('/api/devices/here', ['kind' => 'PHONE'])->json('token');
        auth()->logout(); $this->app['auth']->forgetGuards();
        $h = ['Authorization' => 'Device ' . $tok];
        $this->getJson('/api/capture/kinds')->assertStatus(401);      // without the session the tool's own door is shut
        $this->withHeaders($h)->getJson('/api/device/capture/kinds')->assertOk()->assertHeader('Access-Control-Allow-Origin', '*');
        $pic = UploadedFile::fake()->image('receipt.jpg', 40, 30);
        $x = $this->withHeaders($h)->post('/api/device/capture', ['files' => [$pic], 'texts' => ['Receipt total 12.50 GBP'], 'readers' => ['OCR (picture)']], ['Accept' => 'application/json'])->assertOk()->json('items.0');
        $this->assertSame(['PHONE', $this->owner->id], array_values((array) DB::table('mo_intake')->where('id', $x['id'])->first(['source', 'user_id'])));
        $this->app['auth']->forgetGuards();
        $this->withHeaders($h)->postJson("/api/device/capture/{$x['id']}/place", ['action' => 'keep'])->assertOk()->assertJsonPath('kept', true);
        $this->withHeaders(['Authorization' => 'Device mod_' . str_repeat('1', 64)])->postJson('/api/device/capture', ['text' => 'x'])->assertStatus(401);
    }
}
