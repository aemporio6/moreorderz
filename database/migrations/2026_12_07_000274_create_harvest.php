<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 07-12 00:33: "anything we make is pulled into + Add by itself – never by memory". Every screen reports the buttons that make something the first time it is opened; + Add lists them. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_create_harvest')) Schema::create('sys_create_harvest', function (Blueprint $t) {
            $t->id(); $t->string('route', 190); $t->string('label', 120); $t->string('btn_id', 80)->nullable(); $t->string('screen_name', 120)->nullable();
            $t->unsignedInteger('seen')->default(1); $t->dateTime('first_seen'); $t->dateTime('last_seen'); $t->tinyInteger('f_active')->default(1); $t->unique(['route', 'label']);
        });
    }

    public function down(): void { Schema::dropIfExists('sys_create_harvest'); }
};
