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
