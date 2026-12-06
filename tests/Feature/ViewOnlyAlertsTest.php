<?php

namespace Tests\Feature;

use App\Services\AlertRules;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 06-12: a view-only login (developer) is never told about other people's work – 41,342 such alerts had queued for one. */
class ViewOnlyAlertsTest extends TestCase
{
    public function test_a_view_only_login_gets_no_alert_about_someone_elses_task(): void
    {
        $dev = $this->makeUser('MANAGER'); DB::table('t_users')->where('id', $dev->id)->update(['view_only' => 1]);
        $other = $this->makeUser('VA');
        $t = (int) DB::table('tasks')->insertGetId(RecordService::fillNotNull('tasks', ['fk_id_ent' => 1, 'title' => 'Not his', 'owner_user_id' => $other->id, 'status' => 'TODO', 'source' => 'MANUAL', 'priority' => 'NORMAL', 'evidence_required' => 0, 'created_at' => now()]));
        $this->assertSame([], AlertRules::send('N2', $dev->id, ['task_ref' => 'T-1', 'title' => 'x', 'first_name' => 'D', 'owner_name' => 'V', 'hours' => 1, 'link' => ''], $t, 'vo-1'));
        $this->assertSame(0, DB::table('tm_messages')->where('user_id', $dev->id)->count());
    }
}
