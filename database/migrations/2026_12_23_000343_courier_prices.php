<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 23-12 20:44: the price of a parcel where the courier's own price is not known – per courier (and account), from a month on, changeable any time. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pc_courier_prices')) Schema::create('pc_courier_prices', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->string('courier', 40); $t->string('account', 80)->nullable(); $t->string('from_month', 7); $t->bigInteger('price_p'); $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('created_by')->nullable(); $t->dateTime('out_at')->nullable(); $t->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('pc_courier_prices'); }
};
