<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 8.2e: what was read from a web page for a product (eBay, Amazon, any shop) – the link, its title and price; a price kept here is a competitor's price beside ours. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_web_finds')) return;
        Schema::create('product_web_finds', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->unsignedBigInteger('fk_id_product')->index();
            $t->string('url', 1000); $t->string('site', 120)->nullable(); $t->string('title', 500)->nullable();
            $t->decimal('price', 12, 2)->nullable(); $t->string('currency', 3)->nullable(); $t->boolean('f_price')->default(false);      // kept as a competitor price
            $t->boolean('read_ok')->default(true); $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('created_by')->nullable(); $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void { Schema::dropIfExists('product_web_finds'); }
};
