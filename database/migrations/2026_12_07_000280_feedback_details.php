<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 07-12 03:52: the feedback window in English with dropdowns for every part of the need (area, part, problem, who is affected, how often, expected). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sys_feedback', 'details')) Schema::table('sys_feedback', function (Blueprint $t) { $t->text('details')->nullable(); $t->text('expected')->nullable(); });
    }

    public function down(): void { Schema::table('sys_feedback', function (Blueprint $t) { $t->dropColumn(['details', 'expected']); }); }
};
