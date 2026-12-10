<?php

namespace Tests\Feature;

use App\Services\RowFilters;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 13.4: every screen that filters by shop gets a Marketplace filter by itself (worked out from the shop). */
class MarketplaceFilterTest extends TestCase
{
    public function test_a_shop_filter_brings_marketplace_and_it_filters(): void
    {
        $eb = DB::table('cat_marketplaces')->insertGetId(\App\Services\RecordService::fillNotNull('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'MPF-eBay', 'f_active' => 1, 'iso_code' => 'GB', 'country_id' => 1, 'telephone1' => '', 'telephone2' => '', 'telephone3' => '', 'address' => '', 'email1' => '', 'email2' => '', 'fee_value' => '0', 'fee_pct' => 0, 'marketplace_payout' => 'Weekly', 'marketplace_descr' => '', 'f_system' => 0]));
        $am = DB::table('cat_marketplaces')->insertGetId(\App\Services\RecordService::fillNotNull('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'MPF-Amazon', 'f_active' => 1, 'iso_code' => 'GB', 'country_id' => 1, 'telephone1' => '', 'telephone2' => '', 'telephone3' => '', 'address' => '', 'email1' => '', 'email2' => '', 'fee_value' => '0', 'fee_pct' => 0, 'marketplace_payout' => 'Weekly', 'marketplace_descr' => '', 'f_system' => 0]));
        $a = DB::table('t_branches')->insertGetId(\App\Services\RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'MPF Shop A', 'shop_no' => 'MPFA', 'iso_branch' => 'MPFA', 'fk_id_marketplace' => $eb, 'f_active' => 1]));
        $b = DB::table('t_branches')->insertGetId(\App\Services\RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_name' => 'MPF Shop B', 'shop_no' => 'MPFB', 'iso_branch' => 'MPFB', 'fk_id_marketplace' => $am, 'f_active' => 1]));
        RowFilters::reset();
        $rows = collect([(object) ['br' => $a, 'n' => 'MPF Shop A'], (object) ['br' => $a, 'n' => 'MPF Shop A'], (object) ['br' => $b, 'n' => 'MPF Shop B']]);
        [$left, $filters] = RowFilters::apply($rows, ['marketplace' => 'MPF-Amazon'], ['shop' => ['Shop', fn ($x) => $x->br, fn ($x) => $x->n]]);
        $this->assertCount(1, $left, 'only the Amazon shop is left');
        $mp = collect($filters)->firstWhere('key', 'marketplace');
        $this->assertNotNull($mp, 'Marketplace came by itself'); $this->assertSame('Marketplace', $mp['label']);
        $this->assertEqualsCanonicalizing(['MPF-eBay', 'MPF-Amazon'], array_column($mp['options'], 0));
        // by the shop NAME too, and a screen that has its own marketplace filter keeps only its own
        [$l2] = RowFilters::apply($rows, ['marketplace' => 'MPF-eBay'], ['shop' => ['Shop', fn ($x) => $x->n]]);
        $this->assertCount(2, $l2);
        [, $f3] = RowFilters::apply($rows, [], ['marketplace' => ['Marketplace', fn ($x) => 'x'], 'shop' => ['Shop', fn ($x) => $x->br]]);
        $this->assertSame(1, collect($f3)->where('label', 'Marketplace')->count());
    }
}
