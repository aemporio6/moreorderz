<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rule 0 review 19-12: a self-made login confirms its e-mail before the Owner is asked; the time its link was sent. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t_users', function (Blueprint $t) {
            if (! Schema::hasColumn('t_users', 'email_confirm_hash')) $t->string('email_confirm_hash', 64)->nullable();
            if (! Schema::hasColumn('t_users', 'email_confirm_sent_at')) $t->dateTime('email_confirm_sent_at')->nullable();
            if (! Schema::hasColumn('t_users', 'email_confirmed_at')) $t->dateTime('email_confirmed_at')->nullable();
        });
        if (Schema::hasTable('mo_access_grants')) \Illuminate\Support\Facades\DB::statement('ALTER TABLE mo_access_grants MODIFY kind VARCHAR(20) NOT NULL');      // ALL_COMPANIES is 13 letters
    }

    public function down(): void
    {
        Schema::table('t_users', function (Blueprint $t) { foreach (['email_confirm_hash', 'email_confirm_sent_at', 'email_confirmed_at'] as $c) if (Schema::hasColumn('t_users', $c)) $t->dropColumn($c); });
    }
};
