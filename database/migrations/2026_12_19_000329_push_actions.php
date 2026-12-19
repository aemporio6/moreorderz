<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 19-12 22:12: buttons on the phone notification – one-time keys (30 minutes). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('push_actions')) Schema::create('push_actions', function (Blueprint $t) {
            $t->id(); $t->string('token_hash', 64)->unique(); $t->unsignedBigInteger('user_id'); $t->string('kind', 10); $t->unsignedBigInteger('ref_id'); $t->string('action', 12);
            $t->dateTime('expires_at'); $t->dateTime('used_at')->nullable(); $t->dateTime('created_at')->nullable();
        });
    }

    public function down(): void { Schema::dropIfExists('push_actions'); }
};
