<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 17-12 21:22: when the team pay becomes a cost in the books is a choice – at approval (recommended) or at payment (as it ran before). Both stay. */
return new class extends Migration
{
    public function up(): void
    {
        $i = 0; foreach (['APPROVAL' => 'When the month is approved (recommended) – the cost sits in the month it was earned', 'PAYMENT' => 'When the bank pays it – as it ran before'] as $v => $l) { $i += 10;
            if (! DB::table('sys_field_options')->where('list_code', 'PAY_EXPENSE_AT')->where('value', $v)->exists()) DB::table('sys_field_options')->insert(['list_code' => 'PAY_EXPENSE_AT', 'value' => $v, 'label' => $l, 'sort' => $i, 'f_active' => 1]); }
        if (Schema::hasTable('sys_settings') && ! DB::table('sys_settings')->where('setting_key', 'PAY_EXPENSE_AT')->exists())
            DB::table('sys_settings')->insert(\App\Services\RecordService::fillNotNull('sys_settings', ['setting_key' => 'PAY_EXPENSE_AT', 'setting_value' => 'APPROVAL']));
        if (! Schema::hasColumn('pay_runs', 'journal_id')) Schema::table('pay_runs', function (Blueprint $t) { $t->unsignedInteger('journal_id')->nullable(); });
        echo "DONE pay expense at\n";
    }

    public function down(): void {}
};
