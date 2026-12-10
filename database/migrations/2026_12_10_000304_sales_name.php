<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 17.1 (owner 10-12 23:32): "Sales lines" said nothing to him – the menu line is "Sales – every order". */
return new class extends Migration {
    public function up(): void
    {
        $n = DB::table('sidebar_modules')->whereIn('module_name', ['Orders / sales lines', 'Sales lines'])->update(['module_name' => 'Sales – every order']);
        echo "DONE sales_name $n\n";
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_name', 'Sales – every order')->update(['module_name' => 'Orders / sales lines']); }
};
