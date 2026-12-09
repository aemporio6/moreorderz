<?php

namespace Tests\Feature;

use App\Services\Registry;
use Tests\TestCase;

/** Owner 09-12 21:17: Quick holds what makes the thing work – the name box always, never fewer than 5 boxes. */
class QuickCompleteTest extends TestCase
{
    public function test_quick_has_the_name_and_enough_boxes(): void
    {
        $this->actingAs($this->owner);
        $q = fn ($form) => collect(Registry::definition($form, 'OWNER')['sections'])->flatMap(fn ($s) => $s['fields'])->filter(fn ($f) => $f['quick'] || $f['required']);
        $this->assertContains('supplier_name', $q('t_src_suppliers')->pluck('name')->all());
        foreach (['t_src_suppliers', 't_branch', 'crm_customer', 'cat_currency'] as $f) $this->assertGreaterThanOrEqual(min(5, collect(Registry::definition($f, 'OWNER')['sections'])->flatMap(fn ($s) => $s['fields'])->where('stored', true)->count()), $q($f)->count(), $f);
        $this->assertContains('brand_ids', $q('t_branch')->pluck('name')->all());
    }
}
