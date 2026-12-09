<?php

namespace Tests\Feature;

use App\Services\FieldSuggest;
use App\Services\Registry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12: a text box that is really a choice is "pick or type" from its central list; a new typed value joins the list by itself. */
class FieldSuggestTest extends TestCase
{
    public function test_choice_like_text_boxes_offer_their_list_and_learn_new_values(): void
    {
        $this->assertSame('VARIANT_MATERIAL', FieldSuggest::listOf(['type' => 'text', 'field_name' => 'material', 'label' => 'Material']));
        $this->assertSame('SUG_LEAVE_REASON', FieldSuggest::listOf(['type' => 'text', 'field_name' => 'leave_reason', 'label' => 'Reason for leaving']));
        $this->assertNull(FieldSuggest::listOf(['type' => 'text', 'field_name' => 'supplier_name', 'label' => 'Supplier Name']), 'a name is not a choice');
        $this->assertNull(FieldSuggest::listOf(['type' => 'select', 'field_name' => 'status', 'label' => 'Status']), 'already a dropdown');

        $form = DB::table('sys_registry')->where('field_name', 'material')->where('type', 'text')->value('form_key');
        $this->assertNotNull($form);
        $def = Registry::definition($form); $f = collect($def['sections'])->flatMap(fn ($s) => $s['fields'])->firstWhere('name', 'material');
        $this->assertIsArray($f['suggest'], 'the form offers the list');
        FieldSuggest::learn($form, ['material' => 'Zz Recycled bamboo']);
        $this->assertTrue(DB::table('sys_field_options')->where('list_code', 'VARIANT_MATERIAL')->where('label', 'Zz Recycled bamboo')->exists(), 'a new typed value joins the list');
        FieldSuggest::learn($form, ['material' => 'zz recycled BAMBOO']);
        $this->assertSame(1, DB::table('sys_field_options')->where('list_code', 'VARIANT_MATERIAL')->whereRaw('LOWER(label) = ?', ['zz recycled bamboo'])->count(), 'never twice');
        $def = Registry::definition($form); $f = collect($def['sections'])->flatMap(fn ($s) => $s['fields'])->firstWhere('name', 'material');
        $this->assertContains('Zz Recycled bamboo', $f['suggest']);
    }
}
