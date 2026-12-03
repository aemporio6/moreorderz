<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 03-12 19:23: every bank account can be left as it is, or attached to brands, companies and people – several at once. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('t_account_bank_links')) Schema::create('t_account_bank_links', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_bank'); $t->string('kind', 10); $t->unsignedBigInteger('ref_id'); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamp('created_at')->nullable();
            $t->unique(['fk_id_bank', 'kind', 'ref_id'], 'uq_bank_link'); $t->index(['kind', 'ref_id'], 'ix_bank_link_ref');
        });
        if (! Schema::hasColumn('t_account_banks', 'f_left_as_is')) Schema::table('t_account_banks', fn (Blueprint $t) => $t->boolean('f_left_as_is')->default(0));
        if (Schema::hasTable('sys_learned_choices') && ! Schema::hasColumn('sys_learned_choices', 'f_off')) Schema::table('sys_learned_choices', fn (Blueprint $t) => $t->boolean('f_off')->default(0));
        $tpl = DB::table('sidebar_modules')->where('module_key', 'M_LOGOS')->first();      // Setup › What the system has learned
        if ($tpl && ! DB::table('sidebar_modules')->where('module_key', 'M_LEARNED')->exists()) { $row = (array) $tpl; unset($row['id'], $row['id_module']);
            DB::table('sidebar_modules')->insert(array_merge($row, ['module_key' => 'M_LEARNED', 'module_name' => 'What the system has learned', 'url' => '#/learned', 'sort_order' => (int) ($row['sort_order'] ?? 0) + 1, 'created_at' => now()])); }
        // what was already chosen (the one company) becomes the first attachment
        foreach (DB::table('t_account_banks')->where('fk_id_company_house', '>', 0)->get(['id', 'fk_id_company_house']) as $b)
            DB::table('t_account_bank_links')->insertOrIgnore(['fk_id_bank' => $b->id, 'kind' => 'COMPANY', 'ref_id' => $b->fk_id_company_house, 'created_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('t_account_bank_links'); DB::table('sidebar_modules')->where('module_key', 'M_LEARNED')->delete();
        if (Schema::hasColumn('sys_learned_choices', 'f_off')) Schema::table('sys_learned_choices', fn (Blueprint $t) => $t->dropColumn('f_off'));
        if (Schema::hasColumn('t_account_banks', 'f_left_as_is')) Schema::table('t_account_banks', fn (Blueprint $t) => $t->dropColumn('f_left_as_is'));
    }
};
