<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 05-12 03:22: the phone agent reports what it did (step, ok / not, why) so every fault is seen on the server – no guessing.
 *  Only steps, button names and errors – never message text, never a picture, never a password. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sys_agent_log')) return;
        Schema::create('sys_agent_log', function (Blueprint $t) {
            $t->id(); $t->string('install', 40)->index(); $t->string('ver', 12)->nullable(); $t->string('model', 60)->nullable(); $t->string('android', 12)->nullable();
            $t->string('event', 40)->index(); $t->boolean('ok')->default(true); $t->string('detail', 1000)->nullable(); $t->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void { Schema::dropIfExists('sys_agent_log'); }
};
