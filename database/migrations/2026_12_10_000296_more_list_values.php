<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 10-12 07:30 – dropdowns full from the back end, less typing. The audit's thin lists that only DESCRIBE something get their usual values
 * (the lists that switch the program's own rules stay as they are – a value the program does not know would change what it does).
 * The Sourcing dashboard's "Supplier" box reads the real supplier list instead of a one-line list.
 */
return new class extends Migration {
    public const LISTS = [
        'VIA' => ['EMAIL' => 'E-mail', 'PHONE' => 'Phone call', 'IN_PERSON' => 'In person', 'WECHAT' => 'WeChat'],
        'RECHARGE_CONTRACT' => ['S' => 'SIM only', 'B' => 'Business plan', 'E' => 'eSIM'],
        'MARKET_PLACE_TYPE' => ['Both' => 'Buyer and seller'],
        'PAID_VIA' => ['HISTORICAL' => 'Old entry (MY TOOL – no bank journal)'],
    ];
    public const REFS = [
        'REMINDER_TYPE' => ['Late dispatch', 'Not received', 'Return request', 'Refund request', 'Damaged item', 'Wrong item sent', 'Missing part', 'Cancellation request', 'Address problem', 'Feedback / review', 'A-to-Z / claim', 'Question before buying'],
        'FCL_LCL' => ['Air consolidation', 'Courier / express', 'Rail groupage', 'Road groupage'],
    ];

    public function up(): void
    {
        $n = 0;
        foreach (self::LISTS as $code => $values) {
            if (! DB::table('sys_field_options')->where('list_code', $code)->exists()) continue;
            $sort = (int) DB::table('sys_field_options')->where('list_code', $code)->max('sort');
            foreach ($values as $v => $label) if (! DB::table('sys_field_options')->where('list_code', $code)->where(fn ($w) => $w->where('value', $v)->orWhereRaw('LOWER(label) = ?', [mb_strtolower($label)]))->exists()) {
                DB::table('sys_field_options')->insert(['list_code' => $code, 'value' => $v, 'label' => $label, 'sort' => $sort += 10, 'f_active' => 1]); $n++; }
        }
        if (Schema::hasTable('cat_references') && Schema::hasTable('reference_items')) foreach (self::REFS as $code => $values)
            foreach (DB::table('cat_references')->where('ref_code', $code)->get(['id', 'fk_id_ent']) as $ref) {
                $have = DB::table('reference_items')->where('fk_reference_id', $ref->id)->pluck('reference_name')->map(fn ($v) => mb_strtolower(trim((string) $v)))->all();
                $sort = (int) DB::table('reference_items')->where('fk_reference_id', $ref->id)->max('sort_no');
                foreach ($values as $v) if (! in_array(mb_strtolower($v), $have, true)) {
                    DB::table('reference_items')->insert(array_filter(['fk_reference_id' => $ref->id, 'reference_name' => $v, 'fk_id_ent' => $ref->fk_id_ent, 'sort_no' => $sort += 10, 'f_active' => 1, 'created_at' => now(), 'updated_at' => now()], fn ($x, $k) => Schema::hasColumn('reference_items', $k), ARRAY_FILTER_USE_BOTH)); $n++; }
            }
        if (Schema::hasTable('sys_registry')) $n += DB::table('sys_registry')->where('source', 'list:SUPPLIER')->update(['source' => 'table:t_src_suppliers']);
        try { \App\Services\RefCodes::fill(); } catch (\Throwable $e) {}
        echo "DONE more_list_values ($n)\n";
    }

    public function down(): void {}
};
