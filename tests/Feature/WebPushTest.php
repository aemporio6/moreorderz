<?php

namespace Tests\Feature;

use App\Services\Notify;
use App\Services\WebPush;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Rule 0 19-12: free phone notifications – a real phone could open what is sent (decrypted here as the phone would), the VAPID token checks, one push per person a minute. */
class WebPushTest extends TestCase
{
    private function phone(): array
    {
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); $d = openssl_pkey_get_details($k);
        return [$k, "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT), random_bytes(16)];
    }

    private function open(string $body, $uaPriv, string $uaPub, string $auth): string
    {
        $salt = substr($body, 0, 16); $idlen = ord($body[20]); $asPub = substr($body, 21, $idlen); $ct = substr($body, 21 + $idlen);
        $asKey = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $asPub), 64, "\n") . "-----END PUBLIC KEY-----\n");
        $shared = openssl_pkey_derive($asKey, $uaPriv, 32);
        $ikm = substr(hash_hmac('sha256', "WebPush: info\0" . $uaPub . $asPub . "\x01", hash_hmac('sha256', $shared, $auth, true), true), 0, 32);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $plain = openssl_decrypt(substr($ct, 0, -16), 'aes-128-gcm', substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16), OPENSSL_RAW_DATA, substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12), substr($ct, -16));
        return rtrim((string) $plain, "\x02");
    }

    public function test_a_phone_opens_what_is_sent_and_the_bell_goes_out_once_a_minute(): void
    {
        [$priv, $pub, $auth] = $this->phone();
        $this->assertSame('{"hello":"phone"}', $this->open(WebPush::encrypt('{"hello":"phone"}', $pub, $auth), $priv, $pub, $auth));
        // the VAPID token is signed by the key whose public half the phone was given
        $v = WebPush::vapid('https://fcm.googleapis.com/fcm/send/abc'); preg_match('/t=([^.]+)\.([^.]+)\.([^,]+), k=(.+)$/', $v, $m);
        $this->assertSame(WebPush::publicKey(), $m[4]); $this->assertSame('https://fcm.googleapis.com', json_decode(WebPush::unb64u($m[2]), true)['aud']);
        $sig = WebPush::unb64u($m[3]); $int = fn ($x) => (ord(ltrim($x, "\0")[0] ?? "\0") > 127 ? "\0" : '') . ltrim($x, "\0");
        $r = $int(substr($sig, 0, 32)); $s = $int(substr($sig, 32)); $der = "\x30" . chr(4 + strlen($r) + strlen($s)) . "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s)) . $s;
        $pk = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . WebPush::unb64u($m[4])), 64, "\n") . "-----END PUBLIC KEY-----\n");
        $this->assertSame(1, openssl_verify("$m[1].$m[2]", $der, $pk, OPENSSL_ALGO_SHA256));
        $this->assertSame(WebPush::publicKey(), $this->actingAs($this->owner)->getJson('/api/push/key')->assertOk()->json('key'), 'made once, kept');

        // a phone turned on; two bell messages → one push "2 new"; the next minute nothing again
        $this->postJson('/api/push/on', ['subscription' => ['endpoint' => 'https://push.example.test/x1', 'keys' => ['p256dh' => WebPush::b64u($pub), 'auth' => WebPush::b64u($auth)]]])->assertOk();
        $this->postJson('/api/push/on', ['subscription' => ['endpoint' => 'http://bad', 'keys' => []]])->assertStatus(422);
        $got = []; WebPush::$poster = function ($url, $h, $body) use (&$got, $priv, $pub, $auth) { $got[] = [$url, $h, json_decode($this->open($body, $priv, $pub, $auth), true)]; return 201; };
        Notify::push($this->owner->id, 'ACCESS', 'First news', '#/mail'); Notify::push($this->owner->id, 'APPROVAL', 'Second news', '#/tasks');
        $this->assertSame(1, WebPush::run());
        $this->assertCount(1, $got); $this->assertSame('aes128gcm', $got[0][1]['Content-Encoding']); $this->assertStringStartsWith('vapid t=', $got[0][1]['Authorization']);
        $this->assertSame(['2 new in ' . config('app.name'), "• First news\n• Second news"], [$got[0][2]['title'], $got[0][2]['body']]);
        $this->assertSame(0, WebPush::run());
        // a phone that threw the subscription away is forgotten
        WebPush::$poster = fn () => 410; Notify::push($this->owner->id, 'SYSTEM', 'Third', null); WebPush::run();
        $this->assertSame(0, DB::table('push_subscriptions')->count());
        WebPush::$poster = null;
    }

    public function test_buttons_on_the_notification_answer_without_opening_the_tool(): void
    {
        [$priv, $pub, $auth] = $this->phone();
        $this->actingAs($this->owner)->postJson('/api/push/on', ['subscription' => ['endpoint' => 'https://push.example.test/x2', 'keys' => ['p256dh' => WebPush::b64u($pub), 'auth' => WebPush::b64u($auth)]]])->assertOk();
        $got = []; WebPush::$poster = function ($url, $h, $body) use (&$got, $priv, $pub, $auth) { $got[] = json_decode($this->open($body, $priv, $pub, $auth), true); return 201; };
        // a sign-in waiting → ✅ Approve / ❌ Refuse on the phone
        $va = $this->makeUser('VA');
        $req = (int) DB::table('sys_login_requests')->insertGetId(['fk_id_ent' => 1, 'user_id' => $va->id, 'code' => '5511', 'token_hash' => hash('sha256', 'y'), 'status' => 'PENDING', 'tries' => 1, 'created_at' => now(), 'expires_at' => now()->addDay()]);
        Notify::push($this->owner->id, 'ACCESS', 'VA asks to sign in – approve or refuse', '#/login-approvals?r=' . $req);
        WebPush::run();
        $acts = $got[0]['actions']; $this->assertSame(['approve', 'refuse'], array_column($acts, 'action'));
        \Illuminate\Support\Facades\Auth::logout();
        $this->postJson($acts[0]['url'])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame('APPROVED', DB::table('sys_login_requests')->where('id', $req)->value('status'));
        $this->assertSame('PUSH', DB::table('sys_login_requests')->where('id', $req)->value('decided_via'));
        $this->postJson($acts[1]['url'])->assertOk()->assertJsonPath('ok', true);      // its own key – the request is decided already, so it answers that
        $this->postJson($acts[0]['url'])->assertOk()->assertJsonPath('ok', false);      // one time only
        $this->postJson('/push/act/' . str_repeat('a', 40))->assertOk()->assertJsonPath('ok', false);
        WebPush::$poster = null;
    }
}
