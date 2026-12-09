<?php

namespace Tests\Feature;

use App\Services\Registry;
use Tests\TestCase;

/** Owner 10-12 03:07: every "approved by" dropdown puts the Owner logins first (all of them), then the rest; a nameless login stays out. */
class ApproversFirstTest extends TestCase
{
    public function test_owner_logins_come_first_in_approved_by(): void
    {
        $this->makeUser('MANAGER');
        $second = \App\Models\User::create(['login_id' => 'zowner2@test', 'password_hash' => 'x', 'role_code' => 'OWNER', 'display_name' => 'Zed Second Owner', 'fk_id_ent' => 1, 'f_active' => 1]);
        \App\Models\User::create(['login_id' => 'n5@test', 'password_hash' => 'x', 'role_code' => 'VA', 'display_name' => '5', 'fk_id_ent' => 1, 'f_active' => 1]);
        $o = Registry::options(['source' => 'table:t_users', 'type' => 'select', 'field_name' => 'approved_by', 'column_name' => 'approved_by'], 1);
        $owners = \Illuminate\Support\Facades\DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->pluck('id')->map(fn ($x) => (string) $x)->all();
        $firstN = array_slice(array_column($o, 0), 0, count($owners));
        $this->assertEqualsCanonicalizing($owners, $firstN, 'every Owner login first');
        $this->assertContains((string) $second->id, $firstN);
        $this->assertNotContains('5', array_column($o, 1), 'a login named only by a number stays out');
    }
}
