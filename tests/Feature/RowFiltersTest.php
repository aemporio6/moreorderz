<?php

namespace Tests\Feature;

use App\Services\RowFilters;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 09-12 23:46: one filter engine from the back end for every hand-built screen. */
class RowFiltersTest extends TestCase
{
    private function fill(string $t, array $d): array { return \App\Services\RecordService::fillNotNull($t, $d); }

    public function test_values_counts_under_the_other_filters_months_amount_bands_and_words(): void
    {
        $rows = collect([
            (object) ['id' => 1, 'shop' => 'Pets', 'd' => '2026-11-03', 'amt' => 8, 'note' => 'blue bowl'],
            (object) ['id' => 2, 'shop' => 'Pets', 'd' => '2026-12-01', 'amt' => 120, 'note' => 'red bowl'],
            (object) ['id' => 3, 'shop' => 'Home', 'd' => '2026-12-09', 'amt' => -1500, 'note' => 'mat'],
        ]);
        $spec = ['shop' => ['Shop', fn ($x) => $x->shop], 'month' => ['Month', fn ($x) => $x->d, null, 'month'], 'amount' => ['Amount', fn ($x) => $x->amt, null, 'amount']];
        [$left, $f] = RowFilters::apply($rows, [], $spec, ['note', 'shop']);
        $this->assertCount(3, $left);
        $opt = fn ($f, $k) => array_map(fn ($o) => [$o[1], $o[2]], collect($f)->firstWhere('key', $k)['options']);
        $this->assertSame([['Home', 1], ['Pets', 2]], $opt($f, 'shop'));
        $this->assertSame([['Dec 2026', 2], ['Nov 2026', 1]], $opt($f, 'month'), 'newest month first');
        $this->assertSame([['Under 10', 1], ['50 – 250', 1], ['1,000 and more', 1]], $opt($f, 'amount'), 'bands in their own order; a minus amount counts by its size');

        [$left, $f, $in] = RowFilters::apply($rows, ['shop' => 'Pets', 'month' => ['2026-12']], $spec);
        $this->assertSame([2], $left->pluck('id')->all());
        $this->assertSame([['Home', 1], ['Pets', 1]], $opt($f, 'shop'), 'a filter counts under the others, not itself');
        $this->assertSame(['shop' => ['Pets'], 'month' => ['2026-12']], $in);

        $this->assertSame([2, 1], RowFilters::apply($rows, ['q' => 'bowl pets'], $spec, ['note', 'shop'])[0]->pluck('id')->sortDesc()->values()->all(), 'every word, any order');
        $this->assertSame([3], RowFilters::apply($rows, ['amount' => '1000-,0-10', 'shop' => 'Home'], $spec)[0]->pluck('id')->all());
        [, $f] = RowFilters::apply($rows, ['shop' => 'Gone'], $spec);
        $this->assertSame([['Gone', 0], ['Home', 1], ['Pets', 2]], $opt($f, 'shop'), 'a chosen value with nothing left still shows, with 0');
    }

    public function test_payouts_screen_filters_come_from_the_back_end(): void
    {
        $this->actingAs($this->owner);
        $mp = DB::table('cat_marketplaces')->insertGetId($this->fill('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'eBay', 'marketplace_descr' => 'eBay', 'f_active' => 1]));
        $shop = fn (string $n) => DB::table('t_branches')->insertGetId($this->fill('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => $n, 'shop_name' => "Shop $n", 'iso_branch' => $n, 'f_active' => 1]));
        $a = $shop('101A'); $b = $shop('102B');
        $st = fn (int $br, string $date, float $pay, string $status) => DB::table('mo_settlements')->insertGetId($this->fill('mo_settlements', ['fk_id_ent' => 1, 'fk_id_branch' => $br, 'statement_id' => 'ST-' . $br . $date, 'statement_date' => $date, 'currency' => 'GBP', 'payable' => $pay, 'total' => $pay, 'status' => $status, 'f_rows_complete' => 1]));
        $st($a, '2026-11-10', 40, 'LOADED'); $st($a, '2026-12-02', 300, 'POSTED'); $st($b, '2026-12-05', 80, 'PAID');
        $d = $this->getJson('/api/settlements')->assertOk()->json();
        $this->assertCount(3, $d['rows']);
        $this->assertSame(['Marketplace', 'Shop', 'Status', 'Statement month', 'Currency', 'Payout amount', 'File'], array_column($d['filters'], 'label'));
        $x = $this->getJson('/api/settlements?smonth=2026-12&payable=50-250')->assertOk()->json();
        $this->assertSame(['PAID'], array_column($x['rows'], 'status'));
        $this->assertSame(1, $x['counts']['PAID']['n'], 'the tiles follow the filters');
        $this->assertSame(['ST-' . $a . '2026-12-02'], array_column($this->getJson('/api/settlements?q=101a+shop&status=POSTED')->json('rows'), 'statement_id'), 'words in any order, any case');
    }

    public function test_bank_lines_filter_by_direction_category_amount_and_words(): void
    {
        $this->actingAs($this->owner);
        $bank = \App\Services\MoneyService::createBank(1, ['bank_name' => 'Bank One', 'account_label' => 'Main', 'currency' => 'GBP', 'opening_balance' => 0, 'opening_date' => '2026-08-01']);
        $line = fn (float $amt, string $text, ?string $cat = null) => DB::table('fin_bank_transactions')->insert($this->fill('fin_bank_transactions', ['company_id' => 1, 'bank_account_id' => $bank, 'txn_date' => '2026-08-05', 'amount' => $amt, 'amount_gbp' => $amt, 'currency' => 'GBP', 'description' => $text, 'counterparty' => $text, 'match_status' => 'UNMATCHED', 'category_code' => $cat, 'bank_txn_id' => 'T-' . md5($text)]));
        $line(-20, 'SOFTWARE LTD', 'SOFTWARE'); $line(-1200, 'RENT PAYMENT'); $line(350, 'EBAY PAYOUT');
        $d = $this->getJson('/api/bank?show=ALL')->assertOk()->json();
        $this->assertSame(['Bank account', 'In / out', 'Category', 'Month', 'Amount', 'Matched', 'Counterparty'], array_column($d['filters'], 'label'));
        $t = fn (string $q) => array_column($this->getJson('/api/bank?show=ALL&' . $q)->json('lines'), 'description');
        $this->assertEqualsCanonicalizing(['SOFTWARE LTD', 'RENT PAYMENT'], $t('dir=out'));
        $this->assertSame(['RENT PAYMENT'], $t('dir=out&amt=1000-'));
        $this->assertSame(['SOFTWARE LTD'], $t('cat=SOFTWARE'));
        $this->assertSame(['EBAY PAYOUT'], $t('q=payout+ebay'));
    }
}
