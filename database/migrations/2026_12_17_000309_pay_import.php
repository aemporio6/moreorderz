<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 17-12: the old salary workbook kept in the tool exactly – every row, every cell – and matched to shops and people. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pay_import_rows')) Schema::create('pay_import_rows', function (Blueprint $t) {
            $t->increments('id'); $t->integer('fk_id_ent'); $t->string('file_name', 160); $t->string('file_hash', 64); $t->string('sheet', 40); $t->date('period_month'); $t->tinyInteger('f_copy')->default(0); $t->integer('row_no');
            $t->string('raw_name', 160); $t->string('marketplace_word', 20)->nullable(); $t->string('va_name', 80)->nullable(); $t->string('holder_name', 80)->nullable(); $t->string('shop_no', 12)->nullable(); $t->string('shop_name', 120)->nullable();
            $t->integer('fk_id_branch')->nullable(); $t->integer('fk_id_account')->nullable();
            foreach (['profit', 'va_pct', 'owner_pct', 'rate', 'prime', 'ipburger', 'admin_fee', 'proxy_fee', 'seller_fee', 'proxy_orders', 'other_deductible', 'va_share', 'owner_share', 'net_pay', 'va_total', 'owner_total', 'overtime', 'pkr_expense', 'final'] as $c) $t->decimal($c, 18, 6)->nullable();
            $t->longText('raw'); $t->integer('created_by')->nullable(); $t->dateTime('created_at')->nullable();
            $t->index(['fk_id_ent', 'period_month']); $t->index(['fk_id_ent', 'raw_name']); $t->index('file_hash');
        });
        foreach ([['PAY_APPROVE', 'Team pay of a month waits for approval', 'role:OWNER', 'run approved or worked out again', '#/payroll'], ['PAY_TO_PAY', 'Team pay approved – to pay', 'role:FINANCE', 'every slip of the month paid (bank line matched)', '#/payroll'],
            ['PAY_SETUP', 'Team pay contracts with something missing', 'role:OWNER', 'every running contract complete', '#/payroll?tab=contracts']] as [$c, $n, $to, $close, $link])
            if (Schema::hasTable('sys_rules') && ! \Illuminate\Support\Facades\DB::table('sys_rules')->where('rule_code', $c)->exists())
                \Illuminate\Support\Facades\DB::table('sys_rules')->insert(\App\Services\RecordService::fillNotNull('sys_rules', ['rule_code' => $c, 'name' => $n, 'module' => 'Finance', 'level' => 'NORMAL', 'assign_to' => $to, 'due_days' => 2, 'f_active' => 1, 'priority' => 'HIGH', 'dedupe_key' => $c . ':<month>', 'auto_close' => $close, 'fix_link' => $link, 'pile_cap' => 0]));
        $last = \Illuminate\Support\Facades\DB::table('sys_registry')->where('form_key', 'fin_loan')->where('field_name', 'is_active')->first();
        if ($last && ! \Illuminate\Support\Facades\DB::table('sys_registry')->where('form_key', 'fin_loan')->where('field_name', 'f_payroll')->exists())
            foreach ([['instalment', 'Instalment per month', 'money', null, 'For an advance or loan to a team member: taken from his pay every month (never more than the recovery cap of his contract).'], ['f_payroll', 'Taken from team pay', 'check', 'const:0', "Yes = the instalment comes off the person's monthly pay slip by itself; the balance goes down when the month is approved."]] as $i => [$f, $l, $ty, $def, $h])
                \Illuminate\Support\Facades\DB::table('sys_registry')->insert(array_merge((array) $last, ['id' => null, 'field_no' => (int) $last->field_no + $i + 1, 'field_name' => $f, 'label' => $l, 'type' => $ty, 'help' => $h, 'column_name' => $f, 'in_quick' => 1, 'default_rule' => $def, 'min' => $ty === 'money' ? '0' : null]));
        \App\Services\Registry::forget();
        echo "DONE pay import\n";
    }

    public function down(): void { Schema::dropIfExists('pay_import_rows'); }
};
