<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** THE BIG PLAN 8.1b: Ask learns – the words of each question kept (to group the ones not understood) and the phrases the Owner taught. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sys_ask_log', 'q_key')) Schema::table('sys_ask_log', function (Blueprint $t) { $t->string('q_key', 190)->nullable()->after('question'); $t->index(['fk_id_ent', 'answered']); });
        if (! Schema::hasTable('sys_ask_phrases')) Schema::create('sys_ask_phrases', function (Blueprint $t) {
            $t->id(); $t->integer('fk_id_ent'); $t->string('phrase', 190); $t->string('intent', 20); $t->integer('taught_by')->nullable(); $t->dateTime('created_at'); $t->dateTime('updated_at')->nullable();
            $t->unique(['fk_id_ent', 'phrase']);
        });
    }

    public function down(): void { Schema::dropIfExists('sys_ask_phrases'); if (Schema::hasColumn('sys_ask_log', 'q_key')) Schema::table('sys_ask_log', fn (Blueprint $t) => $t->dropColumn('q_key')); }
};
