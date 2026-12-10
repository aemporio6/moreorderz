<?php

namespace Tests\Feature;

use App\Services\PartnerOnboarding;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 07:56: a Partner whose login was never tied to his partner record (same person) is tied by itself and is not told "login created" is missing. */
class PartnerLoginLinkTest extends TestCase
{
    public function test_partner_login_is_tied_to_his_own_partner_record(): void
    {
        $acc = DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['first_name' => 'Zz', 'sur_name' => 'Partner']));
        $inv = DB::table('t_src_investors')->insertGetId(RecordService::fillNotNull('t_src_investors', ['fk_id_account' => $acc]));
        $u = $this->makeUser('PARTNER'); DB::table('t_users')->where('id', $u->id)->update(['fk_id_account' => $acc]);
        $why = PartnerOnboarding::blocked(DB::table('t_users')->where('id', $u->id)->first());
        $this->assertTrue(DB::table('fin_partner_users')->where(['user_id' => $u->id, 'investor_id' => $inv])->exists());
        $this->assertStringNotContainsString('login created', (string) $why);
        $other = $this->makeUser('PARTNER'); DB::table('t_users')->where('id', $other->id)->update(['fk_id_account' => $acc]);
        PartnerOnboarding::blocked(DB::table('t_users')->where('id', $other->id)->first());
        $this->assertFalse(DB::table('fin_partner_users')->where('user_id', $other->id)->exists());      // a second login never takes it over
    }
}
