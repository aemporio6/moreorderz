<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 26-12 17:35: a level per shop, another job per company, which single right was really used. Three new empty tables: nobody's rights change by this. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mo_user_shop_look')) DB::statement('CREATE TABLE mo_user_shop_look (user_id INT NOT NULL, shop_id INT NOT NULL, created_by INT NULL, created_at DATETIME NULL, PRIMARY KEY (user_id, shop_id))');      // these shops he only looks at
        if (! Schema::hasTable('mo_user_company_jobs')) DB::statement('CREATE TABLE mo_user_company_jobs (user_id INT NOT NULL, ent_id INT NOT NULL, role_code VARCHAR(40) NOT NULL, created_by INT NULL, created_at DATETIME NULL, PRIMARY KEY (user_id, ent_id))');
        if (! Schema::hasTable('mo_right_use')) DB::statement('CREATE TABLE mo_right_use (user_id INT NOT NULL, perm_code VARCHAR(120) NOT NULL, first_on DATE NOT NULL, last_on DATE NOT NULL, days INT NOT NULL DEFAULT 1, PRIMARY KEY (user_id, perm_code), KEY ix_code (perm_code))');
    }

    public function down(): void { foreach (['mo_user_shop_look', 'mo_user_company_jobs', 'mo_right_use'] as $t) Schema::dropIfExists($t); }
};
