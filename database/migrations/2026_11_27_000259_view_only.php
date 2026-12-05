<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 9.2: a "View only" login – the whole tool read-only for that person. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('t_users', 'view_only')) Schema::table('t_users', fn (Blueprint $t) => $t->boolean('view_only')->default(false));
    }

    public function down(): void
    {
        if (Schema::hasColumn('t_users', 'view_only')) Schema::table('t_users', fn (Blueprint $t) => $t->dropColumn('view_only'));
    }
};
