<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 24-12 05:50: a loan entered by mistake can be cancelled – its bookings are reversed, the row stays with who / when / why. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('fin_loans', 'cancelled_at')) Schema::table('fin_loans', function (Blueprint $t) {
            $t->dateTime('cancelled_at')->nullable(); $t->integer('cancelled_by')->nullable(); $t->string('cancel_reason', 255)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('fin_loans', 'cancelled_at')) Schema::table('fin_loans', fn (Blueprint $t) => $t->dropColumn(['cancelled_at', 'cancelled_by', 'cancel_reason']));
    }
};
