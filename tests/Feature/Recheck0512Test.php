<?php

namespace Tests\Feature;

use App\Services\Registry;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Recheck 05-12 of what was built since the 04-12 deep audit – each found mistake, fixed at its source. */
class Recheck0512Test extends TestCase
{
    public function test_a_list_never_shows_a_bare_number_for_a_link_the_bank_list_company(): void
    {
        $this->actingAs($this->owner); $f = fn ($t, $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $p = $f('t_account', ['fk_id_ent' => 1, 'first_name' => 'Rafi', 'sur_name' => 'Link', 'f_active' => 1]);
        $house = $f('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Rafi Trading Ltd', 'registration_no' => '0991', 'fk_director_1' => $p, 'f_active' => 1]);
        $link = $f('t_account_company_houses', ['fk_id_account' => $p, 'fk_company_house_id' => $house, 'f_active' => 1]);
        $b1 = $f('t_account_banks', ['fk_id_account' => $p, 'fk_id_company' => $link, 'f_active' => 1]);
        $b2 = $f('t_account_banks', ['fk_id_account' => $p, 'fk_id_company' => 987654, 'f_active' => 1]);
        $rows = collect(RecordService::list('t_account_bank', ['per_page' => 500])['rows'])->keyBy('id');
        $this->assertSame('Rafi Trading Ltd · 0991', $rows[$b1]['fk_id_company__label'], 'the company, not "' . $link . '"');
        $this->assertSame('No longer in the list', $rows[$b2]['fk_id_company__label']);
        // every list label rule is valid SQL
        foreach (Registry::LABELS as $t => $expr) if (\Illuminate\Support\Facades\Schema::hasTable($t)) DB::table($t . ' as t')->selectRaw("$expr as l")->limit(1)->get();
        $this->assertTrue(true);
    }

    public function test_the_weekly_report_and_task_dashboard_are_not_offered_to_whom_they_refuse(): void
    {
        $routes = fn ($u) => collect($this->actingAs($u)->getJson('/api/boot')->json('menu'))->flatMap(fn ($s) => collect($s['items'])->pluck('route'))->all();
        $va = $routes($this->makeUser('VA'));
        $this->assertNotContains('#/tasks?scope=weekly', $va); $this->assertNotContains('#/tasks?scope=dashboard', $va);
        $this->actingAs($this->makeUser('VA'))->getJson('/api/tasks/weekly')->assertForbidden();      // the door stays shut
        $this->assertContains('#/tasks?scope=weekly', $routes($this->makeUser('MANAGER')));
        $js = (string) file_get_contents(public_path('app/app.js'));
        $this->assertStringContainsString("id=\"tdNew\"", $js, 'the task dashboard adds a task');
        $this->assertStringContainsString("PHUB = { at: Date.now(), d: { forms: [], accounts: [] } }", $js, 'a refused people bar is asked once');
    }

    public function test_batch2_refused_pages_say_so_and_ask_knows_a_shop_by_its_code(): void
    {
        $m = $this->makeUser('MANAGER');
        foreach (['security', 'exports', 'backups'] as $x) $this->actingAs($m)->getJson("/api/$x")->assertForbidden()->assertJsonPath('message', "This is the Owner's own screen.");
        $js = (string) file_get_contents(public_path('app/app.js'));
        $this->assertStringContainsString("'Not on your access card'", $js, 'a refused page no longer leaves the previous screen standing');
        $this->actingAs($this->owner); \App\Services\Context::set(1, $this->owner->id);
        $b = DB::table('t_branches')->where('fk_id_ent', 1)->whereNotNull('iso_branch')->where('iso_branch', '<>', '')->first();
        if ($b) $this->assertSame([(int) $b->id], array_keys(\App\Services\Ask::shops('health of ' . $b->iso_branch, 1)));
        foreach (['#/security' => 'Logins', '#/exports' => 'Files today', '#/person-codes' => 'Used twice now'] as $r => $l) $this->assertTrue(\App\Services\Why::find($r, $l)['specific'], "$r $l has its why");
    }

    public function test_batch3_the_shop_quantity_check_counts_stock_in_two_queries_with_the_same_answer(): void
    {
        $this->actingAs($this->owner); \App\Services\Context::set(1, $this->owner->id);
        $ids = DB::table('t_product_vendors')->limit(40)->pluck('id')->map(fn ($x) => (int) $x)->all();
        $plain = array_map(fn ($id) => \App\Services\StockService::available($id), $ids);
        \App\Services\StockService::preloadAvailable($ids); $n = 0; DB::listen(function () use (&$n) { $n++; });
        $fast = array_map(fn ($id) => \App\Services\StockService::available($id), $ids);
        $this->assertSame($plain, $fast, 'the same units'); $this->assertSame(0, $n, 'no query per product');
        \App\Services\StockService::preloadAvailable(null);
        $a = \App\Services\ShopStockCheck::rows(1, $this->owner); $this->assertArrayHasKey('totals', $a);
        $q = 0; DB::listen(function () use (&$q) { $q++; }); \App\Services\ShopStockCheck::rows(1, $this->owner);
        $this->assertLessThan(40, $q, 'a handful of queries, not two per listing');
    }
}
