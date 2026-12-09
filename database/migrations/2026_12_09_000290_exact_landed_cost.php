<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 09-12 23:18: a product has an EXPECTED landed cost (estimate, before the goods arrive) and an EXACT landed cost (from its lots, filled by itself). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('t_product_vendors', 'exact_landed_cost')) Schema::table('t_product_vendors', fn (Blueprint $t) => $t->decimal('exact_landed_cost', 12, 4)->nullable());
        if (DB::table('sys_registry')->exists()) foreach (['t_product_vendor', 'product'] as $f) \App\Console\Commands\MoInstall::loadRegistry($f);
        \App\Services\ProductsList::refreshExact();
    }

    public function down(): void { if (Schema::hasColumn('t_product_vendors', 'exact_landed_cost')) Schema::table('t_product_vendors', fn (Blueprint $t) => $t->dropColumn('exact_landed_cost')); }
};
