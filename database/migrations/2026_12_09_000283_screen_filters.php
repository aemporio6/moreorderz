<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 14.1: the filter centre – which filters each screen shows (hidden / shown / order / own name); lists get their filters from their form by themselves. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_screen_filters')) Schema::create('sys_screen_filters', function (Blueprint $t) {
            $t->id(); $t->string('screen', 80); $t->string('fkey', 80); $t->string('label', 80)->nullable();
            $t->tinyInteger('f_active')->default(1); $t->integer('sort')->default(500);
            $t->unsignedBigInteger('updated_by')->nullable(); $t->timestamps(); $t->unique(['screen', 'fkey']);
        });
    }

    public function down(): void { Schema::dropIfExists('sys_screen_filters'); }
};
