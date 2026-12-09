<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 10-12 02:47: a value added through "+ Add" knows who added it and when (the grace time to correct it, then it is fixed in Setup). */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('sys_field_options', 'created_by')) DB::statement('ALTER TABLE sys_field_options ADD created_by INT NULL, ADD created_at DATETIME NULL');
        echo "DONE add_lock\n";
    }

    public function down(): void {}
};
