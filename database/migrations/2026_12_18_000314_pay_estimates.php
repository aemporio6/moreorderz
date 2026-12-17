<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 17-12 22:24: a month can run on an estimate (last month's profit of each shop) so the whole pay is seen working; it is marked, never counted until approved, and gives way to the real statement by itself. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pay_estimates')) Schema::create('pay_estimates', function (Blueprint $t) {
            $t->increments('id'); $t->integer('fk_id_ent'); $t->integer('fk_id_account'); $t->integer('fk_id_branch'); $t->date('period_month'); $t->decimal('profit', 16, 2);
            $t->string('note', 255)->nullable(); $t->tinyInteger('f_active')->default(1); $t->integer('created_by')->nullable(); $t->timestamps();
            $t->unique(['fk_id_ent', 'fk_id_account', 'fk_id_branch', 'period_month'], 'pay_est_one');
        });
        echo "DONE pay estimates\n";
    }

    public function down(): void {}
};
