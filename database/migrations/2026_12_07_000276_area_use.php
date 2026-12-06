<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 11.10: which area of the tool each person really used, one line per person × area × day – for the monthly access review. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_area_use')) Schema::create('sys_area_use', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('area', 20); $t->date('d'); $t->unsignedInteger('hits')->default(1); $t->unique(['user_id', 'area', 'd']);
        });
    }

    public function down(): void { Schema::dropIfExists('sys_area_use'); }
};
