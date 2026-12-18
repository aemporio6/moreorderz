<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 18-12: the SKU centre – a listing SKU the system made itself (in the pattern of the shop's other SKUs) is marked, so everybody sees it was not typed by a person. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('t_product_listings') && ! Schema::hasColumn('t_product_listings', 'f_sku_by_system')) Schema::table('t_product_listings', fn (Blueprint $t) => $t->boolean('f_sku_by_system')->default(false));
    }

    public function down(): void {}
};
