<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 13.2b (owner 07-12 02:56): the team's feedback from inside the tool – numbered FB-1, FB-2 …, with the page, record and (if wanted) a small picture. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_feedback')) Schema::create('sys_feedback', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->default(0); $t->unsignedBigInteger('user_id')->index();
            $t->string('kind', 12); $t->string('urgency', 8); $t->text('text');
            $t->string('route', 255)->nullable(); $t->string('screen', 190)->nullable(); $t->string('record', 190)->nullable(); $t->string('screen_size', 20)->nullable();
            $t->string('picture', 190)->nullable(); $t->string('status', 10)->default('NEW')->index();
            $t->text('dev_note')->nullable(); $t->string('commit_ref', 40)->nullable(); $t->unsignedBigInteger('done_by')->nullable(); $t->dateTime('done_at')->nullable();
            $t->dateTime('confirmed_at')->nullable(); $t->text('reopen_note')->nullable(); $t->timestamps();
        });
        $p = DB::table('sidebar_modules')->where('module_key', 'M_17_26_RISK_MAP')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_17_28_FEEDBACK')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_17_28_FEEDBACK', 'module_name' => 'Feedback (team)', 'icon' => 'chat', 'url' => '#/feedback', 'parent_id' => $p,
                'sort_order' => 28, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => null, 'screen_no' => '17.28', 'forms' => null]);
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_17_28_FEEDBACK')->delete(); Schema::dropIfExists('sys_feedback'); }
};
