<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 24-12 18:17: VAT is a matter of each company, not of the whole system. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mo_vat_returns', 'fk_id_company')) {
            Schema::table('mo_vat_returns', fn (Blueprint $t) => $t->unsignedBigInteger('fk_id_company')->default(0)->after('fk_id_ent'));      // 0 = the whole workspace (as before)
            Schema::table('mo_vat_returns', function (Blueprint $t) { $t->unique(['fk_id_ent', 'fk_id_company', 'period_from', 'period_to'], 'ux_vat_company_period'); $t->dropUnique('mo_vat_returns_fk_id_ent_period_from_period_to_unique'); });
        }
        if (! Schema::hasColumn('fin_bank_accounts', 'fk_id_company')) Schema::table('fin_bank_accounts', fn (Blueprint $t) => $t->unsignedBigInteger('fk_id_company')->nullable());      // which of our companies the account belongs to
    }

    public function down(): void {}
};
