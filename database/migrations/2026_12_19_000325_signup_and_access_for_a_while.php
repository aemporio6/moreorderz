<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 19-12 19:38: (1) every person makes his own login (name, e-mail, password) – the Owner approves him once and gives the role;
 * (2) access for a while – a role, every right, one right or all shops for a time; when the time is over the old access is simply back (nothing was overwritten).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('t_users', 'signup_at')) Schema::table('t_users', fn (Blueprint $t) => $t->dateTime('signup_at')->nullable());      // made by the person himself on the sign-in page
        if (! Schema::hasTable('mo_access_grants')) Schema::create('mo_access_grants', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('kind', 12);      // ROLE · PERSON · ALL · RIGHT · ALL_SHOPS
            $t->string('value', 120)->nullable(); $t->dateTime('starts_at'); $t->dateTime('ends_at'); $t->string('reason', 255);
            $t->unsignedBigInteger('granted_by'); $t->dateTime('ended_at')->nullable(); $t->unsignedBigInteger('ended_by')->nullable(); $t->string('end_note', 120)->nullable();
            $t->timestamps(); $t->index(['user_id', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mo_access_grants');
        if (Schema::hasColumn('t_users', 'signup_at')) Schema::table('t_users', fn (Blueprint $t) => $t->dropColumn('signup_at'));
    }
};
