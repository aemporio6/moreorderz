<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Audit 24-12 (owner 17:05 yes): a pay slip held when its month was approved keeps "its cost waits"; released, the cost is booked and its journal remembered. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pay_slips', 'cost_waits')) Schema::table('pay_slips', function (Blueprint $t) { $t->tinyInteger('cost_waits')->default(0); $t->unsignedBigInteger('cost_journal_id')->nullable(); });
        DB::table('pay_slips')->whereIn('status', ['HELD', 'DISPUTED'])->whereIn('fk_id_run', DB::table('pay_runs')->where('status', 'APPROVED')->whereNotNull('journal_id')->pluck('id'))
            ->whereNotIn('id', DB::table('gl_lines')->where('memo', 'like', 'Pay slip %')->pluck('memo')->map(fn ($m) => (int) preg_replace('/\D/', '', $m))->all() ?: [0])->update(['cost_waits' => 1]);
    }

    public function down(): void { if (Schema::hasColumn('pay_slips', 'cost_waits')) Schema::table('pay_slips', fn (Blueprint $t) => $t->dropColumn(['cost_waits', 'cost_journal_id'])); }
};
