<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Deep audit 04-12: the Label designer menu line carried the number of "Label templates" and so opened that list – it opens its own screen. */
return new class extends Migration
{
    public function up(): void { DB::table('sidebar_modules')->where('module_key', 'M_LABEL_DESIGNER')->update(['screen_no' => '']); }
    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_LABEL_DESIGNER')->update(['screen_no' => '17.10']); }
};
