<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Owner 04-12 17:55 (8.2g): a person's page showed everybody's mobiles / banks, and lists were in the order they were typed in.
 * Now a form without a person box follows its own person (the record itself, the investor, Director 1); people, companies, shops and
 * every central list open A→Z / 0→9 (001, 002, 010 – not 1, 10, 2), with "Sort by"; orders and sales stay newest first.
 */
class OrderEverywhereTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function opts(string $form, string $field, array $parents): array { return $this->getJson("/api/options/$form/$field?" . http_build_query(['parent' => $parents]))->assertOk()->json(); }

    public function test_a_persons_own_lists_show_only_his_rows(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $me = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => 'OE1', 'first_name' => 'Asma', 'f_active' => 1]);
        $other = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => 'OE2', 'first_name' => 'Bilal', 'f_active' => 1]);
        $m10 = $this->f('t_account_mobiles', ['fk_id_account' => $me, 'mobile_no' => '07000 000010', 'f_active' => 1]);
        $m2 = $this->f('t_account_mobiles', ['fk_id_account' => $me, 'mobile_no' => '07000 000002', 'f_active' => 1]);
        $this->f('t_account_mobiles', ['fk_id_account' => $other, 'mobile_no' => '07999 999999', 'f_active' => 1]);
        $form = (string) RecordService::formOfTable('t_account');
        $field = collect(\App\Services\Registry::fields($form))->first(fn ($f) => $f['source'] === 'own:t_account_mobiles')['field_name'];

        $o = $this->opts($form, $field, ['__record' => $me])['options'];
        $this->assertEqualsCanonicalizing([(string) $m10, (string) $m2], array_column($o, 0), 'only his own mobiles – never another person\'s');
        $this->assertSame((string) $m2, $o[0][0], 'A→Z, numbers as numbers');
        $new = $this->opts($form, $field, []);
        $this->assertSame([], $new['options'], 'a person not saved yet has no mobiles to choose – not everybody\'s');
        $this->assertStringContainsString('Save first', $new['hint']);

        $inv = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => 'OE3', 'first_name' => 'Investor', 'f_active' => 1]);
        $b = $this->f('t_account_banks', ['fk_id_account' => $inv, 'account_no' => '12345678', 'f_active' => 1]);
        $this->f('t_account_banks', ['fk_id_account' => $other, 'account_no' => '87654321', 'f_active' => 1]);
        $wf = (string) RecordService::formOfTable('fin_withdrawals');
        if ($wf !== '' && collect(\App\Services\Registry::fields($wf))->contains('field_name', 'fk_id_pay_to_bank')) {
            $this->assertSame([(string) $b], array_column($this->opts($wf, 'fk_id_pay_to_bank', ['investor_id' => $inv])['options'], 0), 'a withdrawal pays to that investor\'s own banks only');
            $this->assertSame([], $this->opts($wf, 'fk_id_pay_to_bank', [])['options']);
        }
    }

    public function test_lists_open_a_to_z_with_codes_as_numbers_and_sort_by(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        foreach (['010', '002', '1', '001', '', 'ADMIN-001'] as $i => $c) $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => $c === '' ? null : $c, 'first_name' => 'Ord' . $i, 'f_active' => 1]);
        $form = (string) RecordService::formOfTable('t_account');
        $d = $this->getJson("/api/list/$form?per_page=250&q=Ord")->assertOk()->json();
        $this->assertSame(['account_code', 'asc'], [$d['sort'], $d['dir']], 'people open by their code');
        $codes = array_map(fn ($r) => (string) ($r['account_code'] ?? ''), $d['rows']);
        $this->assertSame(['001', '1', '002', '010', 'ADMIN-001', ''], $codes, '0→9 as numbers, a word after, empty last');
        $z = $this->getJson("/api/list/$form?per_page=250&q=Ord&sort=first_name&dir=desc")->assertOk()->json();
        $this->assertSame('Ord5', $z['rows'][0]['first_name'], 'Sort by: any column, either way');

        $po = (string) RecordService::formOfTable('t_src_po');
        if ($po !== '') { $p = $this->getJson("/api/list/$po")->assertOk()->json(); $this->assertSame('desc', $p['dir'], 'what happens over time stays newest first'); }

        $js = (string) file_get_contents(public_path('app/app.js'));
        $this->assertStringContainsString('id="lSort"', $js); $this->assertStringContainsString('if (id) p.__record = id;', $js); $this->assertStringContainsString('id="cuSort"', $js);
    }

    public function test_customers_open_a_to_z(): void
    {
        $this->actingAs($this->owner);
        $shop = $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '91', 'shop_name' => 'OE shop', 'iso_branch' => 'OE91', 'f_active' => 1, 'fk_id_marketplace' => 1]);
        foreach (['Zoe Last', 'Adam First'] as $i => $n) { $c = $this->f('crm_customers', ['fk_id_ent' => 1, 'display_name' => $n, 'buyer_ref' => 'oe' . $i]);
            foreach (range(0, $i ? 0 : 2) as $k) $this->f('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $shop, 'fk_id_marketplace' => 1, 'order_no' => "OE-$i-$k", 'sku' => 'OE', 'sale_source' => 'active', 'status' => 'Confirmed', 'd_order' => date('Y-m-d'), 'qty' => 1, 'total_amount' => 10, 'total_amount_gbp' => 10, 'fk_id_customer' => $c]); }
        $this->assertSame(['Adam First', 'Zoe Last'], array_column($this->getJson('/api/customers')->assertOk()->json('rows'), 'name'));
        $this->assertSame('Zoe Last', $this->getJson('/api/customers?sort=best')->json('rows.0.name'), 'best buyers first by choice');
    }
}
