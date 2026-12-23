<?php

namespace App\Services;

use App\Services\Connect\Connections;
use Illuminate\Support\Facades\DB;

/**
 * Owner 19-12 20:57 (Rule 0): free phone notifications instead of WhatsApp – the installed MoreOrderz app (or the browser) shows the bell's
 * messages on the phone's lock screen. Standard Web Push (RFC 8030 / 8291 aes128gcm / 8292 VAPID), no outside company, no cost, no limit.
 * The VAPID key pair is made here once and kept in the secrets vault (connection WEB_PUSH); nobody sees or types it.
 * Every minute: one push per person with what is new in his bell since the last one (several → "3 new").
 */
class WebPush
{
    private const SPKI = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function b64u(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }
    public static function unb64u(string $s): string { return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

    /** The VAPID keys: [private PEM, public 65 bytes]. Made once. */
    public static function keys(): array
    {
        $c = DB::table('api_connections')->where('adapter', 'WEB_PUSH')->first();
        if ($c && ($s = Connections::secrets($c)) && ! empty($s['vapid_private_pem'])) return [$s['vapid_private_pem'], self::unb64u((string) $s['vapid_public'])];
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); openssl_pkey_export($k, $pem);
        $d = openssl_pkey_get_details($k); $pub = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        if (! $c) { $id = (int) DB::table('api_connections')->insertGetId(RecordService::fillNotNull('api_connections', ['fk_id_ent' => 1, 'provider' => 'Web Push', 'adapter' => 'WEB_PUSH', 'label' => 'Phone notifications (free)', 'status' => 'CONNECTED', 'settings_json' => '{}'])); $c = DB::table('api_connections')->where('id', $id)->first(); }
        Connections::addSecrets($c, ['vapid_private_pem' => $pem, 'vapid_public' => self::b64u($pub)]);
        return [$pem, $pub];
    }

    public static function publicKey(): string { return self::b64u(self::keys()[1]); }

    public static function subscribe(object $u, array $sub, string $ua): array
    {
        $end = (string) ($sub['endpoint'] ?? ''); $p = (string) ($sub['keys']['p256dh'] ?? ''); $a = (string) ($sub['keys']['auth'] ?? '');
        if (! preg_match('#^https://#', $end) || strlen(self::unb64u($p)) !== 65 || strlen(self::unb64u($a)) < 16) throw new \InvalidArgumentException('This phone / browser did not give a usable subscription.');
        DB::table('push_subscriptions')->updateOrInsert(['endpoint_hash' => hash('sha256', $end)], ['user_id' => $u->id, 'endpoint' => $end, 'p256dh' => $p, 'auth' => $a, 'device' => mb_substr($ua, 0, 120), 'fails' => 0, 'updated_at' => now(), 'created_at' => now()]);
        return ['message' => 'Phone notifications are on for this device.', 'devices' => DB::table('push_subscriptions')->where('user_id', $u->id)->count()];
    }

    public static function unsubscribe(object $u, string $endpoint): array
    {
        DB::table('push_subscriptions')->where('user_id', $u->id)->where('endpoint_hash', hash('sha256', $endpoint))->delete();
        return ['message' => 'Phone notifications are off for this device.'];
    }

    /** The encrypted body (RFC 8291 aes128gcm, one record). */
    public static function encrypt(string $payload, string $uaPub, string $auth): string
    {
        $as = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); $d = openssl_pkey_get_details($as);
        $asPub = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $uaKey = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(self::SPKI) . $uaPub), 64, "\n") . "-----END PUBLIC KEY-----\n");
        $shared = openssl_pkey_derive($uaKey, $as, 32); if ($shared === false) throw new \RuntimeException('The phone key could not be used.');
        $salt = random_bytes(16);
        $prkKey = hash_hmac('sha256', $shared, $auth, true);
        $ikm = substr(hash_hmac('sha256', "WebPush: info\0" . $uaPub . $asPub . "\x01", $prkKey, true), 0, 32);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
        $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
    }

    /** VAPID (RFC 8292): an ES256 token for the push service of this endpoint. */
    public static function vapid(string $endpoint): string
    {
        [$pem, $pub] = self::keys(); $p = parse_url($endpoint);
        $h = self::b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])); $c = self::b64u(json_encode(['aud' => $p['scheme'] . '://' . $p['host'], 'exp' => time() + 12 * 3600, 'sub' => 'mailto:' . (config('mail.from.address') ?: 'admin@moreorderz.com')]));
        openssl_sign("$h.$c", $der, openssl_pkey_get_private($pem), OPENSSL_ALGO_SHA256);
        $raw = self::derToRaw($der);
        return 'vapid t=' . "$h.$c." . self::b64u($raw) . ', k=' . self::b64u($pub);
    }

    private static function derToRaw(string $der): string
    {
        $o = 3; $rl = ord($der[$o]); $r = substr($der, $o + 1, $rl); $o += 1 + $rl + 1; $sl = ord($der[$o]); $s = substr($der, $o + 1, $sl);
        $fix = fn ($x) => str_pad(ltrim($x, "\0"), 32, "\0", STR_PAD_LEFT);
        return $fix($r) . $fix($s);
    }

    public static ?\Closure $poster = null;      // tests

    public static function sendTo(object $sub, array $msg): int
    {
        $body = self::encrypt(json_encode($msg, JSON_UNESCAPED_UNICODE), self::unb64u((string) $sub->p256dh), self::unb64u((string) $sub->auth));
        $headers = ['Content-Type' => 'application/octet-stream', 'Content-Encoding' => 'aes128gcm', 'TTL' => '86400', 'Urgency' => 'high', 'Authorization' => self::vapid((string) $sub->endpoint)];
        if (self::$poster) return (int) (self::$poster)((string) $sub->endpoint, $headers, $body);
        return \Illuminate\Support\Facades\Http::withHeaders($headers)->timeout(10)->withBody($body, 'application/octet-stream')->post((string) $sub->endpoint)->status();
    }

    /** Every minute: what is new in each person's bell goes to his phones – one push per person. */
    public static function run(): int
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('push_subscriptions') || (string) Settings::get('WEB_PUSH', null, 'ON') === 'OFF') return 0;
        $users = DB::table('push_subscriptions')->distinct()->pluck('user_id'); $sent = 0;
        foreach ($users as $uid) {
            $new = DB::table('tm_notifications')->where('user_id', $uid)->whereNull('pushed_at')->whereNull('read_at')->where('created_at', '>=', now()->subMinutes(30))->orderBy('id')->get(['id', 'user_id', 'task_id', 'text', 'url', 'type']);
            if ($new->isEmpty()) continue;
            DB::table('tm_notifications')->whereIn('id', $new->pluck('id'))->update(['pushed_at' => now()]);
            $f = $new->last(); $n = $new->count();
            // owner 23-12: each push is its own notification (own tag) so it pops on the screen with sound, never quietly replacing the last one
            $msg = ['title' => $n > 1 ? "$n new in " . config('app.name') : (Notify::TYPES[$f->type] ?? config('app.name')), 'body' => mb_strimwidth((string) $f->text, 0, 180, '…'), 'url' => '/' . ltrim((string) ($n > 1 ? '#/home' : ($f->url ?: '#/home')), '/'), 'tag' => 'mo-' . $f->id];
            if ($n === 1 && \Illuminate\Support\Facades\Schema::hasTable('push_actions') && ($acts = PushActions::for($f))) { $msg['actions'] = $acts; $msg['tag'] = 'mo-' . $f->id; }      // owner 19-12 22:12: answer from the notification itself
            foreach (DB::table('push_subscriptions')->where('user_id', $uid)->get() as $s) {
                try { $st = self::sendTo($s, $msg); } catch (\Throwable $e) { $st = 0; report($e); }
                if (in_array($st, [404, 410], true)) DB::table('push_subscriptions')->where('id', $s->id)->delete();      // the phone threw it away
                elseif ($st >= 200 && $st < 300) { DB::table('push_subscriptions')->where('id', $s->id)->update(['last_ok_at' => now(), 'fails' => 0]); $sent++; }
                else DB::table('push_subscriptions')->where('id', $s->id)->increment('fails');
            }
        }
        DB::table('push_subscriptions')->where('fails', '>=', 20)->delete();
        return $sent;
    }
}
