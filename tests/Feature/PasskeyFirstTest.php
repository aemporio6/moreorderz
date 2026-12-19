<?php

namespace Tests\Feature;

use App\Services\Passkeys;
use App\Services\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 19-12 22:03: sign in with the fingerprint / face alone (no name, no password) – the phone's key is the person. */
class PasskeyFirstTest extends TestCase
{
    private function key(int $userId): array
    {
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); $pem = openssl_pkey_get_details($k)['key']; $id = Passkeys::b64u(random_bytes(16));
        DB::table('sys_passkeys')->insert(['user_id' => $userId, 'credential_id' => $id, 'public_key' => $pem, 'alg' => -7, 'sign_count' => 0, 'name' => 'Test phone', 'created_at' => now(), 'updated_at' => now()]);
        return [$k, $id];
    }

    private function answer($priv, string $id, string $challenge, int $count, ?int $handleUser): array
    {
        $u = parse_url(url('/')); $origin = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        $cdj = json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => $origin]);
        $ad = hash('sha256', $u['host'], true) . chr(0x05) . pack('N', $count);
        openssl_sign($ad . hash('sha256', $cdj, true), $sig, $priv, OPENSSL_ALGO_SHA256);
        return ['id' => $id, 'clientDataJSON' => Passkeys::b64u($cdj), 'authenticatorData' => Passkeys::b64u($ad), 'signature' => Passkeys::b64u($sig), 'userHandle' => $handleUser ? Passkeys::b64u(hash('sha256', 'mo-user|' . $handleUser, true)) : null];
    }

    public function test_the_fingerprint_alone_signs_in_its_own_person_only(): void
    {
        $this->get('/login')->assertSee('Sign in with fingerprint / face');
        $va = $this->makeUser('VA'); [$k, $id] = $this->key($va->id);
        $o = $this->postJson('/login/passkey-first/options')->assertOk()->json(); $this->assertSame([], $o['allowCredentials']);
        // a key of nobody / the wrong person named / a replayed counter are refused
        $this->postJson('/login/passkey-first', ['credential' => ['id' => 'nobody'] + $this->answer($k, 'x', $o['challenge'], 1, null)])->assertStatus(422);
        $o = $this->postJson('/login/passkey-first/options')->json();
        $this->postJson('/login/passkey-first', ['credential' => $this->answer($k, $id, $o['challenge'], 1, $this->owner->id)])->assertStatus(422);
        $this->assertFalse(Auth::check());
        // the right phone and fingerprint → in, no password, no code
        $o = $this->postJson('/login/passkey-first/options')->json();
        $this->postJson('/login/passkey-first', ['credential' => $this->answer($k, $id, $o['challenge'], 5, $va->id)])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame($va->id, Auth::id());
        Auth::logout();
        $o = $this->postJson('/login/passkey-first/options')->json();
        $this->postJson('/login/passkey-first', ['credential' => $this->answer($k, $id, $o['challenge'], 5, $va->id)])->assertStatus(422);      // the same counter again = a copied key
        // switched off → password only
        Settings::set('PASSKEY_SIGNIN', 'OFF', 0); Settings::flush();
        $this->postJson('/login/passkey-first/options')->assertStatus(422);
    }
}
