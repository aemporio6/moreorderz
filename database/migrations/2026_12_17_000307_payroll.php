<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 17-12 13:28 / 13:56: team pay (payroll) inside the tool, built on what is there (job history, VA statements, loans, payables, bank match).
 * - Contract (job history row): pay model, who bears the shop costs, what happens to a minus month, the most a recovery may take, a fixed amount.
 * - Pay items: one central catalogue (salary, VA share, commission, bonus, overtime, advance, loan instalment, fine, Prime, IPBurger, proxy, admin fee …).
 * - Standing lines (every month by themselves, per shop or per person) and one-off entries (one month).
 * - Pay run per month → one pay slip per person (all his shops) with its lines; approve → lock → payable → bank match.
 */
return new class extends Migration
{
    public const LISTS = [
        'PAY_MODEL' => ['Pay model', ['PROFIT_SHARE' => 'Profit share', 'SALARY' => 'Fixed salary', 'SALARY_SHARE' => 'Salary + profit share', 'COMMISSION' => 'Commission on sales', 'LUMP_SUM' => 'Fixed amount (lump sum)', 'RENT_THEIRS' => 'Rent – costs on the renter', 'RENT_OURS' => 'Rent – costs on us']],
        'PAY_BEARER' => ['Who bears the cost', ['VA' => 'The person (VA)', 'STORE' => 'The store (us)', 'SHARE' => 'Split by the share %']],
        'PAY_LOSS_RULE' => ['A minus month', ['CARRY' => 'Person – recovered from the next months', 'STORE' => 'Store bears it', 'SHARE' => 'Split by the share %']],
        'PAY_ITEM_KIND' => ['Pay item kind', ['EARNING' => 'Earning (paid to the person)', 'DEDUCTION' => 'Deduction (taken from the pay)', 'RECOVERY' => 'Recovery (advance, loan, minus carried)']],
        'PAY_SLIP_STATUS' => ['Pay slip status', ['DRAFT' => 'Draft', 'WAITING' => 'Waits for approval', 'APPROVED' => 'Approved', 'PARTLY_PAID' => 'Partly paid', 'PAID' => 'Paid', 'HELD' => 'Held', 'DISPUTED' => 'Disputed', 'REPLACED' => 'Replaced']],
    ];

    /** code, name, kind, shop cost (bearer applies), default amount, currency (SHOP = the shop's money), every month */
    public const ITEMS = [
        ['VA_SHARE', 'VA profit share', 'EARNING', 0, null, 'SHOP', 0], ['SALARY', 'Salary', 'EARNING', 0, null, null, 0], ['COMMISSION', 'Commission', 'EARNING', 0, null, 'SHOP', 0],
        ['BONUS', 'Bonus', 'EARNING', 0, null, null, 0], ['OVERTIME', 'Overtime', 'EARNING', 0, null, null, 0], ['ALLOWANCE', 'Allowance', 'EARNING', 0, null, null, 0], ['ADJUSTMENT_PLUS', 'Adjustment (plus)', 'EARNING', 0, null, null, 0],
        ['AMAZON_PRIME', 'Amazon Prime', 'DEDUCTION', 1, 4.5, 'SHOP', 1], ['IPBURGER', 'IPBurger', 'DEDUCTION', 1, 6, 'SHOP', 1], ['ADMIN_FEE', 'Administration fee', 'DEDUCTION', 1, 10, 'SHOP', 1], ['PROXY_FEE', 'Proxy fees', 'DEDUCTION', 1, null, 'SHOP', 0],
        ['PKR_EXPENSE', 'Local expense', 'DEDUCTION', 0, null, null, 0], ['FINE', 'Fine', 'DEDUCTION', 0, null, null, 0], ['RENT', 'Rent', 'DEDUCTION', 0, null, null, 0], ['ADJUSTMENT_MINUS', 'Adjustment (minus)', 'DEDUCTION', 0, null, null, 0],
        ['ADVANCE_RECOVERY', 'Advance recovery', 'RECOVERY', 0, null, null, 0], ['LOAN_INSTALMENT', 'Loan instalment', 'RECOVERY', 0, null, null, 0], ['MINUS_RECOVERY', 'Minus carried from earlier months', 'RECOVERY', 0, null, null, 0],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('t_account_job_history', 'pay_model')) Schema::table('t_account_job_history', function (Blueprint $t) {
            $t->string('pay_model', 20)->nullable(); $t->string('cost_bearer', 10)->nullable(); $t->string('loss_rule', 10)->nullable();
            $t->decimal('deduct_cap_pct', 5, 2)->nullable(); $t->decimal('fixed_amount', 14, 2)->nullable(); $t->decimal('payout_rate', 16, 6)->nullable();
        });
        if (! Schema::hasTable('pay_items')) Schema::create('pay_items', function (Blueprint $t) {
            $t->increments('id'); $t->integer('fk_id_ent')->nullable(); $t->string('code', 40); $t->string('name', 120); $t->string('kind', 12)->default('EARNING');
            $t->tinyInteger('f_shop_cost')->default(0); $t->decimal('default_amount', 14, 2)->nullable(); $t->string('default_currency', 8)->nullable(); $t->tinyInteger('f_every_month')->default(0);
            $t->smallInteger('sort_no')->default(100); $t->tinyInteger('f_system')->default(0); $t->tinyInteger('f_active')->default(1); $t->string('note', 255)->nullable(); $t->timestamps();
            $t->unique(['fk_id_ent', 'code']);
        });
        if (! Schema::hasTable('pay_standing')) Schema::create('pay_standing', function (Blueprint $t) {
            $t->increments('id'); $t->integer('fk_id_ent'); $t->unsignedInteger('fk_id_pay_item'); $t->integer('fk_id_account')->nullable(); $t->integer('fk_id_branch')->nullable();
            $t->decimal('amount', 14, 2); $t->string('currency_code', 8)->nullable(); $t->string('bearer', 10)->nullable(); $t->date('month_from')->nullable(); $t->date('month_to')->nullable();
            $t->string('note', 255)->nullable(); $t->tinyInteger('f_active')->default(1); $t->integer('created_by')->nullable(); $t->timestamps();
            $t->index(['fk_id_ent', 'fk_id_branch']); $t->index(['fk_id_ent', 'fk_id_account']);
        });
        if (! Schema::hasTable('pay_entries')) Schema::create('pay_entries', function (Blueprint $t) {
            $t->increments('id'); $t->integer('fk_id_ent'); $t->integer('fk_id_account'); $t->integer('fk_id_branch')->nullable(); $t->unsignedInteger('fk_id_pay_item');
            $t->date('period_month'); $t->decimal('amount', 14, 2); $t->string('currency_code', 8)->nullable(); $t->string('note', 255)->nullable(); $t->tinyInteger('f_active')->default(1);
            $t->integer('created_by')->nullable(); $t->timestamps(); $t->index(['fk_id_ent', 'period_month']);
        });
        if (! Schema::hasTable('pay_runs')) Schema::create('pay_runs', function (Blueprint $t) {
            $t->increments('id'); $t->integer('fk_id_ent'); $t->date('period_month'); $t->string('status', 12)->default('DRAFT'); $t->smallInteger('version_no')->default(1);
            $t->integer('people')->default(0); $t->decimal('net_total', 16, 2)->default(0); $t->string('source', 10)->default('CALC'); $t->string('note', 255)->nullable();
            $t->integer('created_by')->nullable(); $t->integer('approved_by')->nullable(); $t->dateTime('approved_at')->nullable(); $t->timestamps(); $t->index(['fk_id_ent', 'period_month']);
        });
        if (! Schema::hasTable('pay_slips')) Schema::create('pay_slips', function (Blueprint $t) {
            $t->increments('id'); $t->unsignedInteger('fk_id_run'); $t->integer('fk_id_ent'); $t->integer('fk_id_account'); $t->date('period_month'); $t->string('pay_currency', 8)->nullable();
            $t->decimal('earnings', 16, 2)->default(0); $t->decimal('deductions', 16, 2)->default(0); $t->decimal('recoveries', 16, 2)->default(0); $t->decimal('store_bears', 16, 2)->default(0);
            $t->decimal('carry_in', 16, 2)->default(0); $t->decimal('carry_out', 16, 2)->default(0); $t->decimal('net_pay', 16, 2)->default(0); $t->decimal('net_pay_gbp', 16, 2)->nullable(); $t->decimal('paid', 16, 2)->default(0);
            $t->string('status', 12)->default('DRAFT'); $t->string('reason', 255)->nullable(); $t->string('source', 10)->default('CALC'); $t->text('warnings')->nullable(); $t->string('pdf_file', 255)->nullable(); $t->dateTime('sent_at')->nullable(); $t->timestamps();
            $t->index(['fk_id_ent', 'period_month']); $t->index(['fk_id_account', 'period_month']);
        });
        if (! Schema::hasTable('pay_slip_lines')) Schema::create('pay_slip_lines', function (Blueprint $t) {
            $t->increments('id'); $t->unsignedInteger('fk_id_slip'); $t->integer('fk_id_job')->nullable(); $t->integer('fk_id_branch')->nullable(); $t->unsignedInteger('fk_id_pay_item')->nullable(); $t->string('item_code', 40);
            $t->string('label', 160); $t->decimal('amount', 16, 2); $t->decimal('src_amount', 16, 2)->nullable(); $t->string('src_currency', 8)->nullable(); $t->decimal('rate', 16, 6)->nullable(); $t->string('bearer', 10)->nullable();
            $t->string('source_table', 40)->nullable(); $t->integer('source_id')->nullable(); $t->string('note', 255)->nullable(); $t->index('fk_id_slip');
        });
        if (! Schema::hasColumn('fin_loans', 'f_payroll')) Schema::table('fin_loans', fn (Blueprint $t) => $t->tinyInteger('f_payroll')->default(0));

        foreach (self::LISTS as $code => [$title, $vals]) {
            $i = 0; foreach ($vals as $v => $l) { $i += 10; if (! DB::table('sys_field_options')->where('list_code', $code)->where('value', $v)->exists()) DB::table('sys_field_options')->insert(['list_code' => $code, 'value' => $v, 'label' => $l, 'sort' => $i, 'f_active' => 1]); }
            if (! DB::table('sys_field_lists')->where('list_code', $code)->exists()) DB::table('sys_field_lists')->insert(['list_code' => $code, 'title' => $title, 'f_fixed' => 1, 'note' => 'Values drive the pay calculation – changed by the developer only.', 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (self::ITEMS as $n => [$code, $name, $kind, $cost, $amt, $cur, $every])
            if (! DB::table('pay_items')->whereNull('fk_id_ent')->where('code', $code)->exists())
                DB::table('pay_items')->insert(['fk_id_ent' => null, 'code' => $code, 'name' => $name, 'kind' => $kind, 'f_shop_cost' => $cost, 'default_amount' => $amt, 'default_currency' => $cur, 'f_every_month' => $every, 'sort_no' => ($n + 1) * 10, 'f_system' => 1, 'f_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $reg = function (string $form, string $title, string $kind, string $table, array $fields, int $master = 1) {
            if (DB::table('sys_registry')->where('form_key', $form)->exists()) return;
            foreach ($fields as [$sec, $sn, $fn, $field, $label, $type, $src, $req, $quick, $def, $help, $col]) DB::table('sys_registry')->insert(\App\Services\RecordService::fillNotNull('sys_registry', ['form_key' => $form, 'form_title' => $title, 'form_kind' => $kind,
                'section' => $sec, 'section_no' => $sn, 'field_no' => $fn, 'field_name' => $field, 'label' => $label, 'type' => $type, 'source' => $src, 'required' => $req, 'in_quick' => $quick, 'default_rule' => $def, 'visible_to' => 'all', 'readonly' => 0,
                'auto_correct' => $field === 'code' ? 'upper' : null, 'help' => $help, 'table_name' => $table, 'column_name' => $col ?? $field, 'is_master' => $master, 'secret' => 0]));
        };
        $reg('pay_item', 'Pay item', 'library', 'pay_items', [
            ['Item', 1, 1, 'f_active', 'Active', 'check', null, 0, 1, 'const:1', 'Off = no longer offered; old pay slips keep it.', null],
            ['Item', 1, 2, 'code', 'Code', 'text', null, 1, 1, null, 'Short code in capitals, for example INTERNET. Unique.', null],
            ['Item', 1, 3, 'name', 'Name', 'text', null, 1, 1, null, 'What the person sees on the pay slip.', null],
            ['Item', 1, 4, 'kind', 'Kind', 'select', 'list:PAY_ITEM_KIND', 1, 1, 'const:DEDUCTION', 'Earning = paid to the person · Deduction = taken from the pay · Recovery = an advance, loan or minus being paid back.', null],
            ['Item', 1, 5, 'f_shop_cost', 'A cost of the shop', 'check', null, 0, 1, 'const:0', 'Yes = the contract says who bears it (the person, the store, or split by the share %).', null],
            ['Item', 1, 6, 'default_amount', 'Usual amount', 'money', null, 0, 1, null, 'Filled in by itself when the item is added to a shop or a person.', null],
            ['Item', 1, 7, 'default_currency', 'Money', 'text', null, 0, 0, null, 'SHOP = in the money of the shop (e.g. USD); empty = in the pay currency of the person.', null],
            ['Item', 1, 8, 'f_every_month', 'Every month by default', 'check', null, 0, 0, 'const:0', 'Yes = when added to a shop or a person it repeats every month by itself.', null],
            ['Item', 1, 9, 'sort_no', 'Order on the slip', 'number', null, 0, 0, null, 'Smaller numbers first.', null],
            ['Item', 1, 10, 'note', 'Note', 'textarea', null, 0, 0, null, null, null]]);
        $reg('pay_standing', 'Pay line every month', 'module', 'pay_standing', [
            ['Line', 1, 1, 'f_active', 'On', 'check', null, 0, 1, 'const:1', 'Off = stops from now on; the pay slips made before keep it.', null],
            ['Line', 1, 2, 'fk_id_pay_item', 'Pay item', 'select', 'table:pay_items', 1, 1, null, 'Prime, IPBurger, admin fee, allowance … New items: + Add.', null],
            ['Line', 1, 3, 'fk_id_branch', 'Shop', 'select', 'table:t_branches', 0, 1, null, 'For a shop cost choose the shop; it follows the shop when the person changes.', null],
            ['Line', 1, 4, 'fk_id_account', 'Person', 'select', 'table:t_account', 0, 1, null, 'For a person line (allowance, fixed deduction) choose the person.', null],
            ['Line', 1, 5, 'amount', 'Amount', 'money', null, 1, 1, null, 'Per month.', null],
            ['Line', 1, 6, 'currency_code', 'Money', 'text', null, 0, 0, null, 'Empty = as the pay item says (SHOP = the shop\'s money).', null],
            ['Line', 1, 7, 'bearer', 'Who bears it', 'select', 'list:PAY_BEARER', 0, 1, null, 'Empty = as the contract of the shop says.', null],
            ['Line', 1, 8, 'month_from', 'From month', 'date', null, 0, 1, null, 'First month it counts. Empty = always.', null],
            ['Line', 1, 9, 'month_to', 'To month', 'date', null, 0, 0, null, 'Last month it counts. Empty = until switched off.', null],
            ['Line', 1, 10, 'note', 'Note', 'textarea', null, 0, 0, null, null, null]]);
        $reg('pay_entry', 'Pay entry (one month)', 'module', 'pay_entries', [
            ['Entry', 1, 1, 'fk_id_account', 'Person', 'select', 'table:t_account', 1, 1, null, null, null],
            ['Entry', 1, 2, 'fk_id_pay_item', 'Pay item', 'select', 'table:pay_items', 1, 1, null, 'Bonus, overtime, fine, local expense, adjustment …', null],
            ['Entry', 1, 3, 'period_month', 'Month', 'date', null, 1, 1, 'today', 'Any day of the month.', null],
            ['Entry', 1, 4, 'amount', 'Amount', 'money', null, 1, 1, null, 'Always a plus number; the pay item says if it is paid or taken.', null],
            ['Entry', 1, 5, 'fk_id_branch', 'Shop', 'select', 'table:t_branches', 0, 0, null, 'Optional.', null],
            ['Entry', 1, 6, 'currency_code', 'Money', 'text', null, 0, 0, null, 'Empty = the pay currency of the person.', null],
            ['Entry', 1, 7, 'note', 'Why', 'textarea', null, 0, 1, null, 'Shown on the pay slip.', null],
            ['Entry', 1, 8, 'f_active', 'Counts', 'check', null, 0, 0, 'const:1', null, null]]);
        $job = DB::table('sys_registry')->where('form_key', 't_account_job_history')->orderByDesc('field_no')->first();
        if ($job && ! DB::table('sys_registry')->where('form_key', 't_account_job_history')->where('field_name', 'pay_model')->exists())
            foreach ([['pay_model', 'Pay model', 'select', 'list:PAY_MODEL', 'Profit share, fixed salary, salary + share, commission, lump sum, rent …'], ['cost_bearer', 'Shop costs borne by', 'select', 'list:PAY_BEARER', 'Prime, IPBurger, proxy, admin fee: the person, the store, or split by the share %.'],
                ['loss_rule', 'A minus month', 'select', 'list:PAY_LOSS_RULE', 'When the costs are more than the share: carried to the next months, borne by the store, or split.'], ['deduct_cap_pct', 'Most a recovery may take (% of the pay)', 'number', null, 'Advance, loan and minus recoveries together never take more than this % of the month\'s pay. Empty = the company setting.'],
                ['fixed_amount', 'Fixed amount / rent', 'money', null, 'For lump sum or rent: the amount per month.'], ['payout_rate', 'Pay rate (1 of the shop\'s money = ? in the pay currency)', 'number', null, 'E.g. 235: one dollar of share = 235 rupees. Empty = the FX rate of the month.']] as $i => [$f, $l, $ty, $src, $h])
                DB::table('sys_registry')->insert(array_merge((array) $job, ['id' => null, 'field_no' => (int) $job->field_no + $i + 1, 'field_name' => $f, 'label' => $l, 'type' => $ty, 'source' => $src, 'required' => 0, 'in_quick' => in_array($f, ['pay_model', 'cost_bearer', 'loss_rule'], true) ? 1 : 0, 'help' => $h, 'column_name' => $f,
                    'default_rule' => null, 'cascades_from' => null, 'add_form' => null, 'options_full' => null, 'step' => $f === 'deduct_cap_pct' ? '1' : null, 'min' => in_array($ty, ['number', 'money'], true) ? '0' : null, 'max' => $f === 'deduct_cap_pct' ? '100' : null, 'visible_to' => 'OWNER_HR']));

        if (Schema::hasTable('sidebar_modules') && ! DB::table('sidebar_modules')->where('module_key', 'M_9_PAYROLL')->exists() && ($tpl = DB::table('sidebar_modules')->where('module_key', 'M_9_11_LOANS')->first())) {
            $row = (array) $tpl; unset($row['id_module']);
            DB::table('sidebar_modules')->insert(array_merge($row, ['module_key' => 'M_9_PAYROLL', 'module_name' => 'Team pay', 'url' => '#/payroll', 'sort_order' => 10, 'screen_no' => '9.20', 'roles' => 'FINANCE, OWNER', 'forms' => 'pay_entry(C) pay_standing(C) pay_item(C)', 'created_at' => now(), 'updated_at' => now()]));
        }
        if (! DB::table('sys_settings')->where('setting_key', 'PAY_DEDUCT_CAP_PCT')->exists() && Schema::hasTable('sys_settings'))
            DB::table('sys_settings')->insert(\App\Services\RecordService::fillNotNull('sys_settings', ['setting_key' => 'PAY_DEDUCT_CAP_PCT', 'setting_value' => '30']));
        if (Schema::hasTable('sys_event_types') && ! DB::table('sys_event_types')->where('event_code', 'PAY_RUN_APPROVED')->exists()) DB::table('sys_event_types')->insert(['event_code' => 'PAY_RUN_APPROVED', 'area' => 'Money', 'description' => 'Team pay of a month approved', 'f_active' => 1]);
        \App\Services\Registry::forget(); if (class_exists(\App\Services\Rights::class)) \App\Services\Rights::flush();
        echo "DONE payroll\n";
    }

    public function down(): void
    {
        foreach (['pay_slip_lines', 'pay_slips', 'pay_runs', 'pay_entries', 'pay_standing', 'pay_items'] as $t) Schema::dropIfExists($t);
        DB::table('sys_registry')->whereIn('form_key', ['pay_item', 'pay_standing', 'pay_entry'])->delete();
        DB::table('sys_registry')->where('form_key', 't_account_job_history')->whereIn('field_name', ['pay_model', 'cost_bearer', 'loss_rule', 'deduct_cap_pct', 'fixed_amount', 'payout_rate'])->delete();
        DB::table('sidebar_modules')->where('module_key', 'M_9_PAYROLL')->delete();
    }
};
