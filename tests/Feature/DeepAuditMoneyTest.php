<?php

namespace Tests\Feature;

use App\Services\Registry;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Deep audit 04-12 (Money): the Company box of the finance forms is the workspace; a day's exchange rate typed again corrects it; a shop is headed by code and name. */
class DeepAuditMoneyTest extends TestCase
{
    public function test_finance_company_box_fx_correction_and_shop_title(): void
    {
        $this->actingAs($this->owner);
        $this->assertSame(0, DB::table('sys_registry')->where('column_name', 'company_id')->where('table_name', 'like', 'fin\_%')->where('source', 'table:cat_company_house')->count());
        $f = collect(Registry::fields('fin_bank_account'))->firstWhere('column_name', 'company_id');
        $this->assertSame('table:t_enterprise', $f['source']); $this->assertSame(1, (int) Registry::defaultValue($f, ['ent' => 1]));
        $a = RecordService::save('fin_fx_rate', ['rate_date' => '2031-03-04', 'currency' => 'CNY', 'rate_to_gbp' => 0.11, 'source' => 'MANUAL']);
        $b = RecordService::save('fin_fx_rate', ['rate_date' => '2031-03-04', 'currency' => 'CNY', 'rate_to_gbp' => 0.12, 'source' => 'MANUAL']);
        $this->assertFalse($b['created']); $this->assertStringContainsString('was changed from 0.11 to 0.12', $b['note']);
        $this->assertSame(1, DB::table('fin_fx_rates')->where('rate_date', '2031-03-04')->where('currency', 'CNY')->count());
        $this->assertEqualsWithDelta(0.12, (float) DB::table('fin_fx_rates')->where('rate_date', '2031-03-04')->where('currency', 'CNY')->value('rate_to_gbp'), 0.000001);
        $s = (int) DB::table('t_branches')->insertGetId(RecordService::fillNotNull('t_branches', ['fk_id_ent' => 1, 'f_active' => 1, 'iso_branch' => 'AU9', 'shop_name' => 'Audit Shop']));
        $this->assertSame('AU9 · Audit Shop', $this->getJson("/api/page/shop/$s")->assertOk()->json('title'));
    }
}
