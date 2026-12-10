<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audit 10-12: a sweep rule could open thousands of the same task (one per listing, per record, per product).
 * sys_rules.pile_cap = how many stay open at one time (0 = no limit); the rest wait in ONE task "N more waiting"
 * and open by themselves as the open ones get done. task_pile_waiting keeps what waits, so the count is exact.
 */
return new class extends Migration {
    public const CAPS = ['LST_STATUS' => 25, 'DQ_ITEM_NOTE' => 25, 'STK_NO_COST' => 25, 'SRC_LOT_NO_COST' => 25, 'WH_SKU_NO_HOME' => 25, 'DQ_PARENT_INACTIVE' => 25, 'STK_NO_LOCATION' => 25];

    public function up(): void
    {
        if (! Schema::hasColumn('sys_rules', 'pile_cap')) Schema::table('sys_rules', fn (Blueprint $t) => $t->unsignedInteger('pile_cap')->default(0));
        if (! Schema::hasTable('task_pile_waiting')) Schema::create('task_pile_waiting', function (Blueprint $t) {
            $t->id(); $t->string('rule_code', 60); $t->unsignedBigInteger('fk_id_ent')->default(0); $t->string('dedupe_key', 190)->unique(); $t->dateTime('seen_at');
            $t->index(['rule_code', 'fk_id_ent']);
        });
        $moved = 0;
        foreach (self::CAPS as $code => $cap) {
            DB::table('sys_rules')->where('rule_code', $code)->where('pile_cap', 0)->update(['pile_cap' => $cap]);
            try { $moved += \App\Services\TaskEngine::pileTrim($code); } catch (\Throwable $e) { echo 'pile ' . $code . ': ' . $e->getMessage() . "\n"; }
        }
        echo "DONE task_pile $moved\n";
    }

    public function down(): void { }
};
