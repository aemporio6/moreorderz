<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 03-12: every bank account gets a short code (shown instead of the person's name), and two bank accounts that are one can be merged (and split again). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t_account_banks', function (Blueprint $t) {
            if (! Schema::hasColumn('t_account_banks', 'bank_code')) $t->string('bank_code', 24)->nullable()->index();
            if (! Schema::hasColumn('t_account_banks', 'fk_merged_into')) $t->integer('fk_merged_into')->nullable()->index();
        });
        \App\Services\BankCodes::fill();
    }

    public function down(): void
    {
        Schema::table('t_account_banks', function (Blueprint $t) { $t->dropColumn(['bank_code', 'fk_merged_into']); });
    }
};
