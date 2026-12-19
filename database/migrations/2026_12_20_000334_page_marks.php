<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 20-12 02:49: on every screen a figure, a row or a word can be highlighted, marked right / wrong and given a note – to show anyone "this is wrong, this is right".
 * A mark sits on the screen (route) and on the thing it was put on (row + column + its own text), seen by the team, done when sorted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mo_marks')) Schema::create('mo_marks', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->string('route', 160)->index(); $t->string('mkey', 255); $t->string('label', 190)->nullable();
            $t->string('color', 10)->nullable();      // yellow · green · red · blue
            $t->string('verdict', 6)->nullable();      // OK · WRONG
            $t->text('note')->nullable(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('done_by')->nullable(); $t->dateTime('done_at')->nullable(); $t->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('mo_marks'); }
};
