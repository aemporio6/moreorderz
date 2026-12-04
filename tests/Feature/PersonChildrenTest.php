<?php

namespace Tests\Feature;

use App\Services\Registry;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 04-12 17:43 (8.2b): every box of the Person or company form can be typed – the ones kept in the person's own tables are written there through their own forms. */
class PersonChildrenTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    public function test_no_box_of_the_person_form_is_blocked_and_each_is_saved_in_its_own_table(): void
    {
        $this->actingAs($this->owner);
        $def = collect(Registry::definition('party', 'OWNER')['sections'])->flatMap(fn ($s) => $s['fields'])->keyBy('name');
        foreach (['email', 'phone', 'address1', 'city', 'postcode', 'country', 'id_number', 'id_expiry', 'bank_account', 'start_date', 'salary', 'commission_pct', 'companies', 'shops'] as $k)
            $this->assertFalse($def[$k]['readonly'], "$k can be typed");

        $uk = $this->f('cat_country', ['country_name' => 'United Kingdom', 'iso_code' => 'GB', 'country_code' => 44, 'f_active' => 1]);
        $pk = $this->f('cat_country', ['country_name' => 'Pakistan', 'iso_code' => 'PK', 'country_code' => 92, 'f_active' => 1]);
        $co = $this->f('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Kids Trading Ltd']);
        $role = DB::table('cat_account_types')->value('id') ?: $this->f('cat_account_types', ['account_type_name' => 'Staff', 'f_active' => 1]);
        $res = RecordService::save('party', ['kind' => 'P', 'first_name' => 'Sara', 'last_name' => 'Box', 'nationality' => $pk, 'email' => 'sara.box@demo.test', 'phone' => '07700900123',
            'address1' => '1 High Street', 'city' => 'Leeds', 'postcode' => 'LS1 1AA', 'country' => $uk, 'start_date' => '2026-12-01', 'salary' => 1200, 'commission_pct' => 5, 'companies' => [$co], 'roles' => [$role]]);
        $id = (int) $res['id'];
        $this->assertSame('sara.box@demo.test', DB::table('t_account_emails')->where('fk_id_account', $id)->value('email'));
        $this->assertSame('07700900123', DB::table('t_account_mobiles')->where('fk_id_account', $id)->value('mobile_no'));
        $a = DB::table('t_account_addresses')->where('fk_id_account', $id)->first(); $this->assertSame('Leeds', $a->line3); $this->assertSame($uk, (int) $a->fk_id_country);
        $this->assertEquals(1200, DB::table('t_account_job_history')->where('fk_id_account', $id)->value('salary'));
        $this->assertSame(1, DB::table('t_account_company_houses')->where('fk_id_account', $id)->where('fk_company_house_id', $co)->where('f_active', 1)->count());
        $this->assertSame($pk, (int) DB::table('t_account')->where('id', $id)->value('current_nationality'));

        // the form shows them back; an edit changes the same row, never a second one
        $row = RecordService::get('party', $id);
        $this->assertSame('sara.box@demo.test', $row['email']); $this->assertSame('Leeds', $row['city']); $this->assertSame([(string) $co], $row['companies']);
        RecordService::save('party', ['email' => 'sara@demo.test', 'city' => 'York', 'companies' => []], $id);
        $this->assertSame(1, DB::table('t_account_emails')->where('fk_id_account', $id)->count());
        $this->assertSame('sara@demo.test', DB::table('t_account_emails')->where('fk_id_account', $id)->value('email'));
        $this->assertSame('York', DB::table('t_account_addresses')->where('fk_id_account', $id)->value('line3'));
        $this->assertSame(0, DB::table('t_account_company_houses')->where('fk_id_account', $id)->where('f_active', 1)->count(), 'taken off the list – switched off, not deleted');
        $this->assertSame(1, DB::table('t_account_company_houses')->where('fk_id_account', $id)->count());
    }

    public function test_a_country_is_shown_by_its_name_never_by_its_dialling_code(): void
    {
        $this->actingAs($this->owner);
        $this->f('cat_country', ['country_name' => 'United Kingdom', 'iso_code' => 'GB', 'country_code' => 44, 'f_active' => 1]);
        $this->assertSame('country_name', Registry::labelColumn('cat_country'));
        $opts = $this->getJson('/api/options/party/nationality?q=United')->json();
        $this->assertStringContainsString('United Kingdom (GB)', json_encode($opts));
        $this->assertStringNotContainsString('"44"', json_encode(collect($opts)->pluck('label')->all() ?: $opts));
    }
}
