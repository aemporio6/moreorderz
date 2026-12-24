<?php

namespace Tests\Feature;

use App\Services\CompaniesHouse;
use App\Services\DueEngine;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Owner 24-12 18:17: the right dates of a company come from the public register; each company has its own switch for its reminders. */
class CompaniesHouseTest extends TestCase
{
    private function page(string $name, string $status, string $acc = '30 September 2027', string $cs = '6 January 2028'): string
    {
        return "<html><script>var a='Next statement date 1 January 1999'</script><p class=\"heading-xlarge\">$name</p><dd class=\"text data\" id=\"company-status\"> $status </dd>" . ($status === 'Active' ? "<p>Next accounts made up to <strong>31 December 2026</strong>\n due by <strong>$acc</strong></p><p>Next statement date <strong>23 December 2027</strong> due by <strong>$cs</strong></p>" : '') . '<dd>Incorporated on</dd> <dd>5 December 2022</dd></html>';
    }
    private function co(string $name, ?string $no): int { return (int) DB::table('cat_company_house')->insertGetId(RecordService::fillNotNull('cat_company_house', ['fk_id_ent' => 1, 'company_name' => $name, 'registration_no' => $no, 'f_active' => 1, 'f_external' => 0, 'incorporate_date' => '2022-12-05', 'confirmation_statement_date' => '2026-11-22', 'file_return_date' => '2026-09-30'])); }

    public function test_the_register_puts_the_dates_right_and_closes_what_is_filed(): void
    {
        CompaniesHouse::$pause = 0; $a = $this->co('Alpha Limited', '1234567'); $b = $this->co('Beta Ltd', '19999991'); $c = $this->co('Gamma Ltd', '5555');
        Http::fake(['*01234567' => Http::response($this->page('ALPHA LIMITED', 'Active')), '*19999991' => Http::response($this->page('BETA LTD', 'Dissolved')), '*' => Http::response('', 404)]);
        DueEngine::run(1, '2026-12-24', ['cat_company_house']);
        $this->assertGreaterThan(0, DB::table('sys_due_items')->where('record_id', $a)->where('status', 'OVERDUE')->count(), 'the old date made it late');
        $r = CompaniesHouse::checkAll(1, '2026-12-24');
        $this->assertSame([2, 1, ['Beta Ltd'], []], [$r['checked'], $r['not'], $r['gone'], $r['late']]);
        $co = DB::table('cat_company_house')->where('id', $a)->first(); $this->assertSame(['2027-09-30', '2028-01-06'], [substr($co->file_return_date, 0, 10), substr($co->confirmation_statement_date, 0, 10)]);
        $s = DB::table('acc_company_settings')->where('fk_id_company', $a)->first(); $this->assertSame(['2027-12-23', 31, 12, 'Active'], [$s->cs_review_date, (int) $s->year_end_day, (int) $s->year_end_month, $s->ch_status]);
        $this->assertSame(0, DB::table('acc_obligations')->where('entity_id', $a)->whereIn('type_code', ['ACCOUNTS', 'CONF_STMT'])->where('f_done', 0)->where('due_date', '<', '2026-12-24')->count());
        DueEngine::run(1, '2026-12-24', ['cat_company_house']); $this->assertSame(0, DB::table('sys_due_items')->where('record_id', $a)->where('status', 'OVERDUE')->count());
        // dissolved: said, nothing switched off by itself
        $this->assertTrue(CompaniesHouse::on(1, $b)); $this->assertStringContainsString('No real registration number', (string) DB::table('acc_company_settings')->where('fk_id_company', $c)->value('ch_note'));
        $row = collect($this->actingAs($this->owner)->getJson('/api/compliance/companies?q=Beta')->assertOk()->json('rows'))->first(); $this->assertTrue($row['ch']['gone']);
    }

    public function test_the_switch_of_one_company_stops_its_reminders_and_brings_them_back(): void
    {
        $a = $this->co('Alpha Limited', '12345678'); $b = $this->co('Beta Ltd', '19999991'); DueEngine::run(1, '2026-12-24', ['cat_company_house']);
        $open = fn ($id) => DB::table('sys_due_items as i')->join('tasks as t', 't.id', '=', 'i.fk_id_task')->where('i.record_id', $id)->where('i.status', 'OVERDUE')->whereNotIn('t.status', ['DONE', 'APPROVED', 'CANCELLED'])->count();
        $this->assertGreaterThan(0, $open($a)); $n = $open($b);
        $this->actingAs($this->owner)->postJson('/api/compliance/reminders', ['companies' => [$a], 'on' => false])->assertOk();
        $this->assertSame([0, $n], [$open($a), $open($b)]); $this->assertSame('reminders switched off for this company', DB::table('sys_due_items')->where('record_id', $a)->value('done_how'));
        $this->assertSame(0, CompaniesHouse::near(1, '2026-12-24'));
        $this->postJson('/api/compliance/reminders', ['companies' => [$a], 'on' => true])->assertOk(); $this->assertTrue(CompaniesHouse::on(1, $a));
        $this->assertDatabaseHas('acc_company_settings', ['fk_id_company' => $a, 'f_tracked' => 1]);
        // near: one message for all
        DB::table('acc_company_settings')->where('fk_id_company', $a)->update(['ch_checked_at' => now(), 'ch_status' => 'Active', 'ch_cs_due' => '2026-12-31', 'ch_accounts_due' => '2027-09-30']);
        $this->assertGreaterThan(0, CompaniesHouse::near(1, '2026-12-24')); $this->assertStringContainsString('Alpha Limited: confirmation statement by 31 Dec (7 days)', (string) DB::table('tm_notifications')->where('user_id', $this->owner->id)->orderByDesc('id')->value('text'));
    }
}
