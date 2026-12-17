<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner 17-12 17:29: Money › Team pay opened Loans – both had screen number 9.11. Team pay gets its own number. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sidebar_modules')->where('module_key', 'M_9_PAYROLL')->update(['screen_no' => '9.20', 'module_name' => 'Team pay', 'updated_at' => now()]);
        echo "DONE payroll screen no\n";
    }

    public function down(): void {}
};
