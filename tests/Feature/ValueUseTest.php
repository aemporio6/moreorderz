<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 20-12: the same e-mail / phone / SKU elsewhere – found, and changed only where chosen; history is never touched. */
class ValueUseTest extends TestCase
{
    public function test_the_same_email_elsewhere_is_found_and_changed_only_where_chosen(): void
    {
        $this->actingAs($this->owner);
        $a = (int) DB::table('t_account')->insertGetId(\App\Services\RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Zed', 'sur_name' => 'Test', 'f_active' => 1]));
        $e1 = (int) DB::table('t_account_emails')->insertGetId(\App\Services\RecordService::fillNotNull('t_account_emails', ['fk_id_account' => $a, 'email' => 'old.box@example.com', 'f_active' => 1]));
        $e2 = (int) DB::table('t_account_emails')->insertGetId(\App\Services\RecordService::fillNotNull('t_account_emails', ['fk_id_account' => $a, 'email' => 'OLD.box@example.com ', 'f_active' => 1]));
        $u = $this->postJson('/api/value-uses', ['table' => 't_account_emails', 'id' => $e1, 'items' => [['field' => 'email', 'old' => 'old.box@example.com']]])->assertOk()->json('items.0');
        $this->assertSame('email', $u['kind']); $ids = collect($u['places'])->where('table', 't_account_emails')->pluck('id')->all();
        $this->assertContains($e2, $ids); $this->assertNotContains($e1, $ids);      // its own box is left out; case and spaces do not matter
        $this->postJson('/api/value-replace', ['old' => 'old.box@example.com', 'new' => 'new.box@example.com', 'places' => [['table' => 't_account_emails', 'column' => 'email', 'id' => $e2], ['table' => 't_sales', 'column' => 'cust_contacts', 'id' => 1]]])
            ->assertOk()->assertJsonFragment(['changed' => 1]);      // order history is never changed
        $this->assertSame('new.box@example.com', DB::table('t_account_emails')->where('id', $e2)->value('email'));
        $this->assertSame('old.box@example.com', DB::table('t_account_emails')->where('id', $e1)->value('email'));
        $this->postJson('/api/value-replace', ['old' => 'x', 'new' => 'x', 'places' => []])->assertStatus(422);
    }

    public function test_a_phone_is_found_by_its_digits(): void
    {
        $this->actingAs($this->owner);
        $a = (int) DB::table('t_account')->insertGetId(\App\Services\RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Yan', 'sur_name' => 'Test', 'f_active' => 1]));
        $p = (int) DB::table('t_account_mobiles')->insertGetId(\App\Services\RecordService::fillNotNull('t_account_mobiles', ['fk_id_account' => $a, 'mobile_no' => '+44 7700 900123', 'f_active' => 1]));
        $u = $this->postJson('/api/value-uses', ['table' => 'x', 'items' => [['field' => 'mobile', 'old' => '07700900123']]])->assertOk()->json('items.0');
        $this->assertSame('phone', $u['kind']); $this->assertContains($p, collect($u['places'])->pluck('id')->all());
    }
}
