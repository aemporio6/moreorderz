<?php

namespace Tests\Feature;

use App\Services\BankCodes;
use App\Services\PartnerService;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 03-12: people and their bank accounts are known by code; two bank accounts that are one can be merged and split again. */
class BankCodesTest extends TestCase
{
    public function test_bank_codes_merge_split_and_people_by_code(): void
    {
        $this->actingAs($this->owner);
        $acc = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'account_code' => 'BC77', 'first_name' => 'Zed', 'sur_name' => 'Code', 'f_active' => 1]));
        $bank = (int) DB::table('cat_banks')->insertGetId(RecordService::fillNotNull('cat_banks', ['bank_name' => 'HSBC UK Bank']));
        $a = (int) DB::table('t_account_banks')->insertGetId(RecordService::fillNotNull('t_account_banks', ['fk_id_account' => $acc, 'fk_bank_id' => $bank, 'account_no' => '11112222', 'f_active' => 1]));
        $b = (int) DB::table('t_account_banks')->insertGetId(RecordService::fillNotNull('t_account_banks', ['fk_id_account' => $acc, 'fk_bank_id' => $bank, 'account_no' => '11112222', 'f_active' => 1]));
        $this->assertGreaterThanOrEqual(2, BankCodes::fill(1));
        $ca = DB::table('t_account_banks')->where('id', $a)->value('bank_code'); $cb = DB::table('t_account_banks')->where('id', $b)->value('bank_code');
        $this->assertSame('BC77-HSBC1', $ca); $this->assertSame('BC77-HSBC2', $cb);
        $this->postJson("/api/owner-options/bank/$b/code", ['code' => $ca])->assertStatus(422);
        $this->postJson("/api/owner-options/bank/$b/code", ['code' => 'bc77-hsbc-old'])->assertOk(); $this->assertSame('BC77-HSBC-OLD', DB::table('t_account_banks')->where('id', $b)->value('bank_code'));
        $this->postJson("/api/owner-options/bank/$b/merge", ['into' => $a])->assertOk();
        $this->assertSame([$a, 0], [(int) DB::table('t_account_banks')->where('id', $b)->value('fk_merged_into'), (int) DB::table('t_account_banks')->where('id', $b)->value('f_active')]);
        $row = collect($this->getJson('/api/owner-options')->assertOk()->json('banks'))->firstWhere('id', $b); $this->assertSame('MERGED', $row['state']); $this->assertSame('BC77', $row['holder_code']);
        $this->postJson("/api/owner-options/bank/$a/merge", ['into' => $a])->assertStatus(422);
        $this->postJson("/api/owner-options/bank/$b/merge", ['split' => true])->assertOk(); $this->assertNull(DB::table('t_account_banks')->where('id', $b)->value('fk_merged_into'));
        $this->actingAs($this->makeUser('MANAGER'))->postJson("/api/owner-options/bank/$b/merge", ['into' => $a])->assertStatus(403);
        $no = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'account_code' => '', 'first_name' => 'No', 'sur_name' => 'Code', 'f_active' => 1]));
        $this->assertGreaterThanOrEqual(1, \App\Services\AccountCode::fill(1)); $this->assertMatchesRegularExpression('/^\d+$/', (string) DB::table('t_account')->where('id', $no)->value('account_code'));
        // people by code (default), name only when chosen
        $this->assertSame('BC77', PartnerService::name($acc));
        \App\Services\Settings::set('PEOPLE_SHOWN_AS', 'CODE_NAME', 1); \Illuminate\Support\Facades\Cache::flush();
        $this->assertSame('BC77 · Zed Code', PartnerService::name($acc));
    }
}
