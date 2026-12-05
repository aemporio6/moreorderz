<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Passkeys;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Phase 9.7: fingerprint / face (WebAuthn passkeys) – a software authenticator made here: register, sign in, the zone door; a wrong origin, a used challenge and a counter going back are refused. */
class PasskeysTest extends TestCase
{
    private $key; private string $credId; private int $counter = 0; private string $secret;

    /* a tiny CBOR writer for the authenticator side */
    private static function cb(mixed $v): string
    {
        $head = function (int $major, int $n) { return $n < 24 ? chr(($major << 5) | $n) : ($n < 256 ? chr(($major << 5) | 24) . chr($n) : chr(($major << 5) | 25) . pack('n', $n)); };
        if (is_int($v)) return $v >= 0 ? $head(0, $v) : $head(1, -1 - $v);
        if (is_string($v)) return $head(2, strlen($v)) . $v;
        if (is_array($v) && array_key_exists('__text', $v)) return $head(3, strlen($v['__text'])) . $v['__text'];
        if (is_array($v)) { $o = $head(5, count($v)); foreach ($v as $k => $x) $o .= (is_string($k) ? $head(3, strlen($k)) . $k : self::cb($k)) . self::cb($x); return $o; }
        throw new \LogicException('cb');
    }

    private function host(): string { return parse_url((string) config('app.url'), PHP_URL_HOST); }
    private function origin(): string { $u = parse_url((string) config('app.url')); return $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : ''); }

    private function person(): User
    {
        $g = new Google2FA(); $this->secret = $g->generateSecretKey(32);
        $u = User::create(['login_id' => 'pk' . uniqid() . '@test', 'password_hash' => bcrypt('Right-pass-1'), 'role_code' => 'MANAGER', 'display_name' => 'Pia', 'fk_id_ent' => 1, 'f_active' => 1]);
        DB::table('t_users')->where('id', $u->id)->update(['totp_secret' => encrypt($this->secret)]);
        return $u->fresh();
    }

    /** the phone's side of "add fingerprint" */
    private function attest(array $opt, ?string $origin = null): array
    {
        $this->key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); $d = openssl_pkey_get_details($this->key)['ec'];
        $this->credId = random_bytes(16);
        $cose = [1 => 2, 3 => -7, -1 => 1, -2 => str_pad($d['x'], 32, "\0", STR_PAD_LEFT), -3 => str_pad($d['y'], 32, "\0", STR_PAD_LEFT)];
        $auth = hash('sha256', $opt['rp']['id'], true) . chr(0x45) . pack('N', 0) . str_repeat("\0", 16) . pack('n', 16) . $this->credId . self::cb($cose);
        $cd = json_encode(['type' => 'webauthn.create', 'challenge' => $opt['challenge'], 'origin' => $origin ?? $this->origin()]);
        return ['id' => Passkeys::b64u($this->credId), 'clientDataJSON' => Passkeys::b64u($cd), 'attestationObject' => Passkeys::b64u(self::cb(['fmt' => ['__text' => 'none'], 'attStmt' => [], 'authData' => $auth]))];
    }

    /** the phone's side of "use fingerprint" */
    private function assert(array $opt, ?int $count = null, ?string $origin = null): array
    {
        $this->counter = $count ?? $this->counter + 1;
        $auth = hash('sha256', $opt['rpId'], true) . chr(0x05) . pack('N', $this->counter);
        $cd = json_encode(['type' => 'webauthn.get', 'challenge' => $opt['challenge'], 'origin' => $origin ?? $this->origin()]);
        openssl_sign($auth . hash('sha256', $cd, true), $sig, $this->key, OPENSSL_ALGO_SHA256);
        return ['id' => Passkeys::b64u($this->credId), 'clientDataJSON' => Passkeys::b64u($cd), 'authenticatorData' => Passkeys::b64u($auth), 'signature' => Passkeys::b64u($sig)];
    }

    private function added(User $u): void
    {
        $this->actingAs($u); $z = ['secure_ok_at' => time(), 'secure_seen' => time()];
        $o = $this->withSession($z)->postJson('/api/me/passkeys/options')->assertOk()->json();
        $this->assertSame('platform', $o['authenticatorSelection']['authenticatorAttachment']); $this->assertSame('required', $o['authenticatorSelection']['userVerification']);
        $this->postJson('/api/me/passkeys', ['credential' => $this->attest($o), 'name' => 'Pixel test'])->assertOk();
    }

    public function test_add_a_fingerprint_and_sign_in_with_it_instead_of_the_code(): void
    {
        $u = $this->person(); $this->added($u);
        $row = DB::table('sys_passkeys')->where('user_id', $u->id)->first(); $this->assertStringStartsWith('-----BEGIN PUBLIC KEY-----', $row->public_key); $this->assertSame('Pixel test', $row->name);
        \Illuminate\Support\Facades\Auth::logout(); $this->flushSession();
        $this->post('/login', ['login' => $u->login_id, 'password' => 'Right-pass-1', 'remember' => '1'])->assertRedirect('/login/code');
        $o = $this->postJson('/login/passkey/options')->assertOk()->json(); $this->assertCount(1, $o['allowCredentials']);
        $r = $this->postJson('/login/passkey', ['credential' => $this->assert($o)])->assertOk(); $this->assertTrue($r->json('ok'));
        $this->assertTrue(\Illuminate\Support\Facades\Auth::check()); $this->assertSame($u->id, \Illuminate\Support\Facades\Auth::id());
        $this->assertSame(1, (int) DB::table('sys_passkeys')->where('user_id', $u->id)->value('sign_count'));
    }

    public function test_the_sensitive_zone_opens_with_the_fingerprint(): void
    {
        $u = $this->person(); $this->added($u); $this->flushSession(); $this->actingAs($u);
        $o = $this->postJson('/api/me/secure-passkey/options')->assertOk()->json();
        $this->postJson('/api/me/secure-passkey', ['credential' => $this->assert($o)])->assertOk();
        $this->assertNotNull(session('secure_ok_at'), 'the zone is open');
    }

    public function test_a_wrong_origin_a_used_challenge_and_a_counter_going_back_are_refused(): void
    {
        $u = $this->person(); $this->added($u); $this->flushSession(); $this->actingAs($u);
        $o = $this->postJson('/api/me/secure-passkey/options')->json();
        $this->postJson('/api/me/secure-passkey', ['credential' => $this->assert($o, null, 'https://evil.example')])->assertStatus(422)->assertJsonFragment(['message' => 'This answer came from another site – refused.']);
        $good = $this->assert($o);
        $this->postJson('/api/me/secure-passkey', ['credential' => $good])->assertStatus(422);      // that challenge is used up (the refused try took it)
        $o = $this->postJson('/api/me/secure-passkey/options')->json(); $a = $this->assert($o, 5);
        $this->postJson('/api/me/secure-passkey', ['credential' => $a])->assertOk();
        $this->postJson('/api/me/secure-passkey', ['credential' => $a])->assertStatus(422);      // replay: no challenge any more
        $o = $this->postJson('/api/me/secure-passkey/options')->json();
        $this->postJson('/api/me/secure-passkey', ['credential' => $this->assert($o, 3)])->assertStatus(422)->assertJsonFragment(['message' => 'This device answered with an old counter – refused (the Owner is told).']);
        $o = $this->postJson('/api/me/secure-passkey/options')->json(); $bad = $this->assert($o, 9); $bad['signature'] = Passkeys::b64u(random_bytes(70));
        $this->postJson('/api/me/secure-passkey', ['credential' => $bad])->assertStatus(422);
        // a registration from another site is refused too
        $o = $this->withSession(['secure_ok_at' => time(), 'secure_seen' => time()])->postJson('/api/me/passkeys/options')->json();
        $this->postJson('/api/me/passkeys', ['credential' => $this->attest($o, 'https://evil.example')])->assertStatus(422);
    }

    public function test_listed_and_removed_and_the_screens_offer_it(): void
    {
        $u = $this->person(); $this->added($u);
        $l = $this->getJson('/api/me/passkeys')->assertOk()->json('passkeys'); $this->assertCount(1, $l);
        $this->withSession(['secure_ok_at' => time(), 'secure_seen' => time()])->postJson('/api/me/passkeys/' . $l[0]['id'] . '/remove')->assertOk();
        $this->assertSame(0, DB::table('sys_passkeys')->where('user_id', $u->id)->count());
        $this->assertStringContainsString('Use fingerprint / face', (string) file_get_contents(public_path('app/app.js')));
        $this->assertStringContainsString('/login/passkey', (string) file_get_contents(resource_path('views/login.blade.php')));
    }
}
