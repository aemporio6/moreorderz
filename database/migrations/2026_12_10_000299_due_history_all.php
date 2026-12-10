<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 10-12 (ease): a card, an ID, a document, a SIM, an IP account or a subscription whose date passed more than two years ago is an old
 * record, not something to do today – the same rule the contract lines got in 000297. Company filings, certificates and trademarks stay watched for ever.
 * It is a setting (Due dates › What is watched), the Owner changes it per kind; the records themselves are not touched.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('sys_due_sources') || ! Schema::hasColumn('sys_due_sources', 'history_days')) return;
        /* personal dated records only; company filings, product certificates and trademarks stay watched for ever; recurring ones (salary, card bill) move on by themselves */
        $n = DB::table('sys_due_sources')->whereNull('history_days')->whereNull('recur_months')
            ->whereIn('source_table', ['t_account_subscriptions', 't_account_ipburgers', 't_account_credit_cards', 't_account_banks', 't_account_photo_ids', 't_account_doc', 't_account_mobiles', 't_account_employment', 't_src_samples', 't_sale_order_reminders', 't_src_payments'])
            ->update(['history_days' => 730]);
        echo "DONE due_history_all $n\n";
    }

    public function down(): void { }
};
