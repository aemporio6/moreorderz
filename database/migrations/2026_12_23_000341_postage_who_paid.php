<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 23-12 18:40: of every postage line, who paid it (the customer, we, or the marketplace) and what came in the payout for it. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pc_costs', 'paid_by')) Schema::table('pc_costs', fn (Blueprint $t) => $t->string('paid_by', 12)->nullable());
        if (! Schema::hasColumn('pc_costs', 'customer_p')) Schema::table('pc_costs', fn (Blueprint $t) => $t->bigInteger('customer_p')->nullable());
    }

    public function down(): void { Schema::table('pc_costs', fn (Blueprint $t) => $t->dropColumn(['paid_by', 'customer_p'])); }
};
