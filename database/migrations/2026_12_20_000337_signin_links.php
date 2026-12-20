<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 20-12 13:08 (sign-in without a password, part 2): a one-time sign-in link by e-mail / WhatsApp – only its hash is kept. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_signin_links')) Schema::create('sys_signin_links', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->index(); $t->string('token_hash', 64)->unique(); $t->boolean('remember')->default(true);
            $t->string('ip', 64)->nullable(); $t->string('used_ip', 64)->nullable(); $t->timestamp('created_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamp('used_at')->nullable();
        });
    }

    public function down(): void { Schema::dropIfExists('sys_signin_links'); }
};
