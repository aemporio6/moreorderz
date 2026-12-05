<?php

namespace Tests\Feature;

use App\Services\Choices;
use App\Services\RecordService;
use App\Services\SensitiveZone;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Phase 9.4: the sensitive zone – one list, one door; one code opens all of it; nothing outside asks; it closes by itself or on Close now. */
class SensitiveZoneTest extends TestCase
{
    protected function setUp(): void { parent::setUp(); \App\Services\EasyLogin::$off = true; }      // the code mechanism itself (the Owner signs in once – 9.6b – so he is used here only as a login with every right)

    private string $secret;

    private function owner2fa(): object
    {
        $g = new Google2FA(); $this->secret = $g->generateSecretKey(32);
        DB::table('t_users')->where('id', $this->owner->id)->update(['totp_secret' => encrypt($this->secret)]); $this->owner->refresh();
        $this->actingAs($this->owner); return $this->owner;
    }

    private function code(): string { return (new Google2FA())->getCurrentOtp($this->secret); }

    public function test_one_code_opens_the_whole_zone_and_nothing_outside_asks(): void
    {
        $this->owner2fa();
        $zone = array_values(array_filter(array_map(fn ($t) => RecordService::formOfTable($t), ['t_account_banks', 't_account_paypal', 't_account_credit_cards', 'fin_investor_agreements'])));
        $this->assertGreaterThanOrEqual(3, count($zone));
        $outside = RecordService::formOfTable('t_product_vendors');
        $r = $this->getJson("/api/list/$outside")->assertOk(); $this->assertSame('closed', $r->headers->get('X-Zone'), 'outside the zone nothing is asked');
        foreach ($zone as $f) $this->getJson("/api/list/$f")->assertStatus(428)->assertJsonPath('need', 'CODE');
        $this->getJson('/api/backups')->assertStatus(428)->assertJson(['zone' => true]);
        $this->postJson('/api/me/secure-code', ['code' => $this->code()])->assertOk();
        foreach ($zone as $f) { $r = $this->getJson("/api/list/$f"); $this->assertNotSame(428, $r->status(), "$f opens without asking again"); $this->assertSame('open', $r->headers->get('X-Zone')); }
        $this->getJson('/api/backups')->assertOk();
        $this->assertTrue($this->getJson('/api/zone')->assertOk()->json('open'));
        $this->assertContains('Bank accounts', $this->getJson('/api/zone')->json('tables'), 'the one list');
    }

    public function test_it_closes_after_the_time_without_use_and_on_close_now(): void
    {
        $this->owner2fa(); $bank = RecordService::formOfTable('t_account_banks');
        $this->postJson('/api/me/secure-code', ['code' => $this->code()])->assertOk();
        $this->assertNotSame(428, $this->getJson("/api/list/$bank")->status());
        $this->postJson('/api/zone/close')->assertOk();
        $r = $this->getJson("/api/list/$bank")->assertStatus(428); $this->assertSame('closed', $r->headers->get('X-Zone'));
        Choices::set('SECURE_REASK_MINUTES', '15', 1);
        $this->withSession(['secure_ok_at' => time() - 600, 'secure_seen' => time() - 300])->getJson("/api/list/$bank")->assertStatus(200);      // 5 minutes idle – still open
        $this->withSession(['secure_ok_at' => time() - 3000, 'secure_seen' => time() - 1000])->getJson("/api/list/$bank")->assertStatus(428);      // 16 minutes idle – asked again
    }

    public function test_security_settings_are_in_the_zone_looking_is_not(): void
    {
        $this->owner2fa(); $m = $this->makeUser('MANAGER');
        $this->getJson('/api/access-cards')->assertOk();      // looking at the cards
        $this->postJson('/api/access-cards/' . $m->id, ['view_only' => true])->assertStatus(428);      // changing them asks once
        $this->postJson('/api/me/secure-code', ['code' => $this->code()])->assertOk();
        $this->postJson('/api/access-cards/' . $m->id, ['view_only' => true])->assertOk();
        $this->assertTrue(SensitiveZone::inZone((string) RecordService::formOfTable('t_account_photo_ids')));
        $this->assertFalse(SensitiveZone::inZone((string) RecordService::formOfTable('t_product_vendors')));
        $js = (string) file_get_contents(public_path('app/app.js')); $this->assertStringContainsString('id="zoneChip"', $js); $this->assertStringContainsString("X-Zone", $js);
    }

    public function test_a_login_without_two_step_is_never_shut_out_of_the_new_zone_pages_until_two_step_is_for_everybody(): void
    {
        $this->actingAs($this->owner); $m = $this->makeUser('MANAGER');      // the Owner here has no two-step (SECURE_2FA = everyone)
        $this->postJson('/api/access-cards/' . $m->id, ['view_only' => true])->assertOk();
        $this->getJson('/api/list/' . RecordService::formOfTable('t_account_photo_ids'))->assertOk();
        $this->getJson('/api/list/' . RecordService::formOfTable('t_account_banks'))->assertStatus(428)->assertJsonPath('need', 'SETUP');      // pages that always asked keep asking
        // 9.6: with two-step for every login, the zone asks it of everybody
        \App\Services\Choices::set('TWO_STEP_FOR', 'ALL', 1);
        $this->postJson('/api/access-cards/' . $m->id, ['view_only' => false])->assertStatus(428)->assertJsonPath('need', 'SETUP');
    }
}
