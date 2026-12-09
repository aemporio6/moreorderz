<?php

namespace Tests\Feature;

use App\Services\FinanceArea;
use App\Services\InventoryHub;
use App\Services\MoneyService as Money;
use App\Services\Perm;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 13.1c: the person limits (bank accounts, partners, whose stock) hold in the older screens that read the tables themselves. */
class PersonLimitsOldReportsTest extends TestCase
{
    public function test_bank_partner_and_stock_owner_limits_in_the_older_screens(): void
    {
        $b1 = Money::createBank(1, ['bank_name' => 'Bank A', 'account_label' => 'Main', 'currency' => 'GBP', 'opening_balance' => 100, 'opening_date' => date('Y-m-01')]);
        $b2 = Money::createBank(1, ['bank_name' => 'Bank B', 'account_label' => 'Second', 'currency' => 'GBP', 'opening_balance' => 250, 'opening_date' => date('Y-m-01')]);
        $acc = fn (string $n) => (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => $n, 'sur_name' => 'Owner', 'f_active' => 1]));
        $oa = $acc('Alpha'); $ob = $acc('Beta');
        $prod = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'PL-1', 'product_name_vendor' => 'Limit thing', 'f_active' => 1]));
        foreach ([$oa, $ob] as $o) DB::table('fin_lots')->insert(RecordService::fillNotNull('fin_lots', ['company_id' => 1, 'fk_id_product' => $prod, 'fk_id_owner' => $o, 'lot_code' => 'L-' . $o, 'unit_cost_gbp' => 2]));

        $mgr = $this->makeUser('MANAGER'); $this->actingAs($this->owner);
        $this->postJson("/api/access/person/{$mgr->id}/scope", ['kind' => 'BANK', 'ids' => [$b2]])->assertOk();
        $this->postJson("/api/access/person/{$mgr->id}/scope", ['kind' => 'PARTNER', 'ids' => [$oa]])->assertOk();
        $this->postJson("/api/access/person/{$mgr->id}/scope", ['kind' => 'STOCK_OWNER', 'ids' => [$oa]])->assertOk();
        Perm::flush();

        $all = FinanceArea::home(1); $this->assertGreaterThanOrEqual(350.0, (float) $all['bank_as_of'], 'the Owner sees every bank');
        $u = \App\Models\User::find($mgr->id); $this->actingAs($u); Perm::flush();
        $this->assertSame(250.0, (float) FinanceArea::home(1)['bank_as_of'], 'his bank figure counts only his bank account');
        $this->assertNotSame(403, $this->getJson("/api/partners/$oa")->status(), 'his own partner is not refused');
        $this->getJson("/api/partners/$ob")->assertStatus(403)->assertJsonPath('message', 'This partner is not on your access card.');
        $owners = array_column(json_decode(json_encode(InventoryHub::filters(1, $u)['owners']), true), 'id');
        $this->assertSame([$oa], $owners, 'only the stock owners on his card');
    }
}
