<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 24-12 18:17: only what needs him pops up, the rest is one line a day. Old unread lines are marked as read (nothing is deleted). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tm_notifications', function (Blueprint $t) {
            if (! Schema::hasColumn('tm_notifications', 'level')) $t->string('level', 4)->nullable();          // NOW = pops up · DAY = waits in the list
            if (! Schema::hasColumn('tm_notifications', 'grp')) $t->string('grp', 40)->nullable();              // one line per kind and day (N5:20261224)
            if (! Schema::hasColumn('tm_notifications', 'n')) $t->unsignedInteger('n')->default(1);
            if (! Schema::hasColumn('tm_notifications', 'popped_at')) $t->dateTime('popped_at')->nullable();    // shown on top by the phone agent
        });
        if (! Schema::hasIndex('tm_notifications', 'ix_tmn_user_grp')) Schema::table('tm_notifications', fn (Blueprint $t) => $t->index(['user_id', 'grp'], 'ix_tmn_user_grp'));
        if (! Schema::hasColumn('sys_devices', 'now_at')) Schema::table('sys_devices', fn (Blueprint $t) => $t->dateTime('now_at')->nullable());      // the agent asked "anything now?"
        do { $n = DB::table('tm_notifications')->whereNull('read_at')->where('created_at', '<', now()->subDays(2))->limit(20000)->update(['read_at' => now()]); } while ($n > 0);
    }

    public function down(): void {}
};
