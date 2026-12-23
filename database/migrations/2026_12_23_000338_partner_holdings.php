<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 23-12: where the partners' money is now – goods by place, money at each marketplace and in the bank, owed to us, still to pay. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pc_holdings')) Schema::create('pc_holdings', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->unsignedBigInteger('venture_id')->index(); $t->date('as_of')->index();
            $t->string('kind', 8);      // GOODS · MONEY · OWED (to us) · DUE (we still pay – counts minus)
            $t->string('place', 80); $t->string('item', 120)->nullable(); $t->decimal('units', 14, 2)->nullable();
            $t->bigInteger('amount_p');      // pence
            $t->string('source', 10)->default('MANUAL'); $t->string('ref', 120)->nullable(); $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('reverses_id')->nullable()->index(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('pc_holdings'); }
};
