<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 14.1: every list gets its top filters from the back end – each dropdown / tick box of its form, live values with counts; hide / order kept for everybody. */
class ScreenFiltersTest extends TestCase
{
    public function test_a_list_gets_its_filters_from_the_back_end(): void
    {
        $this->actingAs($this->owner);
        foreach (['A' => 'Alpha', 'B' => 'Beta'] as $code => $n) DB::table('cat_currency')->updateOrInsert(['currency_code' => 'Z' . $code . 'X'], RecordService::fillNotNull('cat_currency', ['currency_code' => 'Z' . $code . 'X', 'currency_name' => $n, 'f_active' => $code === 'A' ? 1 : 0]));
        $form = DB::table('sys_registry')->where('table_name', 'cat_currency')->value('form_key');
        $this->assertNotNull($form);
        $d = $this->getJson("/api/list/$form/filters")->assertOk()->json();
        $keys = array_column($d['filters'], 'key'); $this->assertContains('f_active', $keys, json_encode($keys));
        $act = collect($d['filters'])->firstWhere('key', 'f_active'); $this->assertContains('Yes', array_column($act['options'], 1));
        // several values at once
        $l = $this->getJson("/api/list/$form?filter[f_active][]=0&filter[f_active][]=1&q=Z")->assertOk()->json(); $this->assertGreaterThanOrEqual(2, $l['total']);
        $one = $this->getJson("/api/list/$form?filter[f_active][]=0&q=ZBX")->assertOk()->json(); $this->assertSame(1, $one['total']);
        // hidden for everybody, kept in the back end
        $this->postJson('/api/screen-filters', ['screen' => "list:$form", 'key' => 'f_active', 'active' => 0])->assertOk();
        $this->assertNotContains('f_active', array_column($this->getJson("/api/list/$form/filters")->json('filters'), 'key'));
        $this->assertSame(0, (int) DB::table('sys_screen_filters')->where('screen', "list:$form")->where('fkey', 'f_active')->value('f_active'));
        $va = $this->makeUser('VA'); $this->actingAs($va); $this->postJson('/api/screen-filters', ['screen' => "list:$form", 'key' => 'f_active', 'active' => 1])->assertStatus(403);
        $this->assertStringContainsString('async function lfBar(', (string) file_get_contents(public_path('app/app.js')));
    }
}
