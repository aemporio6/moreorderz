<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 2.0: a device is linked with one press, once – no key typed; it renews itself; My devices switches it off. */
class DevicesTest extends TestCase
{
    public function test_chrome_links_with_one_press_and_collects_its_own_key(): void
    {
        $s = $this->postJson('/api/device/start', ['kind' => 'CHROME', 'name' => 'Office Chrome'])->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')->json();
        $this->assertMatchesRegularExpression('/#\/connect-device\?pair=[A-F0-9]{10}$/', $s['open']);
        $this->postJson('/api/device/claim', ['pair' => $s['pair'], 'secret' => $s['secret']])->assertOk()->assertJsonPath('waiting', true);
        $this->postJson('/api/device/claim', ['pair' => $s['pair'], 'secret' => 'wrong'])->assertStatus(422);
        $this->getJson('/api/devices/pending/' . $s['pair'])->assertStatus(401);      // the Allow page needs the person signed in

        $va = $this->makeUser('VA');
        $this->actingAs($va)->getJson('/api/devices/pending/' . $s['pair'])->assertOk()->assertJsonPath('name', 'Office Chrome');
        $this->postJson('/api/devices/allow', ['pair' => $s['pair'], 'yes' => true])->assertOk();
        $c = $this->postJson('/api/device/claim', ['pair' => $s['pair'], 'secret' => $s['secret']])->assertOk()->json();
        $this->assertStringStartsWith('mod_', $c['token']);
        $this->assertNull(DB::table('sys_devices')->where('id', $c['device'])->value('pair_code'), 'the code works once');
        $this->assertSame(hash('sha256', $c['token']), DB::table('sys_devices')->where('id', $c['device'])->value('token_hash'), 'only the hash is kept');
        $this->postJson('/api/device/claim', ['pair' => $s['pair'], 'secret' => $s['secret']])->assertStatus(422);

        auth()->logout(); $this->app['auth']->forgetGuards();
        $me = $this->withHeaders(['Authorization' => 'Device ' . $c['token']])->getJson('/api/device/me')->assertOk()->json();
        $this->assertSame([$va->display_name, 'CHROME'], [$me['user'], $me['kind']]);
        $this->assertSame(1, (int) DB::table('sys_devices')->where('id', $c['device'])->value('uses'));
        $this->withHeaders(['Authorization' => 'Device mod_' . str_repeat('0', 64)])->getJson('/api/device/me')->assertStatus(401);
        $this->postJson('/device/session', ['token' => $c['token']])->assertStatus(401);      // a Chrome key never opens the app itself

        $new = $this->withHeaders(['Authorization' => 'Device ' . $c['token']])->postJson('/api/device/rotate')->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Device ' . $c['token']])->getJson('/api/device/me')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Device ' . $new])->getJson('/api/device/me')->assertOk();

        // My devices: his own; the Owner sees all; switching off ends it at once
        $o = $this->makeUser('VA');
        $this->assertCount(0, $this->actingAs($o)->getJson('/api/devices')->json('rows'));
        $this->postJson('/api/devices/' . $c['device'] . '/off')->assertStatus(422);
        $this->assertCount(1, $this->actingAs($this->owner)->getJson('/api/devices')->json('rows'));
        $this->actingAs($va)->postJson('/api/devices/' . $c['device'] . '/off')->assertOk();
        auth()->logout(); $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Device ' . $new])->getJson('/api/device/me')->assertStatus(401);
    }

    /** Laravel 13: the doors other programs post to are kept out of the CSRF check centrally (withoutMiddleware(ValidateCsrfToken) did nothing) – and only those. */
    public function test_only_the_outside_doors_skip_the_csrf_check(): void
    {
        $m = app(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class); $f = new \ReflectionMethod($m, 'inExceptArray');
        foreach (['api/device/start', 'api/device/claim', 'api/device/rotate', 'device/session', 'api/mytool/receive', 'wa/inbound', 'share-in', 'print-agent/5/done'] as $u) $this->assertTrue($f->invoke($m, \Illuminate\Http\Request::create('/' . $u, 'POST')), $u);
        foreach (['api/devices/allow', 'api/devices/here', 'api/record/t_product_vendor', 'login', 'api/undo/1'] as $u) $this->assertFalse($f->invoke($m, \Illuminate\Http\Request::create('/' . $u, 'POST')), $u);
    }

    /** THE BIG PLAN 2.3: the Chrome extension is downloaded from the tool, made for this tool's address, with no key inside; Undo works through the device door. */
    public function test_the_chrome_extension_zip_and_undo_through_the_device_door(): void
    {
        $this->assertContains($this->get('/api/devices/chrome-extension')->status(), [302, 401], 'only for a signed-in person');
        $res = $this->actingAs($this->owner)->get('/api/devices/chrome-extension')->assertOk();
        $file = $res->baseResponse->getFile()->getPathname(); $z = new \ZipArchive(); $this->assertTrue($z->open($file) === true);
        $m = json_decode((string) $z->getFromName('manifest.json'), true); $base = rtrim((string) config('app.url'), '/');
        $this->assertSame(3, $m['manifest_version']); $this->assertSame([$base . '/*'], $m['host_permissions']); $this->assertSame('panel.html', $m['side_panel']['default_path']);
        $this->assertSame('self.MO_BASE = ' . json_encode($base, JSON_UNESCAPED_SLASHES) . ";\n", $z->getFromName('config.js'));
        foreach (['background.js', 'panel.html', 'panel.js', 'editor.js', 'panel.css', 'icons/icon-128.png', 'tess/tesseract.min.js', 'tess/worker.min.js', 'tess/tesseract-core-lstm.wasm.js'] as $f) $this->assertNotFalse($z->locateName($f), $f);
        $this->assertFalse($z->locateName('manifest.template.json'));
        for ($i = 0; $i < $z->numFiles; $i++) $this->assertDoesNotMatchRegularExpression('/mod_[0-9a-f]{64}/', (string) $z->getFromIndex($i), 'no key inside: ' . $z->getNameIndex($i));
        $z->close();

        $tok = $this->postJson('/api/devices/here', ['kind' => 'CHROME'])->json('token');
        $id = (int) \App\Services\RecordService::save('t_product_vendor', ['sku_vendor' => 'EXT-UNDO', 'product_name_vendor' => 'Before', 'min_level' => 0])['id'];
        $u = $this->postJson("/api/record/t_product_vendor/$id", ['values' => ['product_name_vendor' => 'After']])->json('undo');
        auth()->logout(); $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Device ' . $tok])->postJson('/api/device/undo/' . $u['id'])->assertOk()->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertSame('Before', DB::table('t_product_vendors')->where('id', $id)->value('product_name_vendor'));
    }

    /** THE BIG PLAN 2.5: the Android app is downloaded from the tool – signed, the text menu entry inside, no key inside. */
    public function test_the_android_app_download(): void
    {
        $this->assertContains($this->get('/api/devices/android-app')->status(), [302, 401]);
        $res = $this->actingAs($this->owner)->get('/api/devices/android-app')->assertOk()->assertHeader('Content-Type', 'application/vnd.android.package-archive');
        $z = new \ZipArchive(); $this->assertTrue($z->open($res->baseResponse->getFile()->getPathname()) === true);
        foreach (['AndroidManifest.xml', 'classes.dex', 'resources.arsc'] as $f) $this->assertNotFalse($z->locateName($f), $f);
        $this->assertNotFalse($z->locateName('META-INF/MANIFEST.MF'), 'signed');
        $dex = (string) $z->getFromName('classes.dex'); $this->assertStringContainsString('android.intent.action.PROCESS_TEXT', $dex); $this->assertStringContainsString('/#/capture', $dex);
        $this->assertStringContainsString('/#/capture?mini=1', $dex, '8.2d: the small window over the same screen, not the tool'); $this->assertStringContainsString('MoAndroid', $dex);
        $man = (string) file_get_contents(base_path('tools/android/AndroidManifest.xml'));
        $this->assertMatchesRegularExpression('/android:versionCode="(1[6-9]|[2-9]\d)"/', $man, 'the source may be ahead of the file phones are offered (tools/android/RELEASED)');
        $this->assertStringContainsString('android.permission.BIND_ACCESSIBILITY_SERVICE', $man, 'owner 21:13: selected words are noticed');
        foreach (['SYSTEM_ALERT_WINDOW', 'FOREGROUND_SERVICE', 'READ_MEDIA_IMAGES', 'RECEIVE_BOOT_COMPLETED', '<service android:name=".Agent"', 'android:mimeType="image/*"'] as $x) $this->assertStringContainsString($x, $man, "owner 20:39: the agent stays on the screen – $x");
        foreach (['Lcom/moreorderz/capture/Agent;', 'Lcom/moreorderz/capture/Start;', 'Lcom/moreorderz/capture/Boot;', 'Lcom/moreorderz/capture/Seen;', 'lookForCopyMenu', 'Lcom/moreorderz/capture/Shot;', 'This screen', 'createScreenCaptureIntent', 'pickMoreOrderz', 'Selected file – send it to MoreOrderz?', 'Word file', 'askFor', 'Picture – send it to MoreOrderz?', 'Send the selected words to MoreOrderz?', 'checkUpdate', 'latestShot', ' – send it to MoreOrderz?', 'New picture', 'pendingImage', 'readFile'] as $x) $this->assertStringContainsString($x, $dex, $x);
        foreach (['com.moreorderz.capture.PICK', 'fromStore', 'lookLike', 'pick_done'] as $w) $this->assertStringContainsString($w, $dex, 'owner 11-12 16:07: the file from the phone\'s own index, else the phone\'s picker – never another app\'s share list');
        $this->assertSame(['code' => 18, 'name' => '10.1'], $this->get('/android-version')->assertOk()->json(), 'owner 23:48: the phone agent asks if it is up to date – no sign-in, nothing private');
        $this->assertStringContainsString('flagRetrieveInteractiveWindows', (string) file_get_contents(base_path('tools/android/res/xml/mo_access.xml')));
        $this->postJson('/agent-log', ['install' => 'tst1', 'ver' => '8.1', 'events' => [['event' => 'shot_result', 'ok' => false, 'detail' => 'no picture came in 4 s'], ['event' => 'bubble', 'ok' => true]]])->assertOk()->assertJson(['kept' => 2]);
        $this->assertSame(1, DB::table('sys_agent_log')->where('install', 'tst1')->where('ok', 0)->count(), 'owner 03:22: the phone reports its steps and errors');
        $this->actingAs($this->owner); $this->getJson('/api/devices/agent-log')->assertOk()->assertJsonPath('rows.0.install', 'tst1');
        foreach (['Lcom/moreorderz/capture/Log;', 'selftest', 'shot_result', 'js_error'] as $x) $this->assertStringContainsString($x, $dex, $x);
        $js = (string) file_get_contents(public_path('app/app.js')); $css = (string) file_get_contents(public_path('app/app.css'));
        $this->assertStringContainsString("function isMiniCap()", $js); $this->assertStringContainsString('window.MoAndroid.pendingImage()', $js); $this->assertStringContainsString('function capTextTools()', $js); $this->assertStringContainsString('async function editPdf(file)', $js); $this->assertStringContainsString("['num', '① Number']", $js); $this->assertStringContainsString('My top recommendation', $js); $this->assertStringContainsString('data-ct="lines"', $js); $this->assertStringContainsString('window.MoAndroid.close()', $js); $this->assertStringContainsString('body.mini-cap #top,body.mini-cap #side', $css);
        for ($i = 0; $i < $z->numFiles; $i++) $this->assertDoesNotMatchRegularExpression('/mod_[0-9a-f]{64}/', (string) $z->getFromIndex($i));
        $z->close();
    }

    public function test_refused_and_old_requests_never_give_a_key(): void
    {
        $s = $this->postJson('/api/device/start', ['kind' => 'CHROME'])->json();
        $this->actingAs($this->owner)->postJson('/api/devices/allow', ['pair' => $s['pair'], 'yes' => false])->assertOk();
        $this->postJson('/api/device/claim', ['pair' => $s['pair'], 'secret' => $s['secret']])->assertStatus(422)->assertJsonPath('message', 'The link was refused in the tool.');
        $t = $this->postJson('/api/device/start', ['kind' => 'CHROME'])->json();
        DB::table('sys_devices')->where('pair_code', $t['pair'])->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/devices/allow', ['pair' => $t['pair']])->assertStatus(422);
    }

    public function test_a_phone_keeps_itself_connected_and_opens_without_a_password(): void
    {
        $va = $this->makeUser('VA');
        $r = $this->actingAs($va)->postJson('/api/devices/here', ['kind' => 'PHONE'], ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; SM-S928B) Mobile'])->assertOk()->json();
        $this->assertSame('Phone app on Android', DB::table('sys_devices')->where('id', $r['device'])->value('name'));
        auth()->logout(); $this->app['auth']->forgetGuards(); $this->flushSession();
        $this->postJson('/device/session', ['token' => $r['token']])->assertOk();
        $this->assertSame($va->id, auth()->id(), 'signed in by the linked phone');
        $this->assertSame('Linked phone', DB::table('sys_audit_log')->where('table_name', 't_users')->where('record_id', $va->id)->where('action', 'LOGIN')->orderByDesc('id')->value('reason'));
        DB::table('t_users')->where('id', $va->id)->update(['f_active' => 0]);
        auth()->logout(); $this->app['auth']->forgetGuards();
        $this->postJson('/device/session', ['token' => $r['token']])->assertStatus(401);      // a person switched off – his devices stop too
    }
}
