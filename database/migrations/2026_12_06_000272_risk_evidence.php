<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 11.3 (owner 06-12 20:53): a picture of the screen taken when somebody saves on a high-risk screen – kept as evidence. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_risk_evidence')) Schema::create('sys_risk_evidence', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->index(); $t->unsignedBigInteger('fk_id_ent')->default(0);
            $t->string('route', 190); $t->string('form_key', 80)->nullable(); $t->unsignedBigInteger('record_id')->nullable(); $t->string('action', 20)->default('SAVE');
            $t->string('file', 190); $t->unsignedInteger('bytes')->default(0); $t->string('ip', 64)->nullable(); $t->dateTime('created_at')->index();
        });
    }

    public function down(): void { Schema::dropIfExists('sys_risk_evidence'); }
};
