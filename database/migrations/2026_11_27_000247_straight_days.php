<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** THE BIG PLAN 3.2: per day and area – how much went through by itself, by a hand, and what still waited (the 30-day trend). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_straight_days')) Schema::create('sys_straight_days', function (Blueprint $t) {
            $t->id(); $t->integer('fk_id_ent'); $t->date('day'); $t->string('area', 20); $t->unsignedInteger('auto')->default(0); $t->unsignedInteger('hand')->default(0); $t->unsignedInteger('waiting')->default(0);
            $t->dateTime('updated_at'); $t->unique(['fk_id_ent', 'day', 'area']);
        });
    }

    public function down(): void { Schema::dropIfExists('sys_straight_days'); }
};
