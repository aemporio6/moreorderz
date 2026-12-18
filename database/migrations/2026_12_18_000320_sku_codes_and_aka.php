<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 18-12 22:49: the letters in front of a SKU (ALX-, AXL-, VAL-, HX-, TX- …) say where it is bought or sold – a central list says what
 * each code means, chosen once from a dropdown, used everywhere. And one account can have two numbers (both right): the register keeps the other.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mo_sku_codes')) Schema::create('mo_sku_codes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->default(1); $t->string('code', 12); $t->string('kind', 12)->default('SUPPLIER');
            $t->unsignedBigInteger('fk_id_vendor')->nullable(); $t->string('label', 120)->nullable();
            $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps(); $t->unique(['fk_id_ent', 'code'], 'uq_sku_code');
        });
        if (Schema::hasTable('mo_acct_register') && ! Schema::hasColumn('mo_acct_register', 'aka_nos')) Schema::table('mo_acct_register', fn (Blueprint $t) => $t->string('aka_nos', 60)->nullable()->after('old_no'));
    }

    public function down(): void { Schema::dropIfExists('mo_sku_codes'); if (Schema::hasColumn('mo_acct_register', 'aka_nos')) Schema::table('mo_acct_register', fn (Blueprint $t) => $t->dropColumn('aka_nos')); }
};
