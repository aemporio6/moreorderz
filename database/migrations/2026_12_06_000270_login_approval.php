<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 06-12 19:42: every login except the Owner's needs his approval once (WhatsApp / e-mail / bell); a request lives 48 hours; he can stop a login. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t_users', function (Blueprint $t) {
            if (! Schema::hasColumn('t_users', 'access_approved_at')) $t->dateTime('access_approved_at')->nullable();
            if (! Schema::hasColumn('t_users', 'access_approved_by')) $t->unsignedBigInteger('access_approved_by')->nullable();
            if (! Schema::hasColumn('t_users', 'access_stopped_at')) $t->dateTime('access_stopped_at')->nullable();
        });
        if (! Schema::hasTable('sys_login_requests')) Schema::create('sys_login_requests', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->default(0); $t->unsignedBigInteger('user_id')->index();
            $t->string('code', 6); $t->string('token_hash', 64)->nullable();
            $t->string('status', 12)->default('PENDING')->index();      // PENDING APPROVED REFUSED EXPIRED
            $t->string('ip', 64)->nullable(); $t->string('device', 120)->nullable(); $t->string('user_agent', 255)->nullable(); $t->string('session_hash', 64)->nullable();
            $t->text('risk_json')->nullable(); $t->unsignedInteger('tries')->default(1);
            $t->dateTime('created_at')->nullable(); $t->dateTime('expires_at')->nullable(); $t->dateTime('reminded_at')->nullable();
            $t->dateTime('decided_at')->nullable(); $t->unsignedBigInteger('decided_by')->nullable(); $t->string('decided_via', 12)->nullable();
        });
        $p = DB::table('sidebar_modules')->where('module_key', 'M_17_20_SYSTEM_HEALTH_JOBS')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_17_25_LOGIN_APPROVALS')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_17_25_LOGIN_APPROVALS', 'module_name' => 'Login approvals', 'icon' => 'shield', 'url' => '#/login-approvals', 'parent_id' => $p,
                'sort_order' => 25, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => 'OWNER', 'screen_no' => '17.25', 'forms' => null]);
    }

    public function down(): void
    {
        DB::table('sidebar_modules')->where('module_key', 'M_17_25_LOGIN_APPROVALS')->delete();
        Schema::dropIfExists('sys_login_requests');
        Schema::table('t_users', fn (Blueprint $t) => $t->dropColumn(['access_approved_at', 'access_approved_by', 'access_stopped_at']));
    }
};
