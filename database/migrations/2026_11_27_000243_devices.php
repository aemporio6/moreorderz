<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** THE BIG PLAN 2.0: devices linked once with one press (phone, Chrome extension) – only a hash of each key is kept here; Setup › My devices. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_devices')) Schema::create('sys_devices', function (Blueprint $t) {
            $t->id(); $t->integer('fk_id_ent')->default(0); $t->integer('user_id')->nullable(); $t->string('kind', 12); $t->string('name', 120);
            $t->string('status', 10)->default('PAIRING');      // PAIRING → ALLOWED → ACTIVE · REFUSED · OFF
            $t->string('pair_code', 16)->nullable()->unique(); $t->char('pair_hash', 64)->nullable(); $t->char('token_hash', 64)->nullable()->unique();
            $t->string('user_agent', 255)->nullable(); $t->string('last_ip', 45)->nullable();
            $t->dateTime('created_at'); $t->dateTime('approved_at')->nullable(); $t->dateTime('last_used_at')->nullable(); $t->dateTime('renewed_at')->nullable(); $t->dateTime('expires_at');
            $t->dateTime('off_at')->nullable(); $t->integer('off_by')->nullable(); $t->unsignedInteger('uses')->default(0);
            $t->index(['user_id', 'status']);
        });
        if (! DB::table('sidebar_modules')->where('module_key', 'M_17_0_MY_DEVICES')->exists() && ($sec = DB::table('sidebar_modules')->where('module_key', 'SEC_17')->value('id_module')))
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_17_0_MY_DEVICES', 'module_name' => 'My devices', 'icon' => 'phone', 'url' => '#/devices', 'parent_id' => $sec,
                'sort_order' => 0, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => 'Setup', 'f_new_tab' => 0, 'roles' => null, 'screen_no' => null, 'forms' => null]);
    }

    public function down(): void { Schema::dropIfExists('sys_devices'); DB::table('sidebar_modules')->where('module_key', 'M_17_0_MY_DEVICES')->delete(); }
};
