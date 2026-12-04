<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** THE BIG PLAN 8.1f (owner 04-12 12:53): hand over from a person who left to the one who takes his place – every moved row kept for Undo. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_handovers')) Schema::create('sys_handovers', function (Blueprint $t) {
            $t->id(); $t->integer('fk_id_ent'); $t->integer('from_id'); $t->integer('to_id'); $t->date('from_date'); $t->string('reason', 255); $t->boolean('switched_off')->default(0);
            $t->longText('moved_json')->nullable(); $t->text('counts_json')->nullable(); $t->integer('created_by')->nullable(); $t->dateTime('created_at'); $t->dateTime('undone_at')->nullable();
            $t->index(['fk_id_ent', 'from_id']); $t->index(['fk_id_ent', 'to_id']);
        });
    }

    public function down(): void { Schema::dropIfExists('sys_handovers'); }
};
