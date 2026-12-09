<?php

namespace Tests\Feature;

use App\Services\RefCodes;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 13.7: one reference-code book – the system gives every list value and reference a unique 3-letter code; people only write the meaning. */
class RefCodesTest extends TestCase
{
    public function test_codes_are_made_unique_and_short(): void
    {
        $this->assertSame('SEA', RefCodes::make('Sea', []));
        $taken = [];
        foreach (['Sea freight', 'Sea', 'Air', 'Air express', 'Bank transfer', 'Bank fee', 'Ø', '123', 'Cash on delivery'] as $l) { $c = RefCodes::make($l, $taken); $this->assertMatchesRegularExpression('/^[A-Z0-9]{3}$/', $c, $l); $this->assertNotContains($c, $taken, $l); $taken[] = $c; }
        $this->assertSame('COD', RefCodes::make('Cash on delivery', []));
    }

    public function test_every_value_gets_a_code_and_the_book_finds_it(): void
    {
        DB::table('sys_field_lists')->insert(['list_code' => 'T_PAY_REF', 'title' => 'Payment reference', 'f_fixed' => 0, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['Supplier payment', 'Salary', 'Rent'] as $i => $l) DB::table('sys_field_options')->insert(['list_code' => 'T_PAY_REF', 'value' => strtoupper($l), 'label' => $l, 'sort' => $i, 'f_active' => 1]);
        $rid = DB::table('cat_references')->insertGetId(['ref_code' => 'T_REF', 'reference_heading' => 'Test reference', 'f_active' => 1, 'fk_id_ent' => 0]);
        DB::table('reference_items')->insert(['fk_reference_id' => $rid, 'reference_name' => 'Sea freight', 'fk_id_ent' => 0, 'f_active' => 1, 'sort_no' => 1]);
        RefCodes::fill();
        $codes = DB::table('sys_field_options')->where('list_code', 'T_PAY_REF')->pluck('short_code', 'label');
        $this->assertCount(3, array_filter($codes->all())); $this->assertCount(3, array_unique($codes->all()));
        $this->assertNotNull(DB::table('reference_items')->where('fk_reference_id', $rid)->value('short_code'));
        $this->actingAs($this->owner);
        $b = $this->getJson('/api/ref-codes?q=' . $codes['Salary'])->assertOk()->json();
        $this->assertContains('Salary', array_column(array_merge(...array_column($b['lists'], 'items')), 'name'));
        $this->assertSame($codes['Salary'], $this->getJson('/api/ref-codes/map')->assertOk()->json('salary.0'));
        $id = DB::table('sys_field_options')->where('list_code', 'T_PAY_REF')->where('label', 'Rent')->value('id');
        $this->postJson("/api/ref-codes/opt/$id", ['meaning' => 'Shop or office rent'])->assertOk();
        $this->assertSame('Shop or office rent', DB::table('sys_field_options')->where('id', $id)->value('meaning'));
        $this->postJson("/api/ref-codes/opt/$id", ['code' => 'ZZZ'])->assertStatus(422);      // nobody types a code
        $this->assertNotSame('ZZZ', DB::table('sys_field_options')->where('id', $id)->value('short_code'));
        // the dropdowns carry the code (4th slot) and a new value gets its code at once
        $opts = \App\Services\Registry::options(['source' => 'list:T_PAY_REF', 'options_full' => null]);
        $this->assertSame($codes['Rent'], collect($opts)->firstWhere(1, 'Rent')[3]);
        DB::table('sys_field_options')->insert(['list_code' => 'T_PAY_REF', 'value' => 'TAX', 'label' => 'Tax', 'sort' => 9, 'f_active' => 1]);
        $opts = \App\Services\Registry::options(['source' => 'list:T_PAY_REF', 'options_full' => null]);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{3}$/', collect($opts)->firstWhere(1, 'Tax')[3]);
        $this->assertSame('#/ref-codes', DB::table('sidebar_modules')->where('module_key', 'M_17_29_REF_CODES')->value('url'));
        $js = (string) file_get_contents(public_path('app/app.js'));
        foreach (['function pageRefCodes(', 'function tkTable(', 'function rcMap('] as $f) $this->assertStringContainsString($f, $js);
    }
}
