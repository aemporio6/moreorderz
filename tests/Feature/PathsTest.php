<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 4.1: the step-by-step path of each job – live counts, done ticked by itself, Back / Next / Skip with a reason, per person, resumable. */
class PathsTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    public function test_a_path_counts_what_is_left_and_moves_back_next_and_skip(): void
    {
        $this->actingAs($this->owner);
        $all = $this->getJson('/api/paths')->assertOk()->json('paths');
        $this->assertSame(['buy', 'receive', 'listings', 'send', 'returns', 'money', 'close'], array_column($all, 'job'));

        $shop = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '61', 'shop_name' => 'Path shop', 'iso_branch' => 'P61', 'f_active' => 1, 'fk_id_marketplace' => 1]);
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'PT-1', 'product_name_vendor' => 'Path lamp', 'f_active' => 1]);
        $sale = $this->f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'fk_id_marketplace' => 1, 'fk_product_id' => $p, 'order_no' => 'PT-ORD-1', 'sku' => 'PT-1', 'sale_source' => 'active', 'd_order' => date('Y-m-d'), 'wh_status' => 'RESERVED']);

        $d = $this->getJson('/api/paths/send')->assertOk()->json();
        $this->assertSame(0, $d['step']); $this->assertFalse($d['finished']);
        $steps = collect($d['steps'])->keyBy('key');
        $this->assertSame(1, $steps['pick']['left']); $this->assertFalse($steps['pick']['done']);
        $this->assertTrue($steps['short']['done'], 'nothing short – ticked by itself');
        $this->assertSame('#/work', $steps['pick']['screen']);
        $this->assertSame(0, DB::table('sys_paths')->count(), 'looking never writes');

        $this->postJson('/api/paths/send/next')->assertOk()->assertJsonPath('step', 1);
        $this->postJson('/api/paths/send/skip')->assertStatus(422)->assertJsonPath('message', 'Say why this step is skipped.');
        $this->postJson('/api/paths/send/back')->assertOk()->assertJsonPath('step', 0);
        $this->postJson('/api/paths/send/next'); $this->postJson('/api/paths/send/next')->assertJsonPath('step', 2);     // pick
        DB::table('t_sales')->where('id', $sale)->update(['wh_status' => 'PACKED']);      // the work was done on the real screen
        $r = $this->getJson('/api/paths/send')->json();
        $this->assertSame(2, $r['step'], 'resumable – it goes on where it was');
        $this->assertTrue(collect($r['steps'])->firstWhere('key', 'pick')['done']);
        $this->assertSame(1, collect($r['steps'])->firstWhere('key', 'pick')['at_start'], 'what was left when the path started');
        $this->postJson('/api/paths/send/skip', ['reason' => 'Packing table is busy'])->assertOk()->assertJsonPath('step', 3);
        $this->postJson('/api/paths/send/next'); $end = $this->postJson('/api/paths/send/next')->assertOk()->json();
        $this->assertTrue($end['finished']);
        $this->assertSame('Packing table is busy', collect($end['steps'])->firstWhere('key', 'pack')['skipped']);
        $this->postJson('/api/paths/send/again')->assertOk()->assertJsonPath('step', 0)->assertJsonPath('finished', false);

        // per person: another person starts at the beginning
        $m = $this->makeUser('MANAGER'); $this->actingAs($m);
        $this->postJson('/api/paths/send/next');
        $this->assertSame(2, DB::table('sys_paths')->where('job', 'send')->count());
        $this->postJson('/api/paths/nope/next')->assertNotFound();
    }

    public function test_every_job_has_its_steps_and_a_person_only_gets_the_jobs_of_his_menu(): void
    {
        $this->actingAs($this->owner);
        foreach (['buy', 'receive', 'listings', 'send', 'returns', 'money', 'close'] as $j) {
            $d = $this->getJson('/api/paths/' . $j)->assertOk()->json();
            $this->assertNotEmpty($d['steps']);
            foreach ($d['steps'] as $s) { $this->assertStringStartsWith('#/', $s['screen']); $this->assertNotSame('', $s['ask']); }
        }
        $jobs = collect(config('menu_help.jobs'))->pluck('path')->filter()->values()->all();
        $this->assertCount(7, $jobs, 'the 7 jobs of the simple menu start their path');

        $w = $this->makeUser('WAREHOUSE'); $this->actingAs($w);
        $mine = array_column($this->getJson('/api/paths')->assertOk()->json('paths'), 'job');
        $this->assertNotContains('money', $mine);
        $this->getJson('/api/paths/money')->assertNotFound();
    }
}
