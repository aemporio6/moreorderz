<?php

namespace Tests\Feature;

use App\Services\PracticeData;
use App\Services\RecordService;
use App\Services\SalesImport;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 18-12 02:01: real files into the practice copy only – kept, named by kind, eBay orders loaded month by month into the shop the tool finds by itself. */
class PracticeDataTest extends TestCase
{
    private function clean(): void { $d = storage_path('app/practice_in'); if (is_dir($d)) { foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? rmdir($f) : unlink($f); } }
    protected function tearDown(): void { $this->clean(); parent::tearDown(); }

    public function test_the_real_tool_takes_no_practice_files(): void
    {
        $this->actingAs($this->owner)->getJson('/api/practice/files')->assertStatus(422)->assertJsonFragment(['message' => 'Files for trying are taken only on the practice copy – this is the real tool.']);
    }

    public function test_a_zip_is_kept_named_and_the_ebay_orders_go_into_their_shop_month_by_month(): void
    {
        config(['app.practice' => true]); $this->clean(); $this->actingAs($this->owner); $f = fn (string $t, array $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $mp = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'eBay', 'marketplace_descr' => 'eBay', 'f_active' => 1]);
        $shop = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => '101A', 'shop_name' => 'Pets', 'iso_branch' => 'P1', 'f_active' => 1, 'fulfilment_channel' => 'OTHER']);
        DB::table('t_branches')->where('id', $shop)->update(['fk_id_mp_profile' => \App\Services\Profiles::ensureForMarketplace($mp)]);
        $f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'BOWL-01', 'product_name_vendor' => 'Dog bowl', 'f_active' => 1, 'raw_price' => 4, 'sale_price' => 9]);
        SalesImport::saveColumns($mp, 'SALE', ['order_no' => 'Order number', 'order_date' => 'Sale date', 'cust_name' => 'Buyer name', 'cust_contacts' => 'Buyer email', 'sku' => 'Custom label', 'product_info' => 'Item title', 'qty' => 'Quantity', 'sale_rate' => 'Sold for', 'total_amount' => 'Total price']);
        $head = 'Sales record number,Order number,Buyer username,Buyer name,Buyer email,Custom label,Item title,Quantity,Sold for,Total price,Sale date'; $rows = []; $n = 0;
        foreach (['05-Oct-26' => 24, '12-Nov-26' => 6] as $day => $k) for ($i = 0; $i < $k; $i++) { $n++; $rows[] = "$n,26-10000-$n,buyer$n,Ann Lee,a@b.com,BOWL-01,Dog bowl,1,£9.00,£9.00,$day"; }
        for ($i = 1; $i <= 24; $i++) $f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'order_no' => "26-10000-$i", 'sku' => 'BOWL-01', 'qty' => 1, 'total_amount' => 9, 'd_order' => '2025-10-05']);      // the tool already knows these orders: that is how the shop is found
        $csv = ",,,,\n$head\n" . implode("\n", $rows) . "\n\n2 record(s) downloaded,,,\n"; $zip = tempnam(sys_get_temp_dir(), 'pz') . '.zip'; $z = new \ZipArchive(); $z->open($zip, \ZipArchive::CREATE);
        $z->addFromString('bay 1.csv', $csv); $z->addFromString('copy/bay 1 again.csv', $csv); $z->addFromString('__MACOSX/._bay 1.csv', 'x'); $z->addFromString('notes.pdf', '%PDF'); $z->addFromString('../evil.csv', 'a,b'); $z->close();
        $r = $this->post('/api/practice/drop', ['file' => new \Illuminate\Http\UploadedFile($zip, 'data1.zip', 'application/zip', null, true)], ['Accept' => 'application/json'])->assertOk()->json(); $this->assertSame(4, $r['files']);
        $this->assertFileDoesNotExist(storage_path('app/evil.csv')); $kinds = array_count_values(array_column($r['list'], 'kind')); $this->assertSame(2, $kinds['eBay orders report']); $this->assertSame(1, $kinds['PDF file']);
        $this->assertSame(['2026-11', '2026-01', null], [PracticeData::ym('30-Nov-26'), PracticeData::ym('Jan-01-26'), PracticeData::ym('x')]);
        $chk = $this->postJson('/api/practice/load-ebay', ['apply' => 0])->assertOk()->json('lines'); $this->assertSame(0, DB::table('t_sale_imports')->count());      // a check keeps nothing
        $this->assertSame(['WOULD_LOAD', 'WOULD_LOAD', 'SAME'], array_column($chk, 'state'), json_encode($chk)); $this->assertSame(['2026-10', '2026-11'], [$chk[0]['month'], $chk[1]['month']]); $this->assertSame([24, 6], [$chk[0]['rows'], $chk[1]['rows']]);
        file_put_contents(storage_path('app/practice_in/data1/short.csv'), "$head\n" . implode("\n", array_slice($rows, 0, 22)) . "\n");      // a shorter report of the same shop and month: the fuller one is taken
        $chk = $this->postJson('/api/practice/load-ebay', ['apply' => 0])->assertOk()->json('lines'); $this->assertSame(1, count(array_filter($chk, fn ($x) => $x["state"] === "FULLER_ELSEWHERE" && $x["rows"] === 22))); unlink(storage_path('app/practice_in/data1/short.csv'));
        $got = $this->postJson('/api/practice/load-ebay', ['apply' => 1])->assertOk()->json('lines'); $this->assertSame(['LOADED', 'LOADED', 'SAME'], array_column($got, 'state'), json_encode($got));
        $this->assertSame([24, 6], [$got[0]['saved'], $got[1]['saved']]); $this->assertSame(2, DB::table('t_sale_imports')->where('fk_id_branch', $shop)->count()); $this->assertSame('101A (Pets)', $got[0]['shop']);
        $this->assertTrue($this->getJson('/api/practice/files')->assertOk()->json('report.apply'));
        $sl = $this->postJson('/api/practice/load-ebay', ['apply' => 0, 'slice' => 1, 'done' => ["$shop|2026-10"]])->assertOk()->json(); $this->assertSame([false, ["$shop|2026-11"]], [$sl['more'], array_column($sl['lines'], 'key')]);
        $this->postJson('/api/practice/load-ebay', ['apply' => 1])->assertOk();
        // the same reports for the purchase audit: the buy note of every line is read (supplier : ref : date : qty : rate; B… = local stock)
        $f('t_vendors', ['fk_id_ent' => 1, 'vendor_name' => 'AliExpress', 'iso_vendor' => 'ALX', 'f_active' => 1]);
        $h2 = $head . ',My item note'; $r2 = []; foreach (array_slice($rows, 0, 24) as $i => $x) $r2[] = str_replace('BOWL-01', $i === 23 ? 'B20-LOCAL' : 'ALX-77', $x) . ',' . ($i < 20 ? 'ALX:REF' . $i . ':05-10-26:1:4.50' : ($i < 22 ? '' : 'call the buyer'));
        file_put_contents(storage_path('app/practice_in/data1/bay 1.csv'), "$h2\n" . implode("\n", $r2) . "\n"); unlink(storage_path('app/practice_in/data1/bay 1 again.csv'));
        $a = $this->postJson('/api/practice/load-audit', ['apply' => 0])->assertOk()->json('lines'); $this->assertCount(1, $a);
        // the buy note as the VAs really write it: "<supplier order number> <cost>" – the supplier is the letters the SKU starts with
        $this->assertSame(['ALX', '8201234567890123', 2, 14.5], PracticeData::shortNote('8201234567890123   14.50', 'ALX-77', 2)); $this->assertSame(['ALX', '8201234567890123', 3, 13.5], PracticeData::shortNote('alx:8201234567890123:3:4.50', 'X', 1));
        $this->assertSame(['MON', '8201234567890123', 1, 9.0], PracticeData::shortNote('8201234567890123, 9', 'MON12', 1)); $this->assertNull(PracticeData::shortNote('DONE', 'ALX-1', 1)); $this->assertNull(PracticeData::shortNote('8201234567890123 9', '12345', 1));
        DB::table('t_vendors')->where('iso_vendor', 'ALX')->delete(); $one = (int) DB::table('t_sales')->where('fk_id_branch', $shop)->where('fk_id_import', '>', 0)->orderBy('id')->value('id');
        DB::table('t_sales')->where('id', $one)->update(['sale_source' => 'unmatched', 'fk_product_id' => 0, 'qty' => 2, 'raw_csv' => json_encode(['Custom label' => 'ALX-77', 'My item note' => '8201234567890123 - 14.50'])]);
        $c = $this->postJson('/api/practice/buy-notes', ['apply' => 0])->assertOk()->json('stats'); $this->assertSame([1, 1, 14.5], [$c['lines'], $c['filled'], (float) $c['cost']]); $this->assertNull(DB::table('t_sales')->where('id', $one)->value('bought_vendor_id'));
        $this->postJson('/api/practice/buy-notes', ['apply' => 1])->assertOk(); $b = DB::table('t_sales')->where('id', $one)->first(); $alx = (int) DB::table('t_vendors')->where('iso_vendor', 'ALX')->value('id');
        $this->assertSame([$alx, '8201234567890123', 2, 7.25, 14.5], [(int) $b->bought_vendor_id, $b->bought_ref, (int) $b->bought_qty, (float) $b->bought_rate, (float) $b->bought_total]); $this->assertSame(0, $this->postJson('/api/practice/buy-notes', ['apply' => 1])->json('stats.lines'));
        // no buy note at all: the SKU still names the supplier – the line gets its supplier, the cost stays open; a second run does not touch it again
        $two = (int) DB::table('t_sales')->where('fk_id_branch', $shop)->where('fk_id_import', '>', 0)->where('id', '>', $one)->orderBy('id')->value('id');
        DB::table('t_sales')->where('id', $two)->update(['sale_source' => 'unmatched', 'fk_product_id' => 0, 'raw_csv' => json_encode(['Custom Label' => 'ALX-101A-5', 'My Item Note' => ''])]);
        $c = $this->postJson('/api/practice/buy-notes', ['apply' => 1])->assertOk()->json('stats'); $this->assertSame([1, 0, 1], [$c['lines'], $c['filled'], $c['supplier_only']]); $t = DB::table('t_sales')->where('id', $two)->first();
        $this->assertSame([$alx, null, null], [(int) $t->bought_vendor_id, $t->bought_ref, $t->bought_total]); $this->assertStringContainsString('from the SKU', (string) $t->ds_note);
        // a line the shop already has in its sales history is not loaded twice, and a $ line in a £ report is kept aside – both are counted
        DB::table('t_sales')->where('fk_id_branch', $shop)->where('order_no', '26-10000-25')->update(['sale_source' => 'history', 'fk_id_import' => 0]);
        $r3 = array_slice($rows, 24); $r3[1] = str_replace('£', '$', $r3[1]); file_put_contents(storage_path('app/practice_in/data1/bay 1.csv'), "$head\n" . implode("\n", array_merge(array_slice($rows, 0, 24), $r3)) . "\n");
        $g = collect($this->postJson('/api/practice/load-ebay', ['apply' => 1])->assertOk()->json('lines'))->firstWhere('month', '2026-11'); $this->assertSame(['LOADED', 4, 1, 1], [$g['state'], $g['saved'], $g['in_history'], $g['other_currency']], json_encode($g));
        $this->assertSame(['2026-10', 24, 20, 2, 1, 1, 90.0, 'WOULD_LOAD'], [$a[0]['month'], $a[0]['rows'], $a[0]['supplier'], $a[0]['no_note'], $a[0]['not_read'], $a[0]['local'], (float) $a[0]['buy'], $a[0]['state']]); @unlink($zip);
    }
    public function test_the_money_files_go_into_settlements_with_the_shop_found_from_the_orders(): void
    {
        config(['app.practice' => true]); $this->clean(); $this->actingAs($this->owner); $f = fn (string $t, array $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $mp = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'Amazon', 'marketplace_descr' => 'Amazon', 'f_active' => 1]);
        $shop = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => '201A', 'shop_name' => 'Bowls', 'iso_branch' => 'B1', 'f_active' => 1, 'fulfilment_channel' => 'FBA']);
        foreach (['AMZ-1', 'AMZ-2'] as $o) $f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'order_no' => $o, 'sku' => 'BOWL-01', 'qty' => 1, 'total_amount' => 20, 'd_order' => '2026-09-01']);
        $h = '"date/time","settlement id","type","order id","sku","description","quantity","marketplace","fulfilment","order city","order state","order postal","tax collection model","product sales","product sales tax","postage credits","shipping credits tax","gift wrap credits","giftwrap credits tax","promotional rebates","promotional rebates tax","marketplace withheld tax","selling fees","fba fees","other transaction fees","other","total","Transaction status","Transaction Release Date"';
        $row = fn (string $date, string $sid, string $type, string $order, array $a, string $total) => '"' . implode('","', [$date, $sid, $type, $order, $order ? 'BOWL-01' : '', 'Dog bowl', $order ? '1' : '', 'amazon.co.uk', 'Amazon', 'Town', '', 'AB1 2CD', '', ...array_map(fn ($k) => $a[$k] ?? '0', ['ps', 'pst', 'pc', 'sct', 'gw', 'gwt', 'pr', 'prt', 'mwt', 'sf', 'fba', 'otf', 'oth']), $total, 'Released', $date]) . '"';
        $csv = "\"All amounts in GBP, unless specified\"\n\"Definitions:\"\n\"Date/Time: Posted date/time of the transaction\"\n$h\n" . implode("\n", [$row('1 Sept 2026 10:00:00 UTC', '5001', 'Order', 'AMZ-1', ['ps' => '20.00', 'sf' => '-3.06'], '16.94'), $row('8 Sept 2026 09:30:00 UTC', '5002', 'Order', 'AMZ-2', ['ps' => '30.00', 'sf' => '-4.50'], '25.50')]) . "\n";
        @mkdir(storage_path('app/practice_in/d'), 0775, true); file_put_contents(storage_path('app/practice_in/d/trans uk.csv'), $csv); file_put_contents(storage_path('app/practice_in/d/trans uk again.csv'), $csv); file_put_contents(storage_path('app/practice_in/d/notes.csv'), "a,b\n1,2\n");
        $c = $this->postJson('/api/practice/load-money', ['apply' => 0])->assertOk()->json('lines'); $this->assertSame(['WOULD_LOAD', 'SAME'], array_column($c, 'state'), json_encode($c));
        $this->assertSame(['201A (Bowls)', 2, 2, 2], [$c[0]['shop'], $c[0]['orders'], $c[0]['statements'], $c[0]['lines'] > 0 ? 2 : 0]); $this->assertSame(0, DB::table('mo_settlements')->count() + DB::table('fin_settlement_lines')->count(), 'a check keeps nothing');
        $g = $this->postJson('/api/practice/load-money', ['apply' => 1])->assertOk()->json('lines'); $this->assertSame('LOADED', $g[0]['state']); $this->assertSame(2, DB::table('mo_settlements')->where('fk_id_branch', $shop)->count());
        $again = $this->postJson('/api/practice/load-money', ['apply' => 1])->assertOk()->json('lines'); $this->assertSame([0, 2, 0], [$again[0]['statements'], $again[0]['statements_already'], $again[0]['lines']], 'the same file twice doubles nothing');
        DB::table('t_sales')->where('fk_id_branch', $shop)->delete();      // orders the tool does not know: the shop is asked, then given
        $this->assertSame('NO_SHOP', $this->postJson('/api/practice/load-money', ['apply' => 0])->json('lines.0.state')); $this->assertSame('WOULD_LOAD', $this->postJson('/api/practice/load-money', ['apply' => 0, 'shops' => ['trans uk again.csv' => $shop, 'trans uk.csv' => $shop]])->json('lines.0.state'));
        $this->assertSame('LOADED', $this->getJson('/api/practice/files')->assertOk()->json('money.lines.0.state') === 'WOULD_LOAD' ? 'LOADED' : 'x'); $this->assertNotEmpty($this->getJson('/api/practice/files')->json('all_shops'));
        // the orders are new to the tool, but the file's SKUs are listings of one shop – the shop is found by them, and said
        foreach (['BOWL-01', 'BOWL-02', 'BOWL-03'] as $k) $f('t_product_listings', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'fk_id_marketplace' => $mp, 'marketplace_sku' => $k, 'item_id' => 'I-' . $k]);
        [$found, $how] = \App\Services\PracticeData::shopByClues([], ['BOWL-01', 'BOWL-02', 'BOWL-03', 'OTHER']); $this->assertSame([$shop, 'its listings are listings of this shop'], [(int) $found->id, $how]);
        [$wrong, , $why] = \App\Services\PracticeData::shopByClues([], ['BOWL-01', 'BOWL-02', 'BOWL-03'], 'TIKTOK'); $this->assertNull($wrong, 'the same SKUs listed on another marketplace do not make it that shop'); $this->assertStringContainsString('no TIKTOK shop', $why);
        $this->assertSame($shop, (int) \App\Services\PracticeData::shopByClues([], ['BOWL-01', 'BOWL-02', 'BOWL-03'], 'AMAZON')[0]->id);
        [$none, , $clue] = \App\Services\PracticeData::shopByClues([], array_merge(array_fill(0, 30, 'ALX-201A-7'), array_fill(0, 70, 'ZZ-9'))); $this->assertSame($shop, (int) $none->id, 'the SKUs carry the shop number');
        [$no, , $clue] = \App\Services\PracticeData::shopByClues([], array_merge(array_fill(0, 5, 'ALX-201A-7'), array_fill(0, 70, 'ZZ-9'))); $this->assertNull($no); $this->assertStringContainsString('201A (5 lines)', $clue);
        // the owner's own filing: a file under a folder "BAY-<shop number>…" is that shop's; a number the tool has no such shop for gets a shop for trying
        $this->assertSame($shop, (int) \App\Services\PracticeData::shopFromPath('x/JUNE/BAY-201A-Name-9/orders.csv', 'AMAZON', $this->owner)->id); $this->assertNull(\App\Services\PracticeData::shopFromPath('x/orders 201A.csv', 'AMAZON', $this->owner));
        $new = \App\Services\PracticeData::shopFromPath('BAY-777/orders.csv', 'AMAZON', $this->owner); $this->assertSame('Practice shop – AMAZON 777 (made for trying)', $new->shop_name); DB::table('t_branches')->where('id', $new->id)->update(['shop_name' => 'Renamed by the owner']);
        $this->assertSame((int) $new->id, (int) \App\Services\PracticeData::shopFromPath('BAY-777/other.csv', 'AMAZON', $this->owner)->id, 'a renamed practice shop is taken again, not made a second time'); DB::table('t_branches')->where('id', $new->id)->delete();
        // a long load goes in slices: what is done is said back, the rest is done on the next call; the same loaders run from the command line
        $sl = $this->postJson('/api/practice/load-money', ['apply' => 0, 'slice' => 1, 'done' => ['d/trans uk again.csv']])->assertOk()->json(); $this->assertFalse($sl['more']); $this->assertSame(['SAME'], array_column($sl['lines'], 'state'), json_encode($sl));
        $this->assertSame('d/trans uk.csv', $sl['lines'][0]['key']); $this->assertCount(3, $this->getJson('/api/practice/files')->json('money.lines'), 'a slice is added to the report of the slices before it');
        $this->artisan('mo:practice-load', ['what' => 'money'])->assertExitCode(0); $this->artisan('mo:practice-load', ['what' => 'nothing'])->assertExitCode(1);
        // an account the tool has no shop for: a shop for trying is made (once), named so nobody takes it for a real one, and the file goes there
        file_put_contents(storage_path('app/practice_in/d/zz other.csv'), str_replace(['AMZ-1', 'AMZ-2', '5001', '5002', 'BOWL-01'], ['NEW-1', 'NEW-2', '6001', '6002', 'XX-1'], $csv));
        $n = collect($this->postJson('/api/practice/load-money', ['apply' => 1, 'shops' => ['zz other.csv' => -1]])->assertOk()->json('lines'))->firstWhere('file', 'd/zz other.csv'); $this->assertSame(['LOADED', 'P01 (Practice shop – Amazon GBP (made for trying))'], [$n['state'], $n['shop']]);
        $this->postJson('/api/practice/load-money', ['apply' => 1])->assertOk(); $this->assertSame(1, DB::table('t_branches')->where('shop_no', 'like', 'P0%')->count(), 'the practice shop is made once and remembered');
        config(['app.practice' => false]); $this->artisan('mo:practice-load', ['what' => 'money', '--apply' => true])->assertExitCode(1); $this->postJson('/api/practice/load-money', ['apply' => 1])->assertStatus(422);
    }
    public function test_the_supplier_order_export_goes_into_supplier_orders_of_the_shop_it_is_filed_under(): void
    {
        config(['app.practice' => true]); $this->clean(); $this->actingAs($this->owner); $f = fn (string $t, array $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $mp = (int) (DB::table('cat_marketplaces')->where('marketplace_short', 'EBAY')->value('id') ?: $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'EBAY', 'marketplace_descr' => 'eBay', 'f_active' => 1]));
        $shop = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => '301', 'shop_name' => 'Brushes', 'iso_branch' => 'B3', 'f_active' => 1]); $ym = date('Y-m'); $day = date('M j, Y', strtotime($ym . '-03'));
        $h = '"Order Id","Order date","Order Status","Store Name","Currency","Tracking number","Item title","Item price","Item quantity","Item attributes","Total Shipping","Total discount","Total price","Buyer Full Name","Buyer Phone Number","Buyer address","Buyer country","Buyer region","Buyer ZIP","Buyer city"';
        $row = fn ($id, $st, $title, $q, $tot, $who) => '"' . implode('","', [$id, $day, $st, 'Store', '£', '', $title, '1.37', $q, 'Green', '0.00', '0.00', $tot, $who, '', '1 High St', 'United Kingdom', 'Other', 'AB1 2CD', 'Town']) . '"';
        @mkdir(storage_path('app/practice_in/d'), 0775, true);
        file_put_contents(storage_path('app/practice_in/d/BAY-301 06 JUNE supplier generated.csv'), "\u{FEFF}$h\n" . implode("\n", [$row('9001', 'Completed', 'Brush', '4.00', '5.48', 'Ann Lee'), $row('9002', 'Awaiting delivery', 'Mat', '1.00', '3.10', 'Bob Ray'), $row('9003', 'Expired', 'Pen', '1.00', '9.99', 'Cy Doe')]) . "\n");
        file_put_contents(storage_path('app/practice_in/d/loose generated.csv'), "$h\n" . $row('9009', 'Completed', 'Cup', '1.00', '2.00', 'Di Fox') . "\n");
        $c = collect(\App\Services\PracticeData::loadSupplier($this->owner, false))->keyBy('state'); $this->assertSame(['WOULD_LOAD', 'NO_SHOP'], $c->keys()->all(), json_encode($c)); $this->assertSame(0, DB::table('drp_items')->where('fk_id_branch', $shop)->count());
        $this->assertSame(['301 (Brushes)', $ym, 2, 1, 2], [$c['WOULD_LOAD']['shop'], $c['WOULD_LOAD']['month'], $c['WOULD_LOAD']['rows'], $c['WOULD_LOAD']['not_paid'], $c['WOULD_LOAD']['new']], json_encode($c['WOULD_LOAD']));
        $this->artisan('mo:practice-load', ['what' => 'supplier', '--apply' => true])->assertExitCode(0); $it = DB::table('drp_items')->where('fk_id_branch', $shop)->orderBy('order_no')->get();
        $this->assertSame(['9001', 'Ann Lee', 5.48, 'AB1 2CD'], [$it[0]->order_no, $it[0]->ship_name, (float) $it[0]->total_cost, $it[0]->ship_postcode]); $this->assertCount(2, $it);
        $again = collect(\App\Services\PracticeData::loadSupplier($this->owner, true))->firstWhere('state', 'LOADED'); $this->assertSame([0, 2], [$again['new'], $again['already']], 'the same file twice doubles nothing');
        $this->assertSame('LOADED', $this->getJson('/api/practice/files')->assertOk()->json('supplier.lines.0.state'));
        // the same file filed under a second shop: it is the shop's whose buy notes hold its order numbers – the other shop is told, nothing is loaded there
        $two = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => '302', 'shop_name' => 'Mats', 'iso_branch' => 'B4', 'f_active' => 1]);
        $big = "$h\n" . implode("\n", array_map(fn ($i) => $row('55000000000' . (1000 + $i), 'Completed', 'Thing', '1.00', '2.00', 'Buyer ' . $i), range(1, 6))) . "\n";
        file_put_contents(storage_path('app/practice_in/d/BAY-301 07 JULY shared generated.csv'), $big); file_put_contents(storage_path('app/practice_in/d/BAY-302 07 JULY shared generated.csv'), $big);
        foreach (range(1, 5) as $i) $f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $two, 'order_no' => 'T-' . $i, 'sku' => 'ZZ-' . $i, 'qty' => 1, 'total_amount' => 9, 'd_order' => $ym . '-05', 'status' => 'Pending', 'sale_source' => 'unmatched', 'raw_csv' => json_encode(['My item note' => '55000000000' . (1000 + $i)])]);
        $sh = collect(\App\Services\PracticeData::loadSupplier($this->owner, true))->filter(fn ($l) => str_contains($l['file'], 'shared'))->keyBy(fn ($l) => $l['shop'] . ' ' . $l['state']);
        $this->assertSame(['301 (Brushes) SHARED', '302 (Mats) LOADED'], $sh->keys()->sort()->values()->all(), json_encode($sh)); $this->assertStringContainsString('302 (Mats)', $sh['301 (Brushes) SHARED']['message']);
        $this->assertSame([6, 0], [DB::table('drp_items')->where('fk_id_branch', $two)->count(), DB::table('drp_items')->where('fk_id_branch', $shop)->where('order_no', 'like', '55000%')->count()]);
        $this->assertSame(5, \App\Services\PracticeData::linkBuys($this->owner, true)['by_note']);
        // the buyer is empty in the supplier file – the sale line is linked by the supplier order number written in its buy note
        $sale = $f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'order_no' => 'S-1', 'sku' => 'NOSKU-1', 'qty' => 1, 'total_amount' => 12, 'd_order' => $ym . '-04', 'status' => 'Pending', 'sale_source' => 'unmatched', 'bought_ref' => '9002']);
        $f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'order_no' => 'S-2', 'sku' => 'NOSKU-2', 'qty' => 1, 'total_amount' => 9, 'd_order' => $ym . '-04', 'status' => 'Pending', 'sale_source' => 'unmatched', 'bought_ref' => '7777']);
        $c = \App\Services\PracticeData::linkBuys($this->owner, false); $this->assertSame([2, 1, 1], [$c['with_ref'], $c['found'], $c['linked']]); $this->assertSame('unmatched', DB::table('t_sales')->where('id', $sale)->value('sale_source'));
        $this->artisan('mo:practice-load', ['what' => 'link', '--apply' => true])->assertExitCode(0); $l = DB::table('t_sales')->where('id', $sale)->first();
        $this->assertSame(['ds', 3.1, 8.9], [$l->sale_source, (float) $l->buy_amount, (float) $l->profit]); $this->assertSame(0, \App\Services\PracticeData::linkBuys($this->owner, true)['linked'], 'linked once');
        // a note with only the supplier's order number (no cost, SKU names no supplier) is linked too
        $n2 = $f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'order_no' => 'S-3', 'sku' => 'ZZ-3', 'qty' => 1, 'total_amount' => 20, 'd_order' => $ym . '-04', 'status' => 'Pending', 'sale_source' => 'unmatched', 'raw_csv' => json_encode(['My item note' => 'ord 820000000009001 done'])]);
        DB::table('drp_items')->where('fk_id_branch', $shop)->where('order_no', '9001')->update(['order_no' => '820000000009001']);
        $x = \App\Services\PracticeData::linkBuys($this->owner, true); $this->assertSame([1, 1], [$x['linked'], $x['by_note']], json_encode($x)); $this->assertSame(['ds', '820000000009001'], [DB::table('t_sales')->where('id', $n2)->value('sale_source'), DB::table('t_sales')->where('id', $n2)->value('bought_ref')]);
    }
    public function test_a_us_style_ebay_line_is_read_for_the_drop_shipping_match(): void
    {
        $f = fn (string $t, array $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); $mp = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'EBAY-T' . random_int(100, 999), 'marketplace_descr' => 'eBay', 'f_active' => 1]);
        foreach (['ship_name' => 'Post to name', 'ship_address' => 'Post to address 1,Post to address 2', 'ship_city' => 'Post to city', 'ship_postcode' => 'Buyer postcode', 'ship_phone' => 'Post to phone'] as $k => $v) $f('marketplace_5_matching_rule_columns', ['fk_id_ent' => 0, 'fk_marketplace_id' => $mp, 'match_field' => $k, 'csv_columns' => $v]);
        $mig = require database_path('migrations/2026_12_18_000316_ebay_us_match_columns.php'); $mig->up(); $mig->up();      // twice: nothing is added twice
        $this->assertSame('Buyer postcode,Ship to zip', DB::table('marketplace_5_matching_rule_columns')->where('fk_marketplace_id', $mp)->where('match_field', 'ship_postcode')->value('csv_columns'));
        \App\Services\Context::set(1, (int) $this->owner->id);
        $us = \App\Services\DsMatch::saleSide((object) ['fk_id_marketplace' => $mp, 'cust_name' => 'x', 'cust_contacts' => '', 'raw_csv' => json_encode(['Ship To Name' => 'Ann Lee', 'Ship To Address 1' => '1 High St', 'Ship To City' => 'Town', 'Ship To Zip' => 'AB1 2CD', 'Ship To Phone' => '0123'])]);
        $this->assertSame(['Ann Lee', '1 High St', 'Town', 'AB1 2CD', '0123'], [$us['name'], $us['address'], $us['city'], $us['postcode'], $us['phone']]);
        $uk = \App\Services\DsMatch::saleSide((object) ['fk_id_marketplace' => $mp, 'cust_name' => 'x', 'cust_contacts' => '', 'raw_csv' => json_encode(['Post to name' => 'Bob Ray', 'Post to address 1' => '2 Low Rd', 'Post to city' => 'City', 'Buyer postcode' => 'ZZ9 9ZZ', 'Post to postcode' => 'ZZ9 9ZZ'])]);
        $this->assertSame(['Bob Ray', 'City'], [$uk['name'], $uk['city']]); $this->assertSame('ZZ9 9ZZ', $uk['postcode'], 'one postcode, not two joined – the match compares it whole');
    }

    public function test_the_ebay_seller_id_at_the_end_of_a_report_names_its_shop(): void
    {
        $p = tempnam(sys_get_temp_dir(), 'eb'); file_put_contents($p, "\"Sales record number\",\"Order number\"\n\"1\",\"12-1-1\"\n\n247,record(s) downloaded,\nSeller ID : some-seller_9\n");
        $this->assertSame('some-seller_9', \App\Services\PracticeData::sellerId($p)); file_put_contents($p, "a,b\n1,2\n"); $this->assertNull(\App\Services\PracticeData::sellerId($p));
        $b = (int) DB::table('t_branches')->insertGetId(\App\Services\RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => 1, 'shop_no' => '9' . random_int(10, 99) . 'S', 'shop_name' => 'Zeta (unique-seller-' . random_int(1000, 9999) . ')', 'iso_branch' => 'ZS', 'f_active' => 1]));
        $name = DB::table('t_branches')->where('id', $b)->value('shop_name'); preg_match('/\((.+)\)/', $name, $m);
        $this->assertSame($b, (int) \App\Services\PracticeData::shopBySeller($m[1])->id); $this->assertNull(\App\Services\PracticeData::shopBySeller('nobody-has-this-name-' . random_int(1, 999)));
    }

    public function test_aliexpress_own_export_as_xlsx_with_other_headings_is_read(): void
    {
        $x = base_path('tests/fixtures/golden_ad/AliExpress orders export.xlsx'); $csv = PracticeData::aliCsv($x); $this->assertNotNull($csv, 'the xlsx export with "Order status" / "Buyer address line 1" is an AliExpress export');
        $h = fopen($csv, 'r'); $head = fgetcsv($h, null, ',', '"', ''); $n = 0; while (fgetcsv($h, null, ',', '"', '') !== false) $n++; fclose($h);
        $this->assertContains('Order Status', $head); $this->assertContains('Buyer address', $head); $this->assertContains('Buyer ZIP', $head); $this->assertSame(60, $n);
        $this->assertSame('AliExpress orders export', PracticeData::kind($x)); $this->assertSame('eBay transaction report', PracticeData::kind(base_path('tests/fixtures/golden_ad/Transaction report Aug-Oct 2026.csv')));
        $this->assertNull(PracticeData::aliCsv(base_path('tests/fixtures/golden_ad/Orders report Aug-Oct 2026.csv')));
    }
}
