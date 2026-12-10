<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 10-12 07:15: the usual supplier payment terms are all in the central list (30/50/20 was missing), each with its own split. More can be added with + Add. */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('cat_payment_terms')) return;
        $T = [
            ['30/50/20 TT', '30% deposit, 50% before shipment, 20% on arrival', [[30, 'Deposit', 'ON_PO_CONFIRM', 0], [50, 'Before shipment', 'BEFORE_SHIPMENT', 0], [20, 'On arrival', 'ON_ARRIVAL', 0]]],
            ['30/70 TT', '30% deposit, 70% before shipment', [[30, 'Deposit', 'ON_PO_CONFIRM', 0], [70, 'Balance before shipment', 'BEFORE_SHIPMENT', 0]]],
            ['50/50 TT', '50% deposit, 50% before shipment', [[50, 'Deposit', 'ON_PO_CONFIRM', 0], [50, 'Balance before shipment', 'BEFORE_SHIPMENT', 0]]],
            ['20/80 TT', '20% deposit, 80% before shipment', [[20, 'Deposit', 'ON_PO_CONFIRM', 0], [80, 'Balance before shipment', 'BEFORE_SHIPMENT', 0]]],
            ['40/60 TT', '40% deposit, 60% before shipment', [[40, 'Deposit', 'ON_PO_CONFIRM', 0], [60, 'Balance before shipment', 'BEFORE_SHIPMENT', 0]]],
            ['30/40/30 TT', '30% deposit, 40% before shipment, 30% on arrival', [[30, 'Deposit', 'ON_PO_CONFIRM', 0], [40, 'Before shipment', 'BEFORE_SHIPMENT', 0], [30, 'On arrival', 'ON_ARRIVAL', 0]]],
            ['30% TT, 70% against B/L', '30% deposit, 70% against the bill of lading copy', [[30, 'Deposit', 'ON_PO_CONFIRM', 0], [70, 'Against B/L copy', 'ON_BL_DATE', 0]]],
            ['100% TT', '100% with the order', [[100, 'Full payment', 'ON_PO_CONFIRM', 0]]],
            ['100% before shipment', '100% before the goods leave', [[100, 'Before shipment', 'BEFORE_SHIPMENT', 0]]],
            ['100% on arrival', '100% when the goods arrive', [[100, 'On arrival', 'ON_ARRIVAL', 0]]],
            ['LC at sight', 'Letter of credit, paid at sight', [[100, 'LC at sight', 'ON_BL_DATE', 0]]],
            ['OA 30', 'Open account, 30 days after invoice', [[100, 'Open account', 'DAYS_AFTER_INVOICE', 30]]],
            ['OA 60', 'Open account, 60 days after invoice', [[100, 'Open account', 'DAYS_AFTER_INVOICE', 60]]],
            ['OA 90', 'Open account, 90 days after invoice', [[100, 'Open account', 'DAYS_AFTER_INVOICE', 90]]],
            ['D/P', 'Documents against payment', [[100, 'Documents against payment', 'ON_BL_DATE', 0]]],
        ];
        $n = 0;
        foreach ($T as [$short, $descr, $lines]) {
            $id = DB::table('cat_payment_terms')->whereRaw('LOWER(REPLACE(term_short, " ", "")) = ?', [strtolower(str_replace(' ', '', $short))])->value('id');
            if (! $id) { $id = DB::table('cat_payment_terms')->insertGetId(['fk_id_ent' => null, 'term_short' => $short, 'term_descr' => $descr, 'f_active' => 1, 'f_system' => 0]); $n++; }
            if (Schema::hasTable('cat_payment_term_lines') && ! DB::table('cat_payment_term_lines')->where('fk_id_payment_term', $id)->exists())
                foreach ($lines as $i => [$pct, $ms, $rule, $days]) DB::table('cat_payment_term_lines')->insert(['fk_id_payment_term' => $id, 'term_no' => $i + 1, 'milestone' => $ms, 'pct' => $pct, 'due_rule' => $rule, 'due_days' => $days, 'f_system' => 0]);
        }
        echo "DONE payment_terms $n\n";
    }

    public function down(): void {}
};
