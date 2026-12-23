<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 23-12 16:05: who gets what % (or salary) of which account from which month – every % the owner's own setting – and the expenses beside it. Nothing is deleted: a line is ended or taken out. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pc_people')) Schema::create('pc_people', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->string('name', 120); $t->string('work', 120)->nullable(); $t->timestamps();
        });
        if (! Schema::hasTable('pc_account_months')) Schema::create('pc_account_months', function (Blueprint $t) {      // the figures a % is worked out on
            $t->id(); $t->unsignedBigInteger('fk_id_ent'); $t->string('account', 80); $t->string('month', 7);
            $t->bigInteger('sales_p')->default(0); $t->bigInteger('gross_p')->default(0); $t->bigInteger('profit_p')->default(0);
            $t->string('source', 10)->default('MANUAL'); $t->string('note', 255)->nullable(); $t->timestamps(); $t->unique(['fk_id_ent', 'account', 'month']);
        });
        if (! Schema::hasTable('pc_pay_rules')) Schema::create('pc_pay_rules', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->unsignedBigInteger('person_id')->index(); $t->unsignedBigInteger('venture_id')->index(); $t->text('accounts_json');
            $t->string('basis', 8)->default('PROFIT'); $t->decimal('pct', 7, 4)->default(0); $t->bigInteger('fixed_p')->default(0); $t->string('loss_rule', 6)->default('MONTH');
            $t->string('from_month', 7); $t->string('to_month', 7)->nullable(); $t->string('state', 8)->default('NOTE'); $t->string('note', 255)->nullable();
            $t->dateTime('out_at')->nullable(); $t->string('out_why', 255)->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
        if (! Schema::hasTable('pc_costs')) Schema::create('pc_costs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->unsignedBigInteger('venture_id')->index(); $t->unsignedBigInteger('person_id')->nullable()->index(); $t->string('account', 80)->nullable();
            $t->string('type', 60); $t->string('item', 160); $t->bigInteger('amount_p'); $t->string('from_month', 7); $t->string('to_month', 7)->nullable(); $t->string('state', 8)->default('NOTE');
            $t->string('source', 10)->default('MANUAL'); $t->string('note', 255)->nullable(); $t->dateTime('out_at')->nullable(); $t->string('out_why', 255)->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
    }

    public function down(): void { foreach (['pc_costs', 'pc_pay_rules', 'pc_account_months', 'pc_people'] as $t) Schema::dropIfExists($t); }
};
