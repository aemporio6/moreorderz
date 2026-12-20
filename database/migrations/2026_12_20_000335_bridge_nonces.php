<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 20-12 04:29: each one-time key that opens the practice copy works once. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mo_bridge_nonces')) Schema::create('mo_bridge_nonces', function (Blueprint $t) { $t->id(); $t->string('nonce', 64)->unique(); $t->unsignedBigInteger('user_id'); $t->timestamp('created_at')->nullable(); });
    }

    public function down(): void { Schema::dropIfExists('mo_bridge_nonces'); }
};
