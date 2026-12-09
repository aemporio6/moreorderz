<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 09-12 23:46: All tasks gets more filters from the back end – priority, due, made, marketplace, kind – each with its count. */
class TaskFiltersTest extends TestCase
{
    public function test_priority_due_made_marketplace_and_kind_with_counts(): void
    {
        $this->actingAs($this->owner);
        $mp = DB::table('cat_marketplaces')->insertGetId(RecordService::fillNotNull('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'eBay', 'marketplace_descr' => 'eBay', 'f_active' => 1]));
        $today = \App\Services\TaskHealth::today(); $day = fn (int $n) => date('Y-m-d 12:00:00', strtotime("$today $n days"));
        $task = fn (array $d) => (int) DB::table('tasks')->insertGetId(RecordService::fillNotNull('tasks', $d + ['fk_id_ent' => 1, 'category_id' => 1, 'priority' => 'NORMAL', 'status' => 'TODO', 'created_at' => now(), 'source' => 'MANUAL', 'assigned_by_user_id' => $this->owner->id, 'owner_user_id' => $this->owner->id]));
        $task(['title' => 'Late urgent', 'priority' => 'URGENT', 'due_at' => $day(-2), 'marketplace' => $mp]);
        $task(['title' => 'Today high', 'priority' => 'HIGH', 'due_at' => $day(0), 'created_at' => $day(-40)]);
        $task(['title' => 'Next week', 'due_at' => $day(3), 'source' => 'RULE', 'rule_code' => 'AUD_RULE_Y', 'marketplace' => $mp]);

        $d = $this->getJson('/api/tasks?scope=all&chip=open')->assertOk()->json();
        $more = collect($d['more'])->keyBy('key');
        $n = fn ($k) => array_map(fn ($o) => [$o[0], $o[2]], $more[$k]['options']);
        $this->assertSame([['URGENT', 1], ['HIGH', 1], ['NORMAL', 1]], $n('priority'));
        $this->assertSame([['late', 1], ['today', 1], ['week', 1]], $n('due'));
        $this->assertSame([['today', 2], ['7', 2], ['30', 2], ['old', 1]], $n('created'), 'newer bands sit inside the wider ones');
        $this->assertSame([[(string) $mp, 2]], $n('marketplace')); $this->assertSame('eBay', $more['marketplace']['options'][0][1]);
        $this->assertSame([['AUD_RULE_Y', 1]], $n('rule'));

        $t = fn (string $q) => array_column($this->getJson('/api/tasks?scope=all&chip=open&' . $q)->json('tasks'), 'title');
        $this->assertSame(['Late urgent'], $t('priority=URGENT'));
        $this->assertSame(['Today high'], $t('due=today'));
        $this->assertSame(['Next week'], $t('due=week&marketplace=' . $mp));
        $this->assertSame(['Today high'], $t('created=old'));
        $this->assertSame(['Late urgent', 'Today high'], $t('priority=URGENT,HIGH'));
        $e = $this->getJson('/api/tasks?scope=all&chip=open&priority=URGENT')->json('more');
        $this->assertSame([[(string) $mp, 1]], array_map(fn ($o) => [$o[0], $o[2]], collect($e)->firstWhere('key', 'marketplace')['options']), 'counts follow the other filters');
    }
}
