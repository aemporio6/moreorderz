<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 24-12 17:05: old tasks the tool made stand in ONE line per kind and person (TaskLateLine). A new state IN_LINE; nothing is deleted. */
return new class extends Migration
{
    public function up(): void
    {
        $type = (string) (DB::selectOne("SHOW COLUMNS FROM tasks LIKE 'status'")->Type ?? '');
        if (! str_contains($type, 'IN_LINE')) DB::statement("ALTER TABLE tasks MODIFY status " . str_replace(')', ",'IN_LINE')", $type) . " NOT NULL DEFAULT 'TODO'");
        if (! Schema::hasColumn('tasks', 'fk_id_line')) Schema::table('tasks', fn (Blueprint $t) => $t->unsignedBigInteger('fk_id_line')->nullable()->index('ix_task_line'));
        if (! DB::table('sys_rules')->where('rule_code', 'TASK_LATE_LINE')->exists()) DB::table('sys_rules')->insert(['rule_code' => 'TASK_LATE_LINE', 'name' => 'Old tasks of one kind in one line', 'module' => 'Tasks', 'level' => 'INFO', 'assign_to' => 'role:OWNER', 'due_days' => 30,
            'handler' => 'TaskLateLine::sweep', 'f_active' => 1, 'priority' => 'LOW', 'category_id' => 1, 'dedupe_key' => 'TASK_LATE_LINE:<kind>:<company>:<person>', 'auto_close' => 'when nothing is left in the line', 'fix_link' => '#/tasks']);
    }

    public function down(): void { DB::table('tasks')->where('status', 'IN_LINE')->update(['status' => 'TODO']); }
};
