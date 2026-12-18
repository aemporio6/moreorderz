<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 18-12: eBay's US-style orders report names the delivery columns "Ship To Name / Ship To Address 1 / Ship To City / Ship To Zip / Ship To Phone"
 * (the UK report says "Post to …"). The drop-shipping match reads a sale line by the marketplace's matching columns – it knew only the UK names, so no line
 * of a US-style file could match a supplier order. The US names are added to eBay's list. Nothing is removed.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('marketplace_5_matching_rule_columns')) return;
        $add = ['ship_name' => ['Ship to name'], 'ship_address' => ['Ship to address 1', 'Ship to address 2'], 'ship_city' => ['Ship to city'], 'ship_postcode' => ['Ship to zip'], 'ship_phone' => ['Ship to phone']];
        $mps = DB::table('cat_marketplaces')->whereRaw("UPPER(marketplace_short) LIKE 'EBAY%'")->pluck('id');
        foreach (DB::table('marketplace_5_matching_rule_columns')->whereIn('fk_marketplace_id', $mps)->get() as $r) {
            if (! isset($add[$r->match_field])) continue; $have = array_values(array_filter(array_map('trim', explode(',', (string) $r->csv_columns)), fn ($x) => $x !== ''));
            $low = array_map('mb_strtolower', $have); $new = $have; foreach ($add[$r->match_field] as $c) if (! in_array(mb_strtolower($c), $low, true)) $new[] = $c;
            if ($new !== $have) DB::table('marketplace_5_matching_rule_columns')->where('id', $r->id)->update(['csv_columns' => implode(',', $new)]);
        }
    }

    public function down(): void {}
};
