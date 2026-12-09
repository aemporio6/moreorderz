<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 02:34: Returns, Orders to dispatch, Supplier payment schedule and Shop month file on the one filter engine. */
class MoreScreensFiltersTest extends TestCase
{
    public function test_the_four_screens_answer_with_their_filters(): void
    {
        $this->actingAs($this->owner);
        foreach (['/api/returns', '/api/orders', '/api/supplier-schedule?status=ALL', '/api/shop-month'] as $u) {
            $d = $this->getJson($u)->assertOk()->json();
            $this->assertArrayHasKey('filters', $d, $u);
            foreach ($d['filters'] as $f) { $this->assertNotEmpty($f['label']); foreach ($f['options'] as $o) $this->assertCount(3, $o); }
        }
        $this->getJson('/api/returns?q=nothing-like-this-zz')->assertOk()->assertJsonCount(0, 'rows');
        $this->getJson('/api/orders?q=nothing-like-this-zz')->assertOk()->assertJsonCount(0, 'rows')->assertJsonPath('counts.to_pick', 0);
    }

    public function test_dropdown_audit_reads_every_dropdown_and_changes_nothing(): void
    {
        $before = \Illuminate\Support\Facades\DB::table('sys_field_options')->count();
        $r = \App\Services\DropdownAudit::run();
        $this->assertGreaterThan(1000, $r['dropdowns']);
        foreach (['thin', 'binary_ok', 'free_text', 'no_label'] as $k) $this->assertArrayHasKey($k, $r);
        $this->assertSame($before, \Illuminate\Support\Facades\DB::table('sys_field_options')->count());
        $this->artisan('mo:dropdown-audit')->assertExitCode(0);
    }

    public function test_status_lists_are_full_and_nothing_old_is_lost(): void
    {
        $ref = DB::table('cat_references')->where('ref_code', 'PO_STATUS')->value('id');
        if ($ref) { $v = DB::table('reference_items')->where('fk_reference_id', $ref)->pluck('reference_name')->all();
            foreach (['Draft', 'Confirmed', 'In production', 'Shipped', 'Received', 'Closed', 'Cancelled', 'Completed'] as $x) $this->assertContains($x, $v, $x); }
        $cards = DB::table('sys_field_options')->where('list_code', 'BANK_CARD_TYPE')->pluck('label')->all();
        if ($cards) { $this->assertContains('Debit', $cards); $this->assertContains('Credit', $cards); }
        $r = \App\Services\DropdownAudit::run(); $this->assertNotContains('ref:PO_STATUS', array_column($r['thin'], 'source'));
    }
}
