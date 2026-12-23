<?php

namespace Tests\Feature;

use App\Services\MailIntake;
use App\Services\PartnerCapital;
use App\Services\PartnerCourier;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 23-12 18:06: the courier account from the mailbox (found / likely / not found), a closed month with its balances, and what a marketplace says. All names and figures here are made up. */
class PartnerCourierPeriodsTest extends TestCase
{
    private function go(string $w, array $d = [], ?int $id = null) { return $this->postJson("/api/partner-capital/people/do/$w" . ($id ? "/$id" : ''), $d); }
    private function mail(string $id, string $subject, string $text, string $at): array { return ['id' => $id, 'thread' => $id, 'headers' => ['from' => 'Parcel2Go.com <info@mail.parcel2go.com>', 'subject' => $subject], 'labels' => [], 'date' => $at, 'text' => $text, 'files' => []]; }
    private function world(): int
    {
        $this->actingAs($this->owner); $a = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Alpha', 'sur_name' => 'Test', 'f_active' => 1]));
        $v = $this->postJson('/api/partner-capital/venture', ['name' => 'Shops', 'start' => '2025-12-31'])->assertOk()->json('id');
        $this->postJson('/api/partner-capital/event', ['venture_id' => $v, 'party_id' => $a, 'kind' => 'OPEN', 'date' => '2025-12-31', 'amount' => 300, 'source' => 'SNAPSHOT'])->assertOk();
        $this->postJson('/api/partner-capital/event', ['venture_id' => $v, 'kind' => 'PROFIT', 'date' => '2026-03-10', 'amount' => 50, 'source' => 'REPORT'])->assertOk();
        return $v;
    }

    public function test_the_courier_account_says_what_was_found_and_what_not(): void
    {
        $v = $this->world(); $name = 'TestMart'; $mp = (int) DB::table('cat_marketplaces')->insertGetId(RecordService::fillNotNull('cat_marketplaces', ['marketplace_short' => 'TM', 'marketplace_descr' => 'TestMart Shop', 'f_active' => 1])); $this->go('figure', ['account' => $name, 'month' => '2026-03', 'profit' => 5])->assertOk(); $shop = (int) DB::table('t_branches')->insertGetId(RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'shop_no' => '7T1', 'shop_name' => 'Couriertest store', 'iso_branch' => 'T71', 'f_active' => 1, 'fk_id_marketplace' => $mp]));
        DB::table('t_sales')->insert(RecordService::fillNotNull('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'order_no' => 'T-1', 'd_order' => '2026-03-04', 'ship_to_postcode' => 'zz1 1zz', 'qty' => 1]));
        $box = [$this->mail('m1', 'Parcel2Go.com Order Confirmation - invoice #90000001', 'Total Parcels: 2 Parcels. protected up to £50.00. Order Reference: P2G100000001 A B 1 Road ZZ1 1ZZ Order Reference: P2G100000002 C D 2 Road YY2 2YY thanks', '2026-03-05 10:00:00'),
            $this->mail('m2', 'Parcel2Go.com Order Confirmation - invoice #90000002', 'Total Parcels: 12 Parcels', '2026-03-09 10:00:00'), $this->mail('m3', 'PrePay Confirmation', 'topped up with £100.00', '2026-03-05 09:00:00'), $this->mail('m4', 'Your Parcel Is on Its Way confirmation', 'x', '2026-03-05 09:00:00')];
        MailIntake::$adapter = new class($box) { public int $n = 0; public function __construct(public array $box) {} public function ids(string $q, int $max): array { return array_column($this->box, 'id'); } public function message(string $id): array { $this->n++; return collect($this->box)->firstWhere('id', $id); } };
        try { $this->assertSame(3, $this->go('courier-read', ['from' => '2026-01-01'])->assertOk()->json('new')); $this->assertSame(0, $this->go('courier-read', ['from' => '2026-01-01'])->json('new')); $this->assertSame(4, MailIntake::$adapter->n, 'an e-mail is read once'); } finally { MailIntake::$adapter = null; }
        foreach ([['2026-02', 5, 'Evri'], ['2026-03', 10, 'Evri'], ['2026-03', 3, 'Royal Mail']] as [$m, $n, $c]) $this->go('cost', ['venture_id' => $v, 'item' => 'Postage', 'type' => 'Shipping & 3PL', 'amount' => $n * 2.3, 'from' => $m, 'account' => $name, 'units' => $n, 'courier' => $c])->assertOk();
        $r = $this->getJson('/api/partner-capital/courier')->assertOk()->json(); $this->assertSame(['2026-01-01', '2026-03-05', '2026-03-09'], [$r['read_from'], $r['first'], $r['last']]);
        $o = collect($r['mails'])->firstWhere('ref', '90000001'); $this->assertSame([2, 2, null], [$o['parcels'], $o['listed'], $o['amount']], 'the cover is not a price'); $this->assertSame(1, $o['split'][$name]); $this->assertSame(10000, collect($r['mails'])->firstWhere('kind', 'TOPUP')['amount']);
        $this->assertStringNotContainsString('ZZ1', json_encode(DB::table('pc_courier_mails')->get()), 'no buyer address is kept');
        $by = collect($r['need'])->mapWithKeys(fn ($n) => [$n['month'] . $n['courier'] => [$n['found'], $n['likely'], $n['missing']]])->all();
        $this->assertSame(['2026-02Evri' => [0, 0, 5], '2026-03Evri' => [1, 9, 0], '2026-03Royal Mail' => [0, 0, 3]], $by);
        $this->go('cost', ['venture_id' => $v, 'item' => 'Marketplace label', 'amount' => 25.2, 'from' => '2026-03', 'account' => $name, 'units' => 10, 'courier' => 'TestMart label', 'source' => 'REPORT', 'state' => 'COUNTED', 'paid_by' => 'CUSTOMER', 'customer' => 39.9])->assertOk();
        $n = collect($this->getJson('/api/partner-capital/courier')->json('need')); $x = $n->firstWhere('source', 'REPORT'); $this->assertSame([10, 0, 'CUSTOMER', 1470], [$x['found'], $x['missing'], $x['paid_by'], $x['net']], 'the payout report is its proof');
        $this->assertSame([1, 9], [$n->where('month', '2026-03')->firstWhere('courier', 'Evri')['found'], $n->where('month', '2026-03')->firstWhere('courier', 'Evri')['likely']], 'and it takes nothing from the e-mails');
        $this->go('courier-account', ['ids' => [], 'account' => $name])->assertStatus(422); $this->go('courier-account', ['ids' => [collect($r['mails'])->firstWhere('parcels', 12)['id']], 'account' => $name])->assertOk();
        $this->assertSame(10, collect($this->getJson('/api/partner-capital/courier')->json('need'))->where('month', '2026-03')->where('courier', 'Evri')->first()['found']);
        $this->assertSame([null, null], MailIntake::money('your parcels are confirmed and protected up to £175.00.')); $this->assertSame([12.5, 'GBP'], MailIntake::money('protected up to £175.00. Paid £12.50'));
        // the price of a parcel: from a month on, worked out again, hand and real prices stay
        foreach ([['2026-06', 4, 'CALC', 9.2], ['2026-07', 10, 'CALC', 23], ['2026-07', 3, 'INVOICE', 6.72]] as [$m, $n, $s, $a]) $this->go('cost', ['venture_id' => $v, 'item' => "P $m $s", 'amount' => $a, 'from' => $m, 'account' => $name, 'units' => $n, 'courier' => 'DPD', 'source' => $s, 'paid_by' => 'US', 'customer' => 1.5])->assertOk();
        $amt = fn () => DB::table('pc_costs')->where('courier', 'DPD')->whereNull('out_at')->orderBy('item')->pluck('amount_p')->map(fn ($x) => (int) $x)->all(); $this->go('courier-price', ['courier' => 'DPD', 'price' => 0, 'from' => '2026-07'])->assertStatus(422);
        $this->assertSame([1, 2300, 2790], array_values(array_intersect_key($this->go('courier-price', ['courier' => 'DPD', 'price' => 2.79, 'from' => '2026-07'])->assertOk()->json(), ['lines' => 1, 'was' => 1, 'is' => 1]))); $this->assertSame([920, 2790, 672], $amt());
        $this->go('courier-price', ['courier' => 'DPD', 'price' => 3, 'from' => '2026-01'])->assertOk(); $this->assertSame([1200, 2790, 672], $amt(), 'an earlier price does not reach past the later one'); $this->go('courier-price', ['courier' => 'DPD', 'price' => 5, 'from' => '2026-07', 'account' => 'Other shop'])->assertOk()->assertJson(['lines' => 0]);
        $this->go('courier-line', ['ids' => [], 'price' => 4])->assertStatus(422); $this->go('courier-line', ['ids' => [DB::table('pc_costs')->where('item', 'P 2026-07 CALC')->whereNull('out_at')->value('id')], 'price' => 4])->assertOk(); $this->go('courier-price', ['courier' => 'DPD', 'price' => 2, 'from' => '2026-07'])->assertOk()->assertJson(['lines' => 0]); $this->assertSame([1200, 4000, 672], $amt());
        $this->assertSame(150, (int) DB::table('pc_costs')->where('item', 'P 2026-07 CALC')->whereNull('out_at')->value('customer_p'), 'the rest of the line stays'); DB::table('pc_costs')->where('courier', 'DPD')->update(['out_at' => now()]);
        // the courier's own export: real price, VAT, the month of the order; loaded twice = once; a broken file loads nothing
        DB::table('t_sales')->insert(RecordService::fillNotNull('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'order_no' => 'T-2', 'd_order' => '2026-04-30', 'ship_to_postcode' => 'XX3 3XX', 'qty' => 1])); $this->go('cost', ['venture_id' => $v, 'item' => 'Postage', 'amount' => 2.3, 'from' => '2026-04', 'account' => $name, 'units' => 2, 'courier' => 'Evri'])->assertOk();
        $csv = "Email,InvoiceNumber,DeliveryPostcode,Date,ServiceName,Parcels,NetAmount,VatAmount\nBox@Two.test,TX-1,XX3 3XX,1/5/2026,Evri ParcelShop,1,2.24,0.45\nBox@Two.test,TX-1,QQ1 1QQ,1/5/2026,Evri ParcelShop,1,2.3,0.46\nBox@Two.test,TX-2,QQ1 1QQ,2/5/2026,Pre Payment,0,100,0\n";
        $up = fn ($t) => $this->post('/api/partner-capital/courier/file', ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('e.csv', $t)], ['Accept' => 'application/json']);
        $x = $up($csv)->assertOk()->json(); $this->assertSame([2, 3, 2, 454, 91], [$x['new'], $x['rows'], $x['labels'], $x['net'], $x['vat']]); $this->assertSame(0, $up($csv)->assertOk()->json('new')); $up("a,b\n1,2\n")->assertStatus(422); $up(str_replace('2/5/2026', 'soon', str_replace('TX-', 'TY-', $csv)))->assertStatus(422);
        $r = $this->getJson('/api/partner-capital/courier')->json(); $this->assertSame([1, 0, 1], array_values(array_intersect_key(collect($r['need'])->firstWhere('month', '2026-04'), ['found' => 1, 'likely' => 1, 'missing' => 1])), 'a label of 1 May for an order of 30 April counts for April');
        $this->assertSame(['box@two.test'], array_values(array_filter($r['boxes'], fn ($b) => $b === 'box@two.test'))); $this->assertStringNotContainsString('QQ1', json_encode(DB::table('pc_courier_mails')->get()));
        $this->actingAs($this->makeUser('VA')); $this->getJson('/api/partner-capital/courier')->assertStatus(403); $this->getJson('/api/partner-capital/periods')->assertStatus(403);
    }

    public function test_a_closed_month_keeps_its_balances_and_cannot_be_changed(): void
    {
        $v = $this->world(); $c = $this->go('cost', ['venture_id' => $v, 'item' => 'Rent', 'amount' => 10, 'from' => '2026-02', 'state' => 'ADD'])->assertOk()->json('id');
        $this->go('close', ['month' => '2026-03'])->assertStatus(422); $this->go('book')->assertOk(); $this->assertSame(34000, $this->go('close-preview', ['month' => '2026-03'])->assertOk()->json('total'));
        $id = $this->go('close', ['month' => '2026-03'])->assertOk()->json('id'); $this->assertSame('2026-03', $this->getJson('/api/partner-capital/people')->json('closed'));
        $this->go('cost', ['venture_id' => $v, 'item' => 'Late', 'amount' => 1, 'from' => '2026-03'])->assertStatus(422); $this->go('out-cost', ['why' => 'x'], $c)->assertStatus(422); $this->go('figure', ['account' => 'Shop T', 'month' => '2026-01', 'profit' => 1])->assertStatus(422);
        $this->postJson('/api/partner-capital/event', ['venture_id' => $v, 'kind' => 'PROFIT', 'date' => '2026-02-01', 'amount' => 5, 'source' => 'REPORT'])->assertStatus(422);
        $e = (int) DB::table('pc_events')->where('kind', 'PROFIT')->value('id'); $this->postJson("/api/partner-capital/event/$e/reverse", ['why' => 'x'])->assertStatus(422);
        $this->postJson('/api/partner-capital/event', ['venture_id' => $v, 'kind' => 'PROFIT', 'date' => '2026-04-01', 'amount' => 5, 'source' => 'REPORT'])->assertOk(); $this->assertTrue($this->getJson('/api/partner-capital/periods')->assertOk()->json('rows.0.same'), 'April does not touch March');
        DB::table('pc_events')->where('id', $e)->update(['amount_p' => 5100]); $this->assertFalse($this->getJson('/api/partner-capital/periods')->json('rows.0.same'), 'a change behind the closing is seen');
        $this->actingAs($this->makeUser('FINANCE')); $this->go('open', ['why' => 'x'], $id)->assertStatus(403); $this->actingAs($this->owner); $this->go('open', ['why' => ''], $id)->assertStatus(422); $this->go('open', ['why' => 'a bill came late'], $id)->assertOk();
        $this->go('cost', ['venture_id' => $v, 'item' => 'Late', 'amount' => 1, 'from' => '2026-03'])->assertOk();
        $this->go('check', ['account' => 'Shop T', 'date' => '2026-03-31'])->assertStatus(422); $this->go('check', ['account' => 'Shop T', 'date' => '2026-03-31', 'money' => 12.34])->assertOk(); $this->assertSame(1234, $this->getJson('/api/partner-capital/people')->json('checks.0.money_p'));
    }
}
