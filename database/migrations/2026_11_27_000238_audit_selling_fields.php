<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Deep audit 04-12, Products & Selling: three more boxes that hold a login offered the people list (case owner, refund decided by, VA statement approved by). */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([['va_statement', 'approved_by'], ['sale_refund_proposal', 'decided_by'], ['customer_case', 'fk_id_t_users']] as [$f, $c])
            DB::table('sys_registry')->where('form_key', $f)->where('column_name', $c)->whereIn('source', ['table:t_account', 'party:VA'])->update(['source' => 'table:t_users', 'add_form' => null]);
        DB::table('sys_registry')->where('form_key', 'product')->where('field_name', 'stock')->where('default_rule', 'calc:stock_from_ledger')->update(['label' => 'Stock now (from the ledger)', 'required' => 0]);      // it read "Opening Stock *" but is a figure worked out from the ledger
        // a sale line asked for the refund's loss nature, amount and reason on every sale ("Finish this record…") – only a refunded line needs them
        DB::table('sys_registry')->where('form_key', 'sale_line')->whereIn('field_name', ['refund_loss_nature', 'refund_loss_amount', 'refund_reason'])->update(['required' => 0, 'required_if' => 'refunded_at!=']);
        DB::table('sys_registry')->where('column_name', 'refunded_by')->where('source', 'table:t_account')->update(['source' => 'table:t_users', 'add_form' => null]);
    }

    public function down(): void {}
};
