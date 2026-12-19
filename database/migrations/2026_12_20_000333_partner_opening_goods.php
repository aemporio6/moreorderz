<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 20-12 02:22: on 1 Jan 2026 the pool was cash in hand + goods (e.g. £23,400 + £31,655) – the goods part is kept beside the cash part. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pc_ventures', function (Blueprint $t) { if (! Schema::hasColumn('pc_ventures', 'opening_goods_p')) $t->bigInteger('opening_goods_p')->nullable()->after('opening_cash_p'); });
    }

    public function down(): void
    {
        Schema::table('pc_ventures', fn (Blueprint $t) => $t->dropColumn('opening_goods_p'));
    }
};
