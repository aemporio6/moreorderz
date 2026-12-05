<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 9.5: a trusted device – signed in for 30 days (renewed by use), the second step asked once per device. Only a hash of its key is kept. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_trusted_devices')) Schema::create('sys_trusted_devices', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->index(); $t->char('token_hash', 64)->unique(); $t->char('pw_mark', 16);
            $t->string('label', 120)->nullable(); $t->string('ip', 45)->nullable(); $t->string('country', 2)->nullable();
            $t->boolean('signed_in')->default(true); $t->char('session_hash', 64)->nullable();
            $t->dateTime('last_used_at')->nullable(); $t->dateTime('expires_at'); $t->dateTime('ended_at')->nullable(); $t->string('end_reason', 40)->nullable(); $t->unsignedBigInteger('ended_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('sys_trusted_devices'); }
};
