<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 9.6: two-step for every login – recovery codes (hashes only) and the Owner's "Later" count. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t_users', function (Blueprint $t) {
            if (! Schema::hasColumn('t_users', 'recovery_codes')) $t->text('recovery_codes')->nullable();
            if (! Schema::hasColumn('t_users', 'two_step_later')) $t->unsignedTinyInteger('two_step_later')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('t_users', function (Blueprint $t) { foreach (['recovery_codes', 'two_step_later'] as $c) if (Schema::hasColumn('t_users', $c)) $t->dropColumn($c); });
    }
};
