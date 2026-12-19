<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 19-12 (Rule 0): free phone notifications (Web Push) – a person's phones / browsers, and which bell messages went to them. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('push_subscriptions')) Schema::create('push_subscriptions', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->index(); $t->string('endpoint_hash', 64)->unique(); $t->text('endpoint'); $t->string('p256dh', 120); $t->string('auth', 60);
            $t->string('device', 120)->nullable(); $t->unsignedSmallInteger('fails')->default(0); $t->dateTime('last_ok_at')->nullable(); $t->timestamps();
        });
        if (! Schema::hasColumn('tm_notifications', 'pushed_at')) Schema::table('tm_notifications', fn (Blueprint $t) => $t->dateTime('pushed_at')->nullable());
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
        if (Schema::hasColumn('tm_notifications', 'pushed_at')) Schema::table('tm_notifications', fn (Blueprint $t) => $t->dropColumn('pushed_at'));
    }
};
