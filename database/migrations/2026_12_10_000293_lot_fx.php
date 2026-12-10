<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 10-12 06:25: every batch (lot) shows the rate of its own day – currency, rate, cost in that currency – locked, never changed after. */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('fin_lots', 'fx_currency')) DB::statement('ALTER TABLE fin_lots ADD fx_currency CHAR(3) NULL, ADD fx_rate DECIMAL(18,8) NULL, ADD unit_cost_cur DECIMAL(18,4) NULL, ADD fx_date DATE NULL');
        if (! Schema::hasColumn('t_src_po', 'rate_locked_at')) DB::statement('ALTER TABLE t_src_po ADD rate_locked_at DATETIME NULL');
        echo "DONE lot_fx\n";
    }

    public function down(): void {}
};
