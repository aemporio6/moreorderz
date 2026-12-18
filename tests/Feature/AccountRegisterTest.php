<?php

namespace Tests\Feature;

use App\Services\AccountRegister as AR;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 18-12: the Accounts register – one record per marketplace account, no secrets, complete-score, shared computer / bank as a risk, four eyes on the payout bank. */
class AccountRegisterTest extends TestCase
{
    public function test_the_register_keeps_accounts_without_secrets_and_the_payout_bank_needs_two_people(): void
    {
        $this->actingAs($this->owner); $this->getJson('/api/accounts-register')->assertStatus(422);      // the real tool: not switched on yet
        config(['app.practice' => true]); DB::table('mo_acct_register_changes')->delete(); DB::table('mo_acct_register')->delete();
        $f = fn (string $t, array $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); $mp = $f('cat_marketplaces', ['fk_id_ent' => 1, 'marketplace_short' => 'REGMP', 'marketplace_descr' => 'Reg', 'f_active' => 1]);
        $a = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => '901', 'shop_name' => 'Storeone-55-Vaone-LEADONE', 'iso_branch' => 'R1', 'f_active' => 1]); $b = $f('t_branches', ['fk_id_ent' => 1, 'fk_id_marketplace' => $mp, 'shop_no' => '902', 'shop_name' => 'Plain name', 'iso_branch' => 'R2', 'f_active' => 1]);
        $r = $this->postJson('/api/accounts-register/from-shops')->assertOk()->json(); $this->assertGreaterThanOrEqual(2, $r['added']); $this->assertSame(0, $this->postJson('/api/accounts-register/from-shops')->json('added'), 'nothing twice');
        $rows = collect($this->getJson('/api/accounts-register')->assertOk()->json('rows'))->keyBy('shop_no'); $one = $rows['901']; $two = $rows['902'];
        $this->assertSame(['Storeone', '55', 'Vaone', 'LEADONE', 'REGMP', $a], [$one['store_name'], $one['old_no'], $one['va_name'], $one['lead_name'], $one['marketplace'], $one['fk_id_branch']]); $this->assertSame(['Plain name', null], [$two['store_name'], $two['va_name']]);
        $this->assertSame(30, $one['score']); $this->assertContains('Payout bank', $one['missing']);
        // no secret gets in: a card / bank number or a password is refused in any field
        $this->postJson("/api/accounts-register/{$one['id']}", ['notes' => 'card 4111 1111 1111 1111'])->assertStatus(422); $this->postJson("/api/accounts-register/{$one['id']}", ['notes' => 'password: hello'])->assertStatus(422);
        $this->postJson("/api/accounts-register/{$one['id']}", ['login_email' => 'not an email'])->assertStatus(422); $this->postJson("/api/accounts-register/{$one['id']}/bank", ['payout_bank' => 'Bank', 'payout_last4' => '12345678'])->assertStatus(422);
        $this->postJson("/api/accounts-register/{$one['id']}", ['company_name' => 'Co Ltd', 'login_email' => 'shop@example.com', 'device' => 'PC-7', 'held_by' => 'Vaone', 'renew_what' => 'Store fee', 'renew_on' => date('Y-m-d', strtotime('+10 days')), 'status' => 'RESTRICTED'])->assertOk();
        $this->postJson("/api/accounts-register/{$two['id']}", ['device' => 'pc-7'])->assertOk();      // the same computer on two accounts
        // the first bank is written at once; a change is asked and decided by ANOTHER person
        $this->postJson("/api/accounts-register/{$one['id']}/bank", ['payout_bank' => 'First Bank', 'payout_last4' => '5851'])->assertOk(); $this->assertSame('5851', DB::table('mo_acct_register')->where('id', $one['id'])->value('payout_last4'));
        $this->postJson("/api/accounts-register/{$one['id']}/bank", ['payout_bank' => 'Other Bank', 'payout_last4' => '*0042'])->assertStatus(422);      // why is needed
        $c = $this->postJson("/api/accounts-register/{$one['id']}/bank", ['payout_bank' => 'Other Bank', 'payout_last4' => '*0042', 'reason' => 'Account moved'])->assertOk()->json('change');
        $this->assertSame('First Bank', DB::table('mo_acct_register')->where('id', $one['id'])->value('payout_bank'), 'the old bank stays until approved');
        $this->postJson("/api/accounts-register/bank-change/$c", ['ok' => 1])->assertStatus(422);      // the person who asked cannot decide
        $o = $this->getJson('/api/accounts-register')->json(); $x = collect($o['rows'])->keyBy('shop_no')['901'];
        $this->assertSame([100, 'Restricted', true], [$x['score'], $x['status_name'], $x['bank_change_waiting']]); $this->assertSame(['Computer used for 2 accounts', 'Renewal within 30 days'], $x['risks']); $this->assertTrue($o['pending'][0]['mine']);
        $this->assertSame(1, $o['tiles']['Bank changes waiting']); $this->assertGreaterThanOrEqual(2, $o['tiles']['With a risk']);
        $other = \App\Models\User::find($f('t_users', ['fk_id_ent' => 1, 'login_id' => 'second.owner.' . random_int(1000, 9999), 'display_name' => 'Second', 'role_code' => 'OWNER', 'f_active' => 1]));
        $this->actingAs($other); $this->postJson("/api/accounts-register/bank-change/$c", ['ok' => 1])->assertOk(); $this->assertSame(['Other Bank', '0042'], [DB::table('mo_acct_register')->where('id', $one['id'])->value('payout_bank'), DB::table('mo_acct_register')->where('id', $one['id'])->value('payout_last4')]);
        $this->postJson("/api/accounts-register/bank-change/$c", ['ok' => 1])->assertStatus(422);      // decided once
        $this->postJson('/api/accounts-register/0', ['marketplace' => 'REGMP', 'shop_no' => '901'])->assertStatus(422); $this->postJson('/api/accounts-register/0', ['marketplace' => 'REGMP', 'shop_no' => '903', 'store_name' => 'New'])->assertOk();
        $this->assertSame(['store_name' => 'A b'], AR::parts('A b')); $this->assertSame('Touq', AR::parts('Touq-119-Is-WQ (eBay 191 - practice shop)')['store_name']);
    }
}
