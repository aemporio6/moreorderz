<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Deep audit 04-12, Money: the "Company" box of the 12 finance forms (bank account, loan, budget, withdrawal, capital call…) is the workspace of the record,
 *  but offered the legal companies with nothing chosen – a bank account saved that way would have left the workspace. Now the workspace, already chosen. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sys_registry')->where('column_name', 'company_id')->where('table_name', 'like', 'fin\_%')->where('source', 'table:cat_company_house')
            ->update(['source' => 'table:t_enterprise', 'add_form' => null, 'default_rule' => DB::raw("COALESCE(NULLIF(default_rule, ''), 'session.company')")]);
    }

    public function down(): void {}
};
