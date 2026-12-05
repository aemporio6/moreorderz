<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\Perm;
use App\Services\ViewOnly;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Phase 9.2: a "View only" login – the whole tool read-only, proven over EVERY write route (not screen by screen). */
class ViewOnlyTest extends TestCase
{
    protected function setUp(): void { parent::setUp(); \App\Services\Choices::set('SECURE_2FA', 'IF_SET_UP', 1); }      // the sensitive zone (9.4) is its own test

    private function viewer(string $role = 'MANAGER'): object
    {
        $u = $this->makeUser($role); ViewOnly::set((int) $u->id, true, (int) $this->owner->id); Perm::flush();
        return DB::table('t_users')->where('id', $u->id)->first();
    }

    /** a real address for a route: each {part} gets a value its own pattern accepts (first choice of a list, else 1) */
    private function uri(\Illuminate\Routing\Route $r): string
    {
        return '/' . preg_replace_callback('/\{([^}?]+)\??\}/', function ($m) use ($r) {
            $pat = $r->wheres[$m[1]] ?? null; if (! $pat) return '1';
            foreach (array_merge(explode('|', trim($pat, '^$()')), ['1', 'a', 'csv', 'x', 'en', 'FA1']) as $c) { $c = trim($c, '()?^$\\'); if ($c !== '' && preg_match('#^(' . $pat . ')$#', $c)) return $c; }
            return '1';
        }, $r->uri());
    }

    public function test_every_write_route_and_every_take_out_route_is_refused_at_the_door(): void
    {
        $v = $this->viewer(); $this->actingAs(\App\Models\User::find($v->id) ?? $v); Context::set(1, $v->id);
        $writes = 0; $leaks = []; $outs = 0;
        foreach (Route::getRoutes() as $r) {
            $uri = $r->uri(); if (! str_starts_with($uri, 'api/') || ! in_array(\App\Http\Middleware\SetContext::class, $r->gatherMiddleware(), true)) continue;
            foreach (array_diff($r->methods(), ['HEAD', 'OPTIONS']) as $m) {
                $path = $this->uri($r);
                if ($m === 'GET') { if (! preg_match(ViewOnly::TAKE_OUT, ltrim($path, '/'))) continue; $outs++; }
                elseif (preg_match(ViewOnly::ALLOW, ltrim($path, '/'))) continue;
                else $writes++;
                $res = $this->json($m, $path, []);
                if ($res->status() !== 403 || ! $res->json('view_only')) $leaks[] = "$m $uri → " . $res->status();
            }
        }
        $this->assertGreaterThan(450, $writes, 'the sweep went over every write route'); $this->assertGreaterThanOrEqual(20, $outs, 'and every export / download'); fwrite(STDERR, "writes $writes, take-out $outs\n");
        $this->assertSame([], $leaks, 'a view-only person gets through nowhere');
    }

    public function test_he_still_reads_asks_searches_and_keeps_his_own_screen_settings(): void
    {
        $v = $this->viewer(); $this->actingAs(\App\Models\User::find($v->id)); Context::set(1, $v->id);
        $pf = (string) \App\Services\RecordService::formOfTable('t_product_vendors');
        $this->getJson("/api/list/$pf")->assertOk(); $this->getJson('/api/today')->assertOk(); $this->getJson('/api/find?q=demo')->assertOk();
        $this->assertNotSame(403, $this->postJson('/api/ask', ['q' => 'what is late to send'])->status());
        $this->assertNotSame(403, $this->postJson('/api/prefs/inventory', ['prefs' => ['cols' => ['sku']]])->status());
        $boot = $this->getJson('/api/boot')->assertOk()->json(); $this->assertTrue($boot['user']['view_only']);
        $this->assertTrue(Perm::has($v, "form:$pf:VIEW")); foreach (['ADD', 'EDIT', 'DELETE'] as $a) $this->assertFalse(Perm::has($v, "form:$pf:$a"), "no $a button");
        $this->assertFalse(Perm::has($v, 'work.CAN_EXPORT')); $this->assertFalse(Perm::has($v, 'stock.adjust_owner'));
        $this->postJson("/api/record/$pf", ['values' => ['sku_vendor' => 'VO-1']])->assertForbidden()->assertJson(['view_only' => true]);
        $this->assertSame(0, DB::table('t_product_vendors')->where('SKU_VENDOR', 'VO-1')->count());
    }

    public function test_the_phone_and_chrome_door_is_read_only_too(): void
    {
        $v = $this->viewer(); $this->actingAs(\App\Models\User::find($v->id)); Context::set(1, $v->id);
        $this->postJson('/api/devices/here', ['kind' => 'PHONE'])->assertForbidden();      // he cannot link a new device himself
        $key = \App\Services\Devices::here($v, 1, 'PHONE', 'Test phone', 'test', '127.0.0.1')['token'];      // one linked before he was made view only
        $h = ['Authorization' => "Device $key"];
        $this->withHeaders($h)->getJson('/api/device/capture/kinds')->assertOk();
        $this->withHeaders($h)->postJson('/api/device/capture', ['text' => 'hello'])->assertForbidden()->assertJson(['view_only' => true]);
    }

    public function test_the_switch_is_on_the_access_card_owner_never_view_only_and_a_normal_person_is_not_touched(): void
    {
        $m = $this->makeUser('MANAGER'); $this->actingAs($this->owner);
        $card = collect($this->getJson('/api/access-cards')->json('cards'))->firstWhere('id', $m->id); $this->assertFalse($card['view_only']);
        $r = $this->postJson('/api/access-cards/' . $m->id, ['view_only' => true])->assertOk()->json('card'); $this->assertTrue($r['view_only']);
        $this->assertTrue(DB::table('sys_audit_log')->where('table_name', 't_users')->where('record_id', $m->id)->where('reason', 'like', '%View only%')->exists());
        $this->postJson('/api/access-cards/' . $this->owner->id, ['view_only' => true])->assertStatus(422);
        $this->assertFalse(ViewOnly::is($this->owner));
        $this->postJson('/api/access-cards/' . $m->id, ['view_only' => false])->assertOk();
        $n = $this->makeUser('MANAGER'); $this->actingAs($n); Context::set(1, $n->id);
        $pf = (string) \App\Services\RecordService::formOfTable('t_product_vendors');
        $this->assertNotSame(403, $this->postJson("/api/record/$pf", ['values' => ['sku_vendor' => 'VO-2', 'product_name_vendor' => 'x']])->status(), 'a normal Manager still saves');
        $this->assertStringContainsString('data-vo', (string) file_get_contents(public_path('app/app.js')));
    }
}
