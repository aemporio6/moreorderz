<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 10-12 (ease): the old "Renew contract … 2023" tasks the system took away (000297) had been counted as "done 13 days late" in the
 * person's score and stood as Done waiting for approval. A task that should never have stood is CANCELLED – no score, nothing to approve.
 * Only system tasks and their scores are touched; no business record.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('tasks') || ! Schema::hasTable('task_history')) return;
        $ids = DB::table('task_history as h')->join('tasks as t', 't.id', '=', 'h.task_id')->where('h.new_value', 'AUTO_CLOSED')->where('t.status', 'DONE')->whereNull('t.approved_at')
            ->where(fn ($w) => $w->where('h.reason', 'like', '%kept as history%')->orWhere('h.reason', 'like', '%a newer line of the same%')->orWhere('h.reason', 'like', '%no longer due (inactive or removed)%'))->pluck('t.id')->unique()->values()->all();
        if (! $ids) { echo "DONE history_tasks_no_score 0\n"; return; }
        if (Schema::hasTable('task_scores')) DB::table('task_scores')->whereIn('task_id', $ids)->delete();
        DB::table('tasks')->whereIn('id', $ids)->update(['status' => 'CANCELLED', 'score' => null, 'quality' => null, 'last_update_at' => now()]);
        foreach ($ids as $id) DB::table('task_history')->insert(['task_id' => $id, 'at' => now(), 'user_id' => 0, 'field' => 'status', 'old_value' => 'DONE', 'new_value' => 'CANCELLED', 'reason' => 'Taken away by the system – it was history, not counted in anybody\'s score']);
        echo 'DONE history_tasks_no_score ' . count($ids) . "\n";
    }

    public function down(): void { }
};
