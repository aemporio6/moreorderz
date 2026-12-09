<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 10-12 02:34 ("har dropdown full-fledged, koi scenario na bache") – the dropdown audit (mo:dropdown-audit) found status lists with
 * 1 – 2 values while the work really passes through more steps. Here every such list gets its whole standard set; only missing values are
 * added (nothing removed or renamed). The names match what the program checks (Draft, Confirmed, Received, Closed, Cancelled …).
 * Lists that switch the program's own rules (two-way choices) are left as they are.
 */
return new class extends Migration {
    public const REFS = [
        'PO_STATUS' => ['Draft', 'Sent to supplier', 'Confirmed', 'In production', 'Ready to ship', 'Shipped', 'Partly received', 'Received', 'Completed', 'Closed', 'Cancelled'],
        'PAYMENT_STATUS' => ['Pending', 'Approved', 'Scheduled', 'Partly paid', 'Paid', 'Failed', 'Refunded', 'Cancelled'],
        'PRODUCTION_STATUS' => ['Not started', 'In production', 'On hold', 'Delayed', 'Completed', 'Cancelled'],
        'QC_RESULT' => ['Passed', 'Passed with minor issues', 'Re-inspection needed', 'Failed', 'Waived'],
        'RFQ_STATUS' => ['Draft', 'Sent', 'Quoted', 'Accepted', 'Rejected', 'Expired'],
        'SAMPLE_STATUS' => ['Requested', 'Sent', 'Received', 'Revision needed', 'Approved', 'Rejected'],
        'CUSTOMS_STATUS' => ['Not started', 'Documents sent', 'Under inspection', 'Held', 'Duty paid', 'Cleared'],
        'TRANSFER_STATUS' => ['Planned', 'In transit', 'Partly received', 'Received', 'Cancelled'],
        'RECEIVING_QC_STATUS' => ['Not checked', 'Accepted', 'Accepted with damage', 'Partly accepted', 'Rejected'],
        'POSTING_STATUS' => ['Pending Approval', 'Posted', 'Reversed'],
        'ALLOCATION_STATUS' => ['Planned', 'Allocated', 'Completed', 'Cancelled'],
        'INVESTMENT_STATUS' => ['Promised', 'Received', 'Returned', 'Cancelled'],
    ];
    public const LISTS = [
        'BANK_CARD_TYPE' => ['Debit' => 'Debit', 'Credit' => 'Credit', 'Prepaid' => 'Prepaid', 'Business' => 'Business / corporate', 'Virtual' => 'Virtual'],
        'ADDRESS_TYPE' => ['W' => 'Warehouse', 'R' => 'Registered office', 'B' => 'Billing', 'S' => 'Shipping / delivery', 'T' => 'Returns'],
    ];

    public function up(): void
    {
        $n = 0;
        if (Schema::hasTable('cat_references') && Schema::hasTable('reference_items')) foreach (self::REFS as $code => $values) {
            foreach (DB::table('cat_references')->where('ref_code', $code)->get(['id', 'fk_id_ent']) as $ref) {
                $have = DB::table('reference_items')->where('fk_reference_id', $ref->id)->pluck('reference_name')->map(fn ($v) => mb_strtolower(trim((string) $v)))->all();
                $sort = (int) DB::table('reference_items')->where('fk_reference_id', $ref->id)->max('sort_no');
                foreach ($values as $v) if (! in_array(mb_strtolower($v), $have, true)) {
                    DB::table('reference_items')->insert(array_filter(['fk_reference_id' => $ref->id, 'reference_name' => $v, 'fk_id_ent' => $ref->fk_id_ent, 'sort_no' => $sort += 10, 'f_active' => 1, 'created_at' => now(), 'updated_at' => now()], fn ($x) => $x !== null)); $n++;
                }
            }
        }
        foreach (self::LISTS as $code => $values) {
            if (! DB::table('sys_field_options')->where('list_code', $code)->exists()) continue;      // only lists this database already uses
            $sort = (int) DB::table('sys_field_options')->where('list_code', $code)->max('sort');
            foreach ($values as $v => $label) if (! DB::table('sys_field_options')->where('list_code', $code)->where(fn ($w) => $w->where('value', $v)->orWhereRaw('LOWER(label) = ?', [mb_strtolower($label)]))->exists()) {
                DB::table('sys_field_options')->insert(['list_code' => $code, 'value' => $v, 'label' => $label, 'sort' => $sort += 10, 'f_active' => 1]); $n++;
            }
        }
        try { \App\Services\RefCodes::fill(); } catch (\Throwable $e) {}      // every new value gets its system code
        echo "DONE fuller_lists ($n values)\n";
    }

    public function down(): void {}
};
