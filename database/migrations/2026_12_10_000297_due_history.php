<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 10-12 (ease – "cheezein Done ki taraf jayein, atkein nahi"): 18 late tasks "Renew contract – … – due 2023" stood on My tasks – every old
 * job line of every person, years past. Two settings on the due source (the back end, not the code):
 *   one_per      – only the LATEST date of each group counts (a person has one contract to renew, not one per old job line);
 *   history_days – a date older than this is history, not a task.
 * Nothing in the old records is changed – only what the engine reads.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('sys_due_sources')) return;
        Schema::table('sys_due_sources', function (Blueprint $t) {
            if (! Schema::hasColumn('sys_due_sources', 'one_per')) $t->string('one_per', 60)->nullable();
            if (! Schema::hasColumn('sys_due_sources', 'history_days')) $t->unsignedInteger('history_days')->nullable();
        });
        DB::table('sys_due_sources')->where('source_table', 't_account_job_history')->where('date_column', 'd_contract_renewal_date')->update(['one_per' => 'fk_id_account', 'history_days' => 730]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('sys_due_sources')) return;
        Schema::table('sys_due_sources', function (Blueprint $t) { foreach (['one_per', 'history_days'] as $c) if (Schema::hasColumn('sys_due_sources', $c)) $t->dropColumn($c); });
    }
};
