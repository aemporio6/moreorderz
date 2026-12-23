<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 23-12 23:00: profit, bleeding (money lost) and expenses – by month, account, product and stock. Only shown: these lines never touch a partner's capital. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pc_item_months')) Schema::create('pc_item_months', function (Blueprint $t) {      // what one product earned in a month (or from – to, when a report has only the whole period)
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->string('account', 80); $t->string('from_month', 7); $t->string('month', 7)->index(); $t->string('grp', 80)->nullable(); $t->string('product', 160); $t->integer('units')->default(0);
            foreach (['sales_p', 'fees_p', 'goods_p', 'ads_p', 'post_p', 'lost_p', 'profit_p'] as $c) $t->bigInteger($c)->default(0);
            $t->string('source', 12)->default('MANUAL'); $t->string('ref', 120)->nullable()->index(); $t->string('note', 255)->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->dateTime('out_at')->nullable(); $t->string('out_why', 255)->nullable(); $t->timestamps();
        });
        if (! Schema::hasTable('pc_losses')) Schema::create('pc_losses', function (Blueprint $t) {      // amount: plus = lost or spent, minus = got back
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->string('account', 80)->nullable(); $t->string('from_month', 7); $t->string('month', 7)->index(); $t->string('side', 8); $t->string('kind', 60); $t->string('grp', 80)->nullable(); $t->string('product', 160)->nullable();
            $t->integer('units')->nullable(); $t->bigInteger('amount_p')->default(0); $t->string('state', 8)->default('COUNTED');
            $t->string('source', 12)->default('MANUAL'); $t->string('ref', 120)->nullable()->index(); $t->string('note', 255)->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->dateTime('out_at')->nullable(); $t->string('out_why', 255)->nullable(); $t->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('pc_losses'); Schema::dropIfExists('pc_item_months'); }
};
