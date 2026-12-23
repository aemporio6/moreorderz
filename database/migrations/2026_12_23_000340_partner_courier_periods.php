<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 23-12 18:06: the courier account kept from the mailbox (what was found, what not, from when to when); what a marketplace says it holds; a month closed with its balances. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pc_courier_mails')) Schema::create('pc_courier_mails', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent'); $t->string('provider_id', 80); $t->string('courier', 40); $t->string('kind', 8); $t->dateTime('mail_at')->index();
            $t->string('ref', 60)->nullable(); $t->unsignedInteger('parcels')->default(0); $t->unsignedInteger('listed')->default(0); $t->bigInteger('amount_p')->nullable();
            $t->text('split_json')->nullable(); $t->string('split_by', 6)->default('AUTO'); $t->timestamps(); $t->unique(['fk_id_ent', 'provider_id']);
        });
        if (! Schema::hasTable('pc_account_checks')) Schema::create('pc_account_checks', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->string('account', 80); $t->date('as_of'); $t->bigInteger('money_p')->nullable(); $t->bigInteger('goods_p')->nullable(); $t->string('note', 255)->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
        if (! Schema::hasTable('pc_closings')) Schema::create('pc_closings', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->string('to_month', 7); $t->longText('balances_json'); $t->string('note', 255)->nullable(); $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('opened_at')->nullable(); $t->unsignedBigInteger('opened_by')->nullable(); $t->string('opened_why', 255)->nullable(); $t->timestamps();
        });
        foreach (['units' => fn ($t) => $t->unsignedInteger('units')->nullable(), 'courier' => fn ($t) => $t->string('courier', 40)->nullable()] as $c => $f) if (! Schema::hasColumn('pc_costs', $c)) Schema::table('pc_costs', $f);
    }

    public function down(): void { foreach (['pc_closings', 'pc_account_checks', 'pc_courier_mails'] as $t) Schema::dropIfExists($t); Schema::table('pc_costs', fn ($t) => $t->dropColumn(['units', 'courier'])); }
};
