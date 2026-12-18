<?php

namespace Tests\Feature;

use App\Services\AccountLocker as AL;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 18-12 18:41: his accounts sheet comes in whole – what is safe is shown, a secret goes only to the vault (never on the practice copy), a card keeps 4 digits, shared things are found. All data here is invented. */
class AccountLockerTest extends TestCase
{
    private function sheet(): UploadedFile
    {
        $rows = [['Account/Company', 'Store Nmae/Partner ID', 'Ac Handler', 'Marketplace ID', 'Jawab', 'Current Mobile', 'Main PC/Use', 'Shop Login', 'Jawab', 'Card Number', 'Bank Details for topup', 'Payout BANK', 'AC NO', 'Residential Address', 'COMAPANY', 'Acc Status', 'Authenticator'],
            ['TESTMP'],
            ['901X-Alpha Trading Limited-55-Vaone Leadone', 'alphastore', 'Vaone', 'alpha@example.test', 'Sesame-Open-1', '0300 1112223', 'PC-7', 'buyer.alpha@example.test', 'Zx!alpha9', '4111 1111 1111 1234', "Test Bank\nSort 11-22-33 Account 12345678\nonline login alphauser pass Qq77", 'Test Bank', '12345678', '1 Sample Street, Testtown, AB1 2CD', 'Alpha Trading Limited', 'Active', 'JBSWY3DPEHPK3PXP'],
            ['902X-Beta Goods Ltd-56-Vatwo', 'betastore', 'Vatwo', 'beta@example.test', '', '03001112223', 'PC-7', '', '', '', '', 'Test Bank', '99998888', '1 Sample Street Testtown AB12CD', 'Beta Goods Ltd', 'Suspended', '']];
        $p = tempnam(sys_get_temp_dir(), 'acct') . '.csv'; $f = fopen($p, 'w'); foreach ($rows as $r) fputcsv($f, $r); fclose($f);
        return new UploadedFile($p, 'accounts.csv', 'text/csv', null, true);
    }

    public function test_the_sheet_comes_in_whole_and_no_secret_is_ever_readable(): void
    {
        $this->actingAs($this->owner); $secrets = ['Sesame-Open-1', 'Zx!alpha9', '4111 1111 1111 1234', '411111111111', '12345678', 'Qq77', 'alphauser', 'JBSWY3DPEHPK3PXP', '99998888'];
        $clean = function (string $what, string $text) use ($secrets) { foreach ($secrets as $s) $this->assertStringNotContainsString($s, $text, "$what must not hold $s"); };
        // ---- the practice copy: everything comes in, NO secret is stored anywhere
        config(['app.practice' => true]); DB::table('mo_acct_items')->delete(); DB::table('mo_acct_register')->whereIn('shop_no', ['901X', '902X'])->delete(); $v0 = DB::table('sys_vault')->count();
        $pre = $this->post('/api/accounts-register/sheet', ['file' => $this->sheet()], ['Accept' => 'application/json'])->assertOk(); $clean('the preview', $pre->getContent()); $this->assertSame([2, false, 0], [$pre->json('accounts'), $pre->json('apply'), DB::table('mo_acct_items')->count()]);      // a look only
        $r = $this->post('/api/accounts-register/sheet', ['file' => $this->sheet(), 'apply' => 1], ['Accept' => 'application/json'])->assertOk(); $clean('the answer', $r->getContent()); $this->assertSame([2, 2, 1], [$r->json('accounts'), $r->json('new_accounts'), $r->json('cards')]);
        $this->assertSame($v0, DB::table('sys_vault')->count(), 'practice keeps no secret'); $clean('the lines', json_encode(DB::table('mo_acct_items')->get())); $clean('the register', json_encode(DB::table('mo_acct_register')->whereIn('shop_no', ['901X', '902X'])->get()));
        $a = DB::table('mo_acct_register')->where('shop_no', '901X')->first(); $b = DB::table('mo_acct_register')->where('shop_no', '902X')->first();
        $this->assertSame(['TESTMP', 'Alpha Trading Limited', '55', 'alphastore', 'Vaone', 'alpha@example.test', 'PC-7', 'Test Bank', '5678', 'ACTIVE'], [$a->marketplace, $a->company_name, $a->old_no, $a->store_name, $a->held_by, $a->login_email, $a->device, $a->payout_bank, $a->payout_last4, $a->status]); $this->assertSame('SUSPENDED', $b->status);
        $L = $this->getJson("/api/accounts-register/{$a->id}/lines")->assertOk(); $clean('the Locker', $L->getContent()); $g = $L->json('groups'); $this->assertFalse($L->json('can_open'));
        $by = fn (string $k, string $label) => collect($g[$k])->firstWhere('label', $label);
        $this->assertSame(['alpha@example.test', true], [$by('LOGIN', 'Marketplace ID')['value'], $by('LOGIN', 'Marketplace ID')['has_secret']]);      // the answer next to a login is its secret
        $this->assertSame(['•••• 1234', false], [$by('CARD', 'Card Number')['value'], $by('CARD', 'Card Number')['has_secret']]);      // a card: 4 digits, nothing to open
        $this->assertSame(['Test Bank •••• 5678', true], [$by('BANK', 'Bank Details for topup')['value'], $by('BANK', 'Bank Details for topup')['has_secret']]); $this->assertSame('•••• 5678', $by('BANK', 'AC NO')['value']); $this->assertSame('••••', $by('LOGIN', 'Authenticator')['value']);
        // shared things are found by the system: the same phone (written two ways), computer and address on both accounts
        $this->assertSame(['902X'], $by('PHONE', 'Current Mobile')['also']); $this->assertSame(['902X'], $by('DEVICE', 'Main PC/Use')['also']); $this->assertSame(['902X'], $by('ADDRESS', 'Residential Address')['also']); $this->assertSame([], $by('LOGIN', 'Marketplace ID')['also']);
        $risks = collect($this->getJson('/api/accounts-register')->json('rows'))->firstWhere('shop_no', '901X')['risks']; $this->assertContains('Phone shared with 902X', $risks); $this->assertContains('Computer / VPS shared with 902X', $risks); $this->assertNotContains('Bank shared with 902X', $risks, 'the same bank NAME is not a link');
        $links = collect($this->getJson('/api/accounts-register')->json('links')); $clean('who shares what', $links->toJson()); $ph = $links->firstWhere('kind', 'PHONE'); $this->assertSame([2, ['TESTMP 901X', 'TESTMP 902X']], [$ph['n'], $ph['accounts']]); $this->assertNull($links->firstWhere('kind', 'BANK'));
        // one account, two numbers: 902X is the same account as 901X – its lines move, its number is kept, the next sheet finds it by either number
        $nA = DB::table('mo_acct_items')->where('fk_id_register', $a->id)->count(); $nB = DB::table('mo_acct_items')->where('fk_id_register', $b->id)->count();
        $this->postJson("/api/accounts-register/{$b->id}/same-as/{$a->id}")->assertOk(); $this->assertSame([$nA + $nB, '902X', 'MERGED'], [DB::table('mo_acct_items')->where('fk_id_register', $a->id)->count(), DB::table('mo_acct_register')->where('id', $a->id)->value('aka_nos'), DB::table('mo_acct_register')->where('id', $b->id)->value('status')]);
        $this->assertNull(collect($this->getJson('/api/accounts-register')->json('rows'))->firstWhere('shop_no', '902X')); $this->postJson("/api/accounts-register/{$b->id}/same-as/{$a->id}")->assertStatus(422);
        $this->post('/api/accounts-register/sheet', ['file' => $this->sheet(), 'apply' => 1], ['Accept' => 'application/json'])->assertOk(); $this->assertSame(0, DB::table('mo_acct_register')->where('shop_no', '902X')->where('status', '<>', 'MERGED')->count(), 'the other number finds the same record');
        $b = DB::table('mo_acct_register')->where('id', $a->id)->first();
        $lock = $by('LOGIN', 'Marketplace ID')['id']; $this->postJson("/api/accounts-register/line/$lock/open")->assertStatus(422)->assertJsonFragment(['message' => 'Secrets are not kept on the practice copy – they are only in the real tool.']);
        $n = DB::table('mo_acct_items')->count(); $this->post('/api/accounts-register/sheet', ['file' => $this->sheet(), 'apply' => 1], ['Accept' => 'application/json'])->assertOk(); $this->assertSame($n, DB::table('mo_acct_items')->count(), 'nothing twice');
        // an existing payout bank is not changed by a sheet
        DB::table('mo_acct_register')->where('id', $b->id)->update(['payout_bank' => 'Kept Bank', 'payout_last4' => '0001']); $this->post('/api/accounts-register/sheet', ['file' => $this->sheet(), 'apply' => 1], ['Accept' => 'application/json']); $this->assertSame('Kept Bank', DB::table('mo_acct_register')->where('id', $b->id)->value('payout_bank'));
        // ---- the real tool: the secret is in the vault, encrypted; the line still shows nothing
        config(['app.practice' => false]); \App\Services\Settings::set('ACCT_REGISTER_ON', '1', 1); DB::table('mo_acct_items')->delete();
        $this->post('/api/accounts-register/sheet', ['file' => $this->sheet(), 'apply' => 1], ['Accept' => 'application/json'])->assertOk(); $clean('the lines', json_encode(DB::table('mo_acct_items')->get()));
        $it = DB::table('mo_acct_items')->where('fk_id_register', $a->id)->where('label', 'Marketplace ID')->first(); $cell = DB::table('sys_vault')->where(['table_name' => 'mo_acct_items', 'record_id' => $it->id])->first();
        $this->assertNotNull($cell); $this->assertStringNotContainsString('Sesame', $cell->cipher); $this->assertSame('Sesame-Open-1', Crypt::decryptString($cell->cipher));
        $this->assertNull(DB::table('sys_vault')->where(['table_name' => 'mo_acct_items', 'record_id' => DB::table('mo_acct_items')->where('fk_id_register', $a->id)->where('kind', 'CARD')->value('id')])->first(), 'a card number is kept nowhere');
        $o = $this->postJson("/api/accounts-register/line/{$it->id}/open"); $this->assertContains($o->status(), [200, 428]); if ($o->status() === 200) { $this->assertSame('Sesame-Open-1', $o->json('value')); $this->assertSame(1, DB::table('sys_audit_log')->where('table_name', 'mo_acct_items')->where('record_id', $it->id)->where('action', 'REVEAL')->count()); }
        $this->assertSame([['••••', true], ['••••', true], ['PC-7 office', false], ['who@example.test ••••', true], ['0300 1112223', false]], [AL::safe('DEVICE', "10.0.0.9\nadmin\nTt55"), AL::safe('NOTE', 'user bob pass Tt55'), AL::safe('DEVICE', 'PC-7 office'), AL::safe('LOGIN', 'who@example.test Tt55xx'), AL::safe('PHONE', '0300 1112223')]);
        $this->assertSame([['LOGIN', 'PLAIN'], ['', 'ANSWER'], ['CARD', 'CARD'], ['BANK', 'NUMBER'], ['PHONE', 'PLAIN'], ['DEVICE', 'PLAIN'], ['NOTE', 'PLAIN']], array_map([AL::class, 'kindOf'], ['Aliexpress 1 Login', 'Jawab', 'Card Number', 'AC NO', 'Paypal Mob', 'VPS/VPN', 'Profile URL']));
    }

    public function test_pay_sheet_names_get_a_proposal_only_when_one_shop_and_one_person_fit(): void
    {
        $shops = [['id' => 1, 'name' => '101B (EBAY Vozu)'], ['id' => 2, 'name' => '102B (EBAY Vkool)'], ['id' => 3, 'name' => '102B (TIKTOK Vkool)']];
        $people = [['id' => 7, 'name' => 'E01 - Waqas Khan'], ['id' => 8, 'name' => 'Islam Ali'], ['id' => 9, 'name' => 'Ali Raza']];
        $r = fn (array $x) => $x + ['shop' => null, 'person' => null, 'marketplace_word' => '', 'va_name' => '', 'holder_name' => '', 'shop_no' => ''];
        $out = \App\Services\PayrollImport::suggest([$r(['shop_no' => '101B', 'va_name' => 'Waqas']), $r(['shop_no' => '102B', 'marketplace_word' => 'EBAY', 'va_name' => 'Ali']), $r(['shop_no' => '102B']), $r(['shop_no' => '999'])], $shops, $people);
        $this->assertSame([[1, 7], [2, 9], [null, null], [null, null]], array_map(fn ($x) => [$x['sug_shop'], $x['sug_person']], $out), 'two shops 102B and no marketplace word = no guess; a first name that fits one person = a proposal');
        $this->assertSame('shop number 101B, VA name Waqas', $out[0]['sug_why']);
        // owner 19-12: the shop names carry store, number, VA and lead – "Ebay Omar/Imran" finds the one shop that holds both names
        $shops2 = [['id' => 47, 'name' => 'EBAY – 101B · Zeta-119-Imran-OMAR'], ['id' => 26, 'name' => 'EBAY – 134 · Zrule-153-Sami-Bilal'], ['id' => 20, 'name' => 'EBAY – 103A · Zday-126-Tariq-Bilal'], ['id' => 5, 'name' => 'ETSY – 202A · Zcatch-Hana']];
        $o2 = \App\Services\PayrollImport::suggest([$r(['raw_name' => 'Ebay Omar/Imran', 'marketplace_word' => 'EBAY']), $r(['raw_name' => 'Ebay Bilal/Tariq', 'marketplace_word' => 'EBAY']), $r(['raw_name' => 'Ebay Office/Bilal', 'marketplace_word' => 'EBAY']), $r(['raw_name' => 'Etsy Ibad/Hana 202A-Zcatch', 'marketplace_word' => 'ETSY'])], $shops2, $people);
        $this->assertSame([47, 20, null, 5], array_column($o2, 'sug_shop'), 'two names = one shop; only the lead (two Bilal shops) = no guess');
        $this->assertSame('shop name holds omar + imran', explode(', ', $o2[0]['sug_why'])[0]);
    }
}
