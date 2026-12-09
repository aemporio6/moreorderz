<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 09-12 21:17: a shop is made with everything that belongs to it – brands sold there (several), supervisor from the people list, the main boxes in Quick. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('t_branches', 'brand_ids')) Schema::table('t_branches', fn (Blueprint $t) => $t->string('brand_ids', 200)->nullable());
        if (DB::table('sys_registry')->exists()) foreach (['t_branch', 'shop'] as $f) \App\Console\Commands\MoInstall::loadRegistry($f);
    }

    public function down(): void { if (Schema::hasColumn('t_branches', 'brand_ids')) Schema::table('t_branches', fn (Blueprint $t) => $t->dropColumn('brand_ids')); }
};
