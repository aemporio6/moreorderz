<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 9.7: passkeys (fingerprint / face) – only the public key, the credential id, the counter and a device name. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_passkeys')) Schema::create('sys_passkeys', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->index(); $t->string('credential_id', 512)->unique(); $t->text('public_key'); $t->smallInteger('alg');
            $t->unsignedBigInteger('sign_count')->default(0); $t->string('name', 80)->nullable(); $t->dateTime('last_used_at')->nullable(); $t->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('sys_passkeys'); }
};
