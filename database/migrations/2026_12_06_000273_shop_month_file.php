<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 12 (owner 06-12 22:26 / 22:29 / 22:31): the shop month file – documents of the month, fixed rent / handling of a shop, the watch checks and their history. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t_branches', function (Blueprint $t) {
            if (! Schema::hasColumn('t_branches', 'monthly_rent')) $t->decimal('monthly_rent', 12, 2)->nullable();
            if (! Schema::hasColumn('t_branches', 'handling_per_order')) $t->decimal('handling_per_order', 10, 2)->nullable();
            if (! Schema::hasColumn('t_branches', 'handling_monthly')) $t->decimal('handling_monthly', 12, 2)->nullable();
        });
        if (! Schema::hasTable('shop_month_docs')) Schema::create('shop_month_docs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->default(0); $t->unsignedBigInteger('fk_id_branch')->index(); $t->char('period', 7)->index(); $t->string('kind', 30);
            $t->string('file', 255); $t->string('file_name', 190)->nullable(); $t->unsignedInteger('bytes')->default(0); $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('uploaded_by')->nullable(); $t->dateTime('created_at'); $t->tinyInteger('f_active')->default(1);
        });
        if (! Schema::hasTable('shop_month_runs')) Schema::create('shop_month_runs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->default(0); $t->unsignedBigInteger('fk_id_branch'); $t->char('period', 7);
            $t->decimal('sales', 14, 2)->default(0); $t->decimal('profit', 14, 2)->default(0); $t->decimal('left_for_company', 14, 2)->default(0);
            $t->unsignedSmallInteger('docs_missing')->default(0); $t->unsignedSmallInteger('red')->default(0); $t->decimal('at_risk', 14, 2)->default(0);
            $t->text('summary')->nullable(); $t->dateTime('checked_at'); $t->unique(['fk_id_branch', 'period']);
        });
        foreach ([['SHOP_RENT', 'Shop / account rent', 'FIXED', 255], ['HANDLING', 'Handling (shop work, per order or monthly)', 'VARIABLE', 256]] as [$c, $n, $r, $s])
            if (! DB::table('fin_categories')->where('code', $c)->exists()) DB::table('fin_categories')->insert(['code' => $c, 'name' => $n, 'direction' => 'OUT', 'profit_role' => $r, 'f_vat_card' => 0, 'f_system' => 0, 'sort_no' => $s, 'f_active' => 1]);
        if (! DB::table('sys_rules')->where('rule_code', 'SHOP_WATCH')->exists())
            DB::table('sys_rules')->insert(['rule_code' => 'SHOP_WATCH', 'name' => 'Shop month: money or stock leaking', 'module' => 'Audit', 'level' => 'URGENT', 'assign_to' => 'role:OWNER', 'due_days' => 2,
                'handler' => 'ShopMonth::watch', 'f_active' => 1, 'priority' => 'HIGH', 'category_id' => 2, 'owner_rule' => 'Owner', 'dedupe_key' => 'SHOP_WATCH:<shop>:<YYYY-MM>', 'auto_close' => 'no red watch check left', 'fix_link' => 'Shop month file']);
        $p = DB::table('sidebar_modules')->where('module_key', 'M_10_2_MONTH_CLOSE_SHOP_MONTH_')->value('parent_id');
        if ($p && ! DB::table('sidebar_modules')->where('module_key', 'M_10_2B_SHOP_MONTH_FILE')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_10_2B_SHOP_MONTH_FILE', 'module_name' => 'Shop month file', 'icon' => 'audit', 'url' => '#/shop-month', 'parent_id' => $p,
                'sort_order' => 2, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => 'OWNER, FINANCE, MANAGER', 'screen_no' => '10.2b', 'forms' => null]);
    }

    public function down(): void
    {
        DB::table('sidebar_modules')->where('module_key', 'M_10_2B_SHOP_MONTH_FILE')->delete();
        DB::table('sys_rules')->where('rule_code', 'SHOP_WATCH')->delete();
        Schema::dropIfExists('shop_month_runs'); Schema::dropIfExists('shop_month_docs');
    }
};
