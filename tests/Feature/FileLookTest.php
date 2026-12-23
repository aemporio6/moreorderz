<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\FileLook;
use App\Services\RecordService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 24-12: the same window for every other file button – the file is only looked at, its own importer stays as it is. Made-up files only. */
class FileLookTest extends TestCase
{
    private function look(string $place, string $name, string $body): array
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        return $this->post('/api/file-look', ['file' => UploadedFile::fake()->createWithContent($name, $body), 'place' => $place])->assertOk()->json();
    }

    private function say(array $r): string { return implode(' | ', array_column($r['checks'], 'text')); }

    public function test_every_file_box_of_the_tool_is_known(): void
    {
        $js = file_get_contents(public_path('app/app.js')); preg_match('/const LOOK_AT = \{(.*?)\};/s', $js, $a); preg_match('/const LOOK_NOT = \{(.*?)\};/s', $js, $b); preg_match_all('/(\w+): \'/', $a[1], $at); preg_match_all('/(\w+): \'/', $b[1], $not); $known = array_merge($at[1], $not[1]); $n = 0;
        $this->assertEqualsCanonicalizing(array_keys(FileLook::PLACES), $at[1], 'the screen and the server know the same places');
        foreach (array_merge([public_path('app/app.js')], glob(public_path('app/mod/*.js'))) as $f) {
            preg_match_all('/<input(?=[^>]*type="?file"?)[^>]*>/', file_get_contents($f), $m);
            foreach ($m[0] as $tag) { $n++; $id = preg_match('/\bid="(\w+)"/', $tag, $x) ? $x[1] : (preg_match('/data-(\w+)/', $tag, $x) ? $x[1] : '?'); $this->assertContains($id, $known, "a file box nobody decided about: $tag"); }
        }
        $this->assertGreaterThan(45, $n);
    }

    public function test_it_tells_the_right_place_the_sums_the_dates_and_writes_nothing(): void
    {
        $count = fn () => array_map(fn ($t) => DB::table($t)->count(), ['mo_intake', 'sys_documents', 't_sales', 't_sale_imports', 'imp_batches', 'fin_import_batches']); $was = $count();
        $r = $this->look('oFileIn', 'orders.csv', file_get_contents(base_path('docs/sample_order_files/ebay_orders_report_made_up.csv'))); $this->assertTrue($r['is']['fits'], json_encode($r['is'])); $this->assertNotContains(false, array_column($r['checks'], 'ok'), $this->say($r));
        $r = $this->look('bkFile', 'orders.csv', file_get_contents(base_path('docs/sample_order_files/ebay_orders_report_made_up.csv'))); $this->assertFalse($r['is']['fits']); $this->assertSame('#/orders', $r['is']['screen']); $this->assertStringContainsString('something else', $r['checks'][0]['text']);
        foreach (glob(base_path('docs/sample_money_files/*.{csv,txt}'), GLOB_BRACE) as $f) { $r = $this->look('stFile', basename($f), file_get_contents($f)); $this->assertNotFalse($r['is']['fits'] ?? null, basename($f)); }
        $r = $this->look('bkFile', 'bank.csv', "Date,Description,Amount,Balance\n13/01/2026,Tea,-4.50,95.50\n02/02/2026,Sale,\"1,010.00\",1105.50\n"); $this->assertTrue($r['is']['fits']);
        $this->assertSame([['Rows', '2'], ['Dates', '2026-01-13 to 2026-02-02'], ['Sum of “Amount”', '1,005.50']], $r['facts'], 'the balance is never added up'); $this->assertSame($was, $count(), 'looking keeps nothing');
    }

    public function test_it_sees_what_excel_has_spoilt(): void
    {
        $r = $this->look('siFile', 's.csv', "Order number;SKU;Quantity;Total price;Sale date\n1.23E+11;MUG-1;1;5.00;03/04/2026\n02-1;MUG-1;1;5.00;05/04/2026\n02-1;MUG-1;1;5.00;05/04/2026\n02-2;#N/A;1;5.00;05/04/2026\n"); $t = $this->say($r);
        foreach (['1 long number(s) are spoilt by Excel (like 1.23E+11) in Order number', '1 line(s) are exactly the same', '1 cell(s) hold an Excel error', 'cannot be seen whether the day or the month'] as $x) $this->assertStringContainsString($x, $t); $this->assertFalse($r['checks'][0]['ok'], 'the worst comes first');
        $this->assertStringContainsString('mixed', $this->say($this->look('siFile', 's.csv', "Order number,SKU,Sale date\n1,A,13/04/2026\n2,B,04/13/2026\n")));
        $this->assertStringContainsString('no lines under them', $this->say($this->look('siFile', 's.csv', "Order number,SKU,Sale date\n"))); $this->assertStringContainsString('empty', $this->say($this->look('siFile', 's.csv', ' ')));
        $r = $this->look('siFile', 's.csv', mb_convert_encoding("Order number,Name,Total\n1,Zoë,£5.00\n", 'Windows-1252', 'UTF-8')); $this->assertSame('Zoë', $r['sheets'][0]['rows'][1][1]); $this->assertTrue($this->look('siFile', 'x.pdf', 'x')['skip']);
    }

    public function test_the_order_goes_to_the_company_the_paper_is_written_to(): void
    {
        $c = [(object) ['id' => 1, 'name' => 'Sample Leaves Limited'], (object) ['id' => 2, 'name' => 'Sample Limited'], (object) ['id' => 3, 'name' => 'Kettle House Ltd']]; $of = fn (string $b, string $t = '') => \App\Services\DocDesk::companyOf($c, $b, $t);
        $this->assertSame([1, 1, 2, 3, null, null, null, 3], [$of('SAMPLE LEAVES LIMITED'), $of('Sample Leaves Ltd.'), $of('Sample Ltd'), $of('Kettle House Limited, London'), $of('Leaves Limited'), $of('Somebody Else', 'Kettle House Ltd'), $of('', 'nothing'), $of('', 'Sold to Kettle House Limited')], 'exactly one of ours or none');
        $this->actingAs($this->owner); Context::set(1, $this->owner->id); $id = DB::table('cat_company_house')->insertGetId(RecordService::fillNotNull('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Sample Leaves Limited', 'registration_no' => '9', 'f_active' => 1]));
        $sup = DB::table('t_src_suppliers')->insertGetId(RecordService::fillNotNull('t_src_suppliers', ['fk_id_ent' => 1, 'supplier_code' => 'S-FL', 'supplier_name' => 'FL', 'f_active' => 1]));
        $po = DB::table('t_src_po')->insertGetId(RecordService::fillNotNull('t_src_po', ['fk_id_ent' => 1, 'po_code' => 'PO-FL', 'po_number' => 'PO-FL', 'po_date' => '2026-05-01', 'fk_id_supplier' => $sup, 'po_total' => 5, 'status' => 'DRAFT', 'f_active' => 1, 'fk_id_company_house' => $id]));
        $this->assertSame('Sample Leaves Limited', $this->getJson("/api/po/$po")->assertOk()->json('po.our_company')); $this->assertSame('Sample Leaves Limited', \App\Services\PoPdf::data(1, $po)['company']['name']);
    }
}
