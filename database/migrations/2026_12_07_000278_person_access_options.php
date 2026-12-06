<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 13.1b (owner 07-12 03:08): per person which partners and whose stock, and what of a bank (balance, numbers, transactions from when). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE mo_user_scopes MODIFY kind ENUM('SHOP','LOCATION','VENDOR','COMPANY','BANK','PARTNER','STOCK_OWNER') NOT NULL");
        if (! Schema::hasTable('mo_user_options')) Schema::create('mo_user_options', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('opt', 40); $t->string('value', 40); $t->unsignedBigInteger('updated_by')->nullable(); $t->dateTime('updated_at'); $t->unique(['user_id', 'opt']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mo_user_options'); DB::table('mo_user_scopes')->whereIn('kind', ['PARTNER', 'STOCK_OWNER'])->delete();
        DB::statement("ALTER TABLE mo_user_scopes MODIFY kind ENUM('SHOP','LOCATION','VENDOR','COMPANY','BANK') NOT NULL");
    }
};
