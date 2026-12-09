<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A shop's limited company was kept in a tiny number column (up to 127) – the 128th company could never own a shop. Now a normal id column. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('t_branches', 'fk_id_company')) DB::statement('ALTER TABLE t_branches MODIFY fk_id_company INT UNSIGNED NOT NULL DEFAULT 0');
    }

    public function down(): void {}
};
