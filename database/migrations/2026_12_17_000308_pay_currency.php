<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner 17-12 14:35: the pay currency of a contract is a must when it is paid through team pay; Pakistani rupee and pound shown first, Indian rupee and taka next. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['PKR' => ['Pakistani rupee', 'Rs'], 'GBP' => ['British pound', '£'], 'INR' => ['Indian rupee', '₹'], 'BDT' => ['Bangladeshi taka', '৳']] as $c => [$n, $sym])
            if (! DB::table('cat_currency')->where('currency_code', $c)->exists()) DB::table('cat_currency')->insert(\App\Services\RecordService::fillNotNull('cat_currency', ['currency_code' => $c, 'currency_name' => $n, 'currency_symbol' => $sym, 'f_active' => 1, 'f_system' => 1]));
        DB::table('sys_registry')->where('form_key', 't_account_job_history')->where('field_name', 'fk_id_currency')
            ->update(['label' => 'Pay currency', 'required_if' => 'pay_model', 'help' => 'The money the person is paid in. Pakistani rupee and pound first, then Indian rupee and taka; a must when a pay model is chosen.']);
        \App\Services\Registry::forget();
        echo "DONE pay currency\n";
    }

    public function down(): void {}
};
