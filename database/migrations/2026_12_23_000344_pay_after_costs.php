<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 23-12 21:19: first all costs (postage and the rest), then the % of a team member; a salary beside the %; a month of his can be made more or less with a reason. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pc_pay_rules', 'first_types_json')) Schema::table('pc_pay_rules', fn (Blueprint $t) => $t->text('first_types_json')->nullable());      // empty = every cost type
        if (! Schema::hasColumn('pc_pay_rules', 'salary_first')) Schema::table('pc_pay_rules', fn (Blueprint $t) => $t->boolean('salary_first')->default(false));
        if (! Schema::hasTable('pc_pay_adjusts')) Schema::create('pc_pay_adjusts', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->unsignedBigInteger('person_id')->index(); $t->unsignedBigInteger('venture_id'); $t->string('account', 80)->nullable(); $t->string('month', 7); $t->bigInteger('amount_p'); $t->string('state', 8)->default('NOTE'); $t->string('note', 255);
            $t->unsignedBigInteger('created_by')->nullable(); $t->dateTime('out_at')->nullable(); $t->string('out_why', 255)->nullable(); $t->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('pc_pay_adjusts'); Schema::table('pc_pay_rules', fn (Blueprint $t) => $t->dropColumn(['first_types_json', 'salary_first'])); }
};
