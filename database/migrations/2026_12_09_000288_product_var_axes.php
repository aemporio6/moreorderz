<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 09-12 21:17: the product form's Variations tab says what varies (a dropdown of the central list VARIANT_AXIS); the builder starts from it. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('t_product_vendors', 'var_axes')) Schema::table('t_product_vendors', fn (Blueprint $t) => $t->string('var_axes', 200)->nullable());
        if (DB::table('sys_registry')->exists()) foreach (['t_product_vendor', 'product'] as $f) \App\Console\Commands\MoInstall::loadRegistry($f);
    }

    public function down(): void { if (Schema::hasColumn('t_product_vendors', 'var_axes')) Schema::table('t_product_vendors', fn (Blueprint $t) => $t->dropColumn('var_axes')); }
};
