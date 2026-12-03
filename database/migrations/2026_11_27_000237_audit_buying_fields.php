<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Deep audit 04-12, Buy & Receive: (1) the "Company" box of a record that is kept per workspace offered the legal companies – it now offers the workspace(s);
 *  (2) "Approved by" / "Uploaded by" showed a bare number – they are the login that did it; (3) two boxes that were free text though a central list exists; (4) login boxes. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sys_registry')->whereIn('column_name', ['fk_id_ent', 'fk_id_enterprise'])->where('source', 'table:cat_company_house')->update(['source' => 'table:t_enterprise', 'add_form' => null]);
        DB::table('sys_registry')->where('column_name', 'approved_by')->where('table_name', 'like', 't\_src\_%')->where(fn ($w) => $w->whereNull('source')->orWhere('source', '')->orWhere('source', 'party:OWNER,PARTNER'))
            ->update(['type' => 'select', 'source' => 'table:t_users', 'add_form' => null, 'help' => 'Who approved it – filled by itself when it is approved.']);
        DB::table('sys_registry')->where('form_key', 't_src_documents')->where('column_name', 'uploaded_by')->update(['type' => 'select', 'source' => 'table:t_users', 'help' => 'Who put the file in.']);
        DB::table('sys_registry')->where('form_key', 't_src_landed_cost')->where('field_name', 'freight_method')->where('type', 'text')->update(['type' => 'select', 'source' => 'list:SPLIT_METHOD']);
        DB::table('sys_registry')->where('form_key', 't_account')->where('field_name', 'emergency_relation')->where('type', 'text')->update(['type' => 'select', 'source' => 'list:EMERGENCY_RELATION']);
        // (4) boxes that hold a LOGIN (received by, counted by, picker, task owner…) offered the people list – another set of numbers. They now offer the logins.
        DB::table('sys_registry')->where('source', 'like', 'table:t\_account?login=1%')->where(fn ($w) => $w->whereNull('column_name')->orWhere('column_name', 'not like', 'fk\_id\_account\_%'))->where(fn ($w) => $w->whereRaw("COALESCE(column_name, field_name) REGEXP '(user_id$|_by$|^assigned_to$|^fk_id_t_users$)'")
            ->orWhere(fn ($x) => $x->where('form_key', 'src_research')->where('column_name', 'fk_id_owner')))->update(['source' => 'table:t_users', 'add_form' => null]);
        // (5) the supplier form had three bank boxes that could never be typed in (a supplier's bank account is its own record, with the phone check) – taken off the form; the supplier's page shows the accounts and "＋ Bank account".
        DB::table('sys_registry')->where('form_key', 'supplier')->where('table_name', 't_account_banks')->delete();
        // (6) codes that were marked as money showed "NaN"
        foreach ([['t_src_landed_cost', 'lc_code'], ['t_src_freight_costs', 'freight_code'], ['bank_statement_profile', 'amount_column']] as [$fk, $fn]) DB::table('sys_registry')->where('form_key', $fk)->where('field_name', $fn)->where('type', 'money')->update(['type' => 'text']);
    }

    public function down(): void {}
};
