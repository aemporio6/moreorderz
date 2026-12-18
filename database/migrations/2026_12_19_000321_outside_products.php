<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 19-12 00:10: a product that is not our stock (bought outside – AliExpress, Amazon …) can get our own SKU; it is marked "outside", never counted as inventory. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('t_product_vendors', 'f_outside')) Schema::table('t_product_vendors', fn (Blueprint $t) => $t->boolean('f_outside')->default(false));
    }

    public function down(): void { if (Schema::hasColumn('t_product_vendors', 'f_outside')) Schema::table('t_product_vendors', fn (Blueprint $t) => $t->dropColumn('f_outside')); }
};
