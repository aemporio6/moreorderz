<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 20-12 01:44: a paper (report, screenshot, invoice, bank statement) dropped on the document desk fills a partner-capital line; the line keeps its paper. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['pc_events', 'pc_cash', 'pc_owner_sales'] as $tb) Schema::table($tb, function (Blueprint $t) use ($tb) {
            if (! Schema::hasColumn($tb, 'paper_id')) $t->unsignedBigInteger('paper_id')->nullable()->index();      // mo_intake – the paper it was read from
        });
    }

    public function down(): void
    {
        foreach (['pc_events', 'pc_cash', 'pc_owner_sales'] as $tb) Schema::table($tb, fn (Blueprint $t) => $t->dropColumn('paper_id'));
    }
};
