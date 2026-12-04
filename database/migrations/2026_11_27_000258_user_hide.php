<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 9.1 (owner 05-12 04:08): what one person may NOT see – bank details, personal details, cost / profit, selling prices, sales figures, a marketplace, partners' accounts. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mo_user_hide')) return;
        Schema::create('mo_user_hide', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->index(); $t->string('hide_key', 40); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamp('created_at')->nullable();
            $t->unique(['user_id', 'hide_key']);
        });
    }

    public function down(): void { Schema::dropIfExists('mo_user_hide'); }
};
