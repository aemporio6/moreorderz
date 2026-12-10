<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 10-12 13:03: small old balances stand on the supplier schedule for ever – a button "Not owed any more". The Owner says with a reason that what is
 * left of a term is not owed; the planned and paid amounts stay exactly as they were (nothing of the old record is rewritten), only what is still asked.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('t_src_payment_terms')) return;
        Schema::table('t_src_payment_terms', function (Blueprint $t) {
            if (! Schema::hasColumn('t_src_payment_terms', 'waived_amount')) $t->decimal('waived_amount', 15, 4)->nullable();
            if (! Schema::hasColumn('t_src_payment_terms', 'waived_at')) $t->dateTime('waived_at')->nullable();
            if (! Schema::hasColumn('t_src_payment_terms', 'waived_by')) $t->unsignedBigInteger('waived_by')->nullable();
            if (! Schema::hasColumn('t_src_payment_terms', 'waive_reason')) $t->string('waive_reason', 255)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('t_src_payment_terms')) return;
        Schema::table('t_src_payment_terms', function (Blueprint $t) { foreach (['waived_amount', 'waived_at', 'waived_by', 'waive_reason'] as $c) if (Schema::hasColumn('t_src_payment_terms', $c)) $t->dropColumn($c); });
    }
};
