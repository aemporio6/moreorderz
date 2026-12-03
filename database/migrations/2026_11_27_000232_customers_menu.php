<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** MR-0072: the Customers menu line opens the customers list (who buys again first); before it pointed to a list that did not exist. */
return new class extends Migration
{
    public function up(): void { DB::table('sidebar_modules')->where('url', '#/list/customers')->update(['url' => '#/customers']); }
    public function down(): void { DB::table('sidebar_modules')->where('url', '#/customers')->update(['url' => '#/list/customers']); }
};
