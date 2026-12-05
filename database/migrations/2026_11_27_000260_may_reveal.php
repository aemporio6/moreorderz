<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 9.3: only the logins the real Owner names one by one may open secrets. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('t_users', 'may_reveal')) Schema::table('t_users', fn (Blueprint $t) => $t->boolean('may_reveal')->default(false));
    }

    public function down(): void
    {
        if (Schema::hasColumn('t_users', 'may_reveal')) Schema::table('t_users', fn (Blueprint $t) => $t->dropColumn('may_reveal'));
    }
};
