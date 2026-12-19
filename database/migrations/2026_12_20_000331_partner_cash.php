<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 20-12 01:02 – the pool's cash watch and the owner's own stock sold in partnership accounts.
 *  • pc_cash: the pool's money lines (payouts in, buying / costs paid out), from bank lines, reports or typed with a reason. Partner money stays in pc_events.
 *    When the pool's cash (with the sales money back in) would go below nothing, whoever paid (the venture's funder) put money in from that date.
 *  • pc_owner_sales: an owner's product sold by a partnership shop in a month – units, money after fees, landed cost each, the treatment used and what is owed to the owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pc_ventures', function (Blueprint $t) {
            if (! Schema::hasColumn('pc_ventures', 'opening_cash_p')) $t->bigInteger('opening_cash_p')->nullable()->after('start_date');      // cash part of the opening (the rest was goods)
            if (! Schema::hasColumn('pc_ventures', 'funder_party_id')) $t->unsignedBigInteger('funder_party_id')->nullable()->after('opening_cash_p');      // who pays when the pool's cash runs out
        });
        Schema::table('pc_products', function (Blueprint $t) {
            if (! Schema::hasColumn('pc_products', 'landed_each_p')) $t->integer('landed_each_p')->nullable()->after('treatment');      // landed cost of one unit, pence
            if (! Schema::hasColumn('pc_products', 'owner_share_pct')) $t->decimal('owner_share_pct', 7, 4)->nullable()->after('landed_each_p');      // SHARE: the owner's part of the profit
        });
        if (! Schema::hasTable('pc_cash')) Schema::create('pc_cash', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->unsignedBigInteger('venture_id')->index(); $t->date('line_date')->index();
            $t->bigInteger('amount_p');      // + money came in, − money went out
            $t->string('kind', 10)->default('TRADE');      // TRADE · PARTNER (partner money – kept in the events, not counted twice)
            $t->string('source', 10)->default('MANUAL'); $t->string('ref', 120)->nullable(); $t->unsignedBigInteger('bank_txn_id')->nullable()->index();
            $t->string('note', 255)->nullable(); $t->unsignedBigInteger('reverses_id')->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
        if (! Schema::hasTable('pc_owner_sales')) Schema::create('pc_owner_sales', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->unsignedBigInteger('product_id')->index(); $t->unsignedBigInteger('venture_id')->nullable(); $t->char('month', 7);
            $t->integer('units')->default(0); $t->bigInteger('sales_p')->default(0); $t->bigInteger('net_p')->default(0);      // net = after the marketplace fees
            $t->integer('landed_each_p')->default(0); $t->string('treatment', 8); $t->decimal('owner_share_pct', 7, 4)->nullable();
            $t->bigInteger('owed_p')->default(0);      // what the partnership owes the owner for these units
            $t->string('source', 10)->default('REPORT'); $t->string('note', 255)->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
            $t->unique(['product_id', 'venture_id', 'month'], 'pc_owner_sales_one');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pc_owner_sales'); Schema::dropIfExists('pc_cash');
        Schema::table('pc_products', fn (Blueprint $t) => $t->dropColumn(['landed_each_p', 'owner_share_pct']));
        Schema::table('pc_ventures', fn (Blueprint $t) => $t->dropColumn(['opening_cash_p', 'funder_party_id']));
    }
};
