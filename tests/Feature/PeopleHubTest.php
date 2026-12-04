<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 04-12 17:43 (8.2c): People & Accounts – All · Persons · Contact companies · Companies · Accounts with counts; a company's own page. Reads only. */
class PeopleHubTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    public function test_the_bar_counts_each_kind_from_its_own_list(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $pf = (string) RecordService::formOfTable('t_account');
        $before = $this->getJson('/api/people-hub')->assertOk()->json();
        $tab = fn ($d, $k) => collect($d['tabs'])->firstWhere('key', $k);
        $p = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => 'PH1', 'first_name' => 'Hub', 'l_party_type' => 'P', 'f_active' => 1]);
        $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => 'PH2', 'first_name' => 'Hub Co', 'l_party_type' => 'C', 'f_active' => 1]);
        $this->f('t_account_banks', ['fk_id_account' => $p, 'account_no' => '11112222', 'f_active' => 1]);
        $audit = DB::table('sys_audit_log')->count();
        $d = $this->getJson('/api/people-hub')->assertOk()->json();
        $this->assertSame(['all', 'persons', 'contacts', 'companies', 'accounts'], array_column($d['tabs'], 'key'));
        $this->assertSame($tab($before, 'all')['count'] + 2, $tab($d, 'all')['count']);
        $this->assertSame($tab($before, 'persons')['count'] + 1, $tab($d, 'persons')['count']);
        $this->assertSame($tab($before, 'contacts')['count'] + 1, $tab($d, 'contacts')['count']);
        $this->assertSame("#/list/{$d['person_form']}?f[l_party_type]==P", $tab($d, 'persons')['url']);
        $bank = collect($d['accounts'])->firstWhere('table', 't_account_banks');
        $this->assertSame(collect($before['accounts'])->firstWhere('table', 't_account_banks')['count'] + 1, $bank['count']);
        $this->assertNotSame($pf, $bank['form'], 'Bank accounts open their own list, not the person form');
        $this->assertSame(array_sum(array_column($d['accounts'], 'count')), $tab($d, 'accounts')['count']);
        $this->assertSame($audit, DB::table('sys_audit_log')->count(), 'reads only');
        // the Persons tab's own list holds only persons
        $rows = $this->getJson("/api/list/$pf?per_page=250&filter[l_party_type]==P")->assertOk()->json('total');
        $this->assertSame($tab($d, 'persons')['count'], $rows);
    }

    public function test_a_company_opens_with_its_directors_banks_shops_and_brands(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $dir = $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => '016', 'first_name' => 'Dina', 'sur_name' => 'Director', 'f_active' => 1]);
        $co = $this->f('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Hub Trading Ltd', 'company_code' => '016-C1', 'fk_director_1' => $dir, 'director_1_share' => 60]);
        $this->f('t_account_banks', ['fk_id_account' => $dir, 'fk_id_company_house' => $co, 'bank_code' => '016-C1-HSBC1', 'account_no' => '99998888', 'f_active' => 1]);
        $this->f('t_account_banks', ['fk_id_account' => $dir, 'bank_code' => '016-HSBC1', 'account_no' => '77776666', 'f_active' => 1]);      // his own – not the company's
        $this->f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '93', 'shop_name' => 'Hub shop', 'iso_branch' => 'HB93', 'f_active' => 1, 'fk_id_marketplace' => 1, 'fk_id_company' => $co]);
        $this->f('cat_brands', ['fk_id_ent' => 1, 'brand_name' => 'HUBBRAND', 'fk_id_company_house' => $co, 'f_active' => 1]);
        $d = $this->getJson("/api/companies/$co/hub")->assertOk()->json();
        $this->assertSame('Hub Trading Ltd', $d['company']['name']);
        $this->assertEquals([['Dina Director', 60]], array_map(fn ($x) => [$x['name'], $x['share']], $d['directors']));
        $this->assertSame(['016-C1-HSBC1'], array_column($d['banks'], 'code'), 'only the company\'s bank accounts');
        $this->assertSame(['93 Hub shop'], array_column($d['shops'], 'name'));
        $this->assertSame(['HUBBRAND'], array_column($d['brands'], 'name'));
        $this->getJson('/api/companies/999999/hub')->assertNotFound();
        $js = (string) file_get_contents(public_path('app/app.js'));
        $this->assertStringContainsString('id="pplBar"', $js); $this->assertStringContainsString("companyCard(id)", $js);
    }
}
