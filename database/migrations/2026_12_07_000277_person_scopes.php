<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Phase 13.1 (owner 07-12 02:49): each person his own access – which companies and which bank accounts, next to shops, locations and suppliers. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE mo_user_scopes MODIFY kind ENUM('SHOP','LOCATION','VENDOR','COMPANY','BANK') NOT NULL");
    }

    public function down(): void
    {
        DB::table('mo_user_scopes')->whereIn('kind', ['COMPANY', 'BANK'])->delete();
        DB::statement("ALTER TABLE mo_user_scopes MODIFY kind ENUM('SHOP','LOCATION','VENDOR') NOT NULL");
    }
};
