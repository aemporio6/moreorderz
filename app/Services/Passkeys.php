<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9.7 (owner 05-12 03:59 "fingerprint"): passkeys – the phone's fingerprint / face, Windows Hello, Touch ID – as the second step.
 * Built on what was there: two-step (TOTP, TwoStep), the sign-in code step (AuthController) and the sensitive-zone door (SecureStep). The 6-digit
 * code stays as the way when the fingerprint is not at hand.
 * WebAuthn, verified here (the package registry is not reachable from this workspace, so no library – a small, careful verifier):
 *   registration – clientDataJSON: type webauthn.create, the one-time challenge of this session, our origin; authenticatorData: rpIdHash =
 *     SHA-256(our host), user present + user verified; the attested credential: its id and its public key (COSE ES256 P-256 or RS256) kept as PEM.
 *     Attestation is asked as "none" (the device maker's certificate is not needed to trust the person's own device).
 *   sign-in / zone door – clientDataJSON: type webauthn.get, the one-time challenge, our origin; authenticatorData: rpIdHash, UP + UV; the
 *     signature over authenticatorData ‖ SHA-256(clientDataJSON) checked with the stored key; the sign counter must go up (a copied key shows).
 * Only the public key, the credential id, the counter and a device name are kept.
 */
class Passkeys
{
    /* ---------- base64url + a small CBOR reader (maps, arrays, byte / text strings, integers) ---------- */
    public static function b64u(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }
    public static function unb64u(string $s): string { $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true); if ($r === false) throw new \InvalidArgumentException('Bad data from the device.'); return $r; }

    public static function cbor(string $d, int &$i = 0): mixed
    {
        if ($i >= strlen($d)) throw new \InvalidArgumentException('Bad data from the device (CBOR).');
        $b = ord($d[$i++]); $major = $b >> 5; $info = $b & 31;
        $len = $info < 24 ? $info : match ($info) { 24 => ord($d[$i++]), 25 => unpack('n', substr($d, ($i += 2) - 2, 2))[1], 26 => unpack('N', substr($d, ($i += 4) - 4, 4))[1], 27 => unpack('J', substr($d, ($i += 8) - 8, 8))[1], default => throw new \InvalidArgumentException('Bad data from the device (CBOR length).') };
        switch ($major) {
            case 0: return $len;
            case 1: return -1 - $len;
            case 2: case 3: $v = substr($d, $i, $len); $i += $len; return $v;
            case 4: $a = []; for ($k = 0; $k < $len; $k++) $a[] = self::cbor($d, $i); return $a;
            case 5: $m = []; for ($k = 0; $k < $len; $k++) { $key = self::cbor($d, $i); $m[$key] = self::cbor($d, $i); } return $m;
            case 7: return match ($info) { 20 => false, 21 => true, 22 => null, default => throw new \InvalidArgumentException('Bad data from the device (CBOR simple).') };
        }
        throw new \InvalidArgumentException('Bad data from the device (CBOR type).');
    }

    /** A COSE key → PEM (ES256 on P-256, or RS256). */
    public static function coseToPem(array $k): array
    {
        $der = fn (int $tag, string $v) => chr($tag) . self::derLen(strlen($v)) . $v;
        if (($k[1] ?? null) === 2 && ($k[3] ?? null) === -7 && ($k[-1] ?? null) === 1 && strlen((string) ($k[-2] ?? '')) === 32 && strlen((string) ($k[-3] ?? '')) === 32) {
            $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $k[-2] . $k[-3];
            return ['pem' => "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n", 'alg' => -7];
        }
        if (($k[1] ?? null) === 3 && ($k[3] ?? null) === -257 && ! empty($k[-1]) && ! empty($k[-2])) {
            $int = fn (string $x) => $der(0x02, (ord($x[0]) & 0x80 ? "\x00" : '') . $x);
            $rsa = $der(0x30, $int($k[-1]) . $int($k[-2]));
            $spki = $der(0x30, hex2bin('300d06092a864886f70d0101010500') . $der(0x03, "\x00" . $rsa));
            return ['pem' => "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n", 'alg' => -257];
        }
        throw new \InvalidArgumentException('This device offers a kind of key the tool does not take (only ES256 / RS256).');
    }
    private static function derLen(int $n): string { return $n < 128 ? chr($n) : ($n < 256 ? "\x81" . chr($n) : "\x82" . pack('n', $n)); }

    /* ---------- where we are ---------- */
    public static function rpId(Request $r): string { return $r->getHost(); }
    public static function origin(Request $r): string { return $r->getSchemeAndHttpHost(); }

    /** clientDataJSON checks (type, the one-time challenge, the origin). */
    private static function client(string $json, string $type, string $challenge, Request $r): void
    {
        $c = json_decode($json, true) ?: throw new \InvalidArgumentException('Bad data from the device.');
        if (($c['type'] ?? '') !== $type) throw new \InvalidArgumentException('The device answered the wrong question.');
        if (! hash_equals($challenge, (string) ($c['challenge'] ?? ''))) throw new \InvalidArgumentException('This answer is not for this request (used already or too old) – try again.');
        if (($c['origin'] ?? '') !== self::origin($r)) throw new \InvalidArgumentException('This answer came from another site – refused.');
    }

    /** authenticatorData: rpIdHash, flags (user present + verified), counter, rest. */
    private static function authData(string $a, Request $r): array
    {
        if (strlen($a) < 37) throw new \InvalidArgumentException('Bad data from the device.');
        if (! hash_equals(hash('sha256', self::rpId($r), true), substr($a, 0, 32))) throw new \InvalidArgumentException('This answer is for another site – refused.');
        $f = ord($a[32]);
        if (! ($f & 0x01) || ! ($f & 0x04)) throw new \InvalidArgumentException('The fingerprint / face was not checked on the device – try again.');
        return ['flags' => $f, 'count' => unpack('N', substr($a, 33, 4))[1], 'rest' => substr($a, 37)];
    }

    private static function challenge(Request $r, string $kind): string { $c = self::b64u(random_bytes(32)); $r->session()->put("pk_$kind", [$c, time()]); return $c; }
    private static function taken(Request $r, string $kind): string { $v = $r->session()->pull("pk_$kind"); if (! $v || time() - $v[1] > 300) throw new \InvalidArgumentException('That took too long – try again.'); return $v[0]; }

    /* ---------- registration ---------- */
    public static function createOptions(Request $r, object $u): array
    {
        $ex = DB::table('sys_passkeys')->where('user_id', $u->id)->pluck('credential_id')->map(fn ($id) => ['type' => 'public-key', 'id' => $id])->all();
        return ['rp' => ['name' => config('app.name'), 'id' => self::rpId($r)], 'user' => ['id' => self::b64u(hash('sha256', 'mo-user|' . $u->id, true)), 'name' => (string) $u->login_id, 'displayName' => (string) ($u->display_name ?: $u->login_id)],
            'challenge' => self::challenge($r, 'reg'), 'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]], 'timeout' => 60000,
            'authenticatorSelection' => ['authenticatorAttachment' => 'platform', 'userVerification' => 'required', 'residentKey' => 'required', 'requireResidentKey' => true], 'attestation' => 'none', 'excludeCredentials' => $ex];
    }

    public static function register(Request $r, object $u, array $in, string $name): array
    {
        $ch = self::taken($r, 'reg');
        $cj = self::unb64u((string) ($in['clientDataJSON'] ?? '')); self::client($cj, 'webauthn.create', $ch, $r);
        $att = self::cbor(self::unb64u((string) ($in['attestationObject'] ?? '')));
        $ad = self::authData((string) ($att['authData'] ?? ''), $r);
        if (! ($ad['flags'] & 0x40)) throw new \InvalidArgumentException('The device sent no key.');
        $rest = $ad['rest']; $idLen = unpack('n', substr($rest, 16, 2))[1]; $credId = substr($rest, 18, $idLen); $i = 0; $cose = self::cbor(substr($rest, 18 + $idLen), $i);
        if ($credId === '' || self::b64u($credId) !== (string) ($in['id'] ?? self::b64u($credId))) throw new \InvalidArgumentException('Bad data from the device.');
        $key = self::coseToPem($cose);
        if (DB::table('sys_passkeys')->where('credential_id', self::b64u($credId))->exists()) throw new \InvalidArgumentException('This fingerprint / face is added already.');
        $id = (int) DB::table('sys_passkeys')->insertGetId(['user_id' => $u->id, 'credential_id' => self::b64u($credId), 'public_key' => $key['pem'], 'alg' => $key['alg'], 'sign_count' => $ad['count'],
            'name' => mb_substr(trim($name) ?: TrustedDevices::label($r), 0, 80), 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('t_users', (int) $u->id, 'UPDATE', ['passkey' => 'added: ' . TrustedDevices::label($r)], 'Fingerprint / face added', (int) ($u->fk_id_ent ?? 0));
        return ['id' => $id];
    }

    /* ---------- sign-in and the zone door ---------- */
    public static function getOptions(Request $r, object $u, string $kind): array
    {
        $allow = DB::table('sys_passkeys')->where('user_id', $u->id)->pluck('credential_id')->map(fn ($id) => ['type' => 'public-key', 'id' => $id])->all();
        if (! $allow) throw new \InvalidArgumentException('No fingerprint / face is added for this login yet.');
        return ['challenge' => self::challenge($r, $kind), 'rpId' => self::rpId($r), 'allowCredentials' => $allow, 'userVerification' => 'required', 'timeout' => 60000];
    }

    /** Owner 19-12 22:03: sign in with the fingerprint / face alone – the phone offers its own keys for this site (no name, no password). */
    public static function firstOptions(Request $r): array
    {
        return ['challenge' => self::challenge($r, 'first'), 'rpId' => self::rpId($r), 'allowCredentials' => [], 'userVerification' => 'required', 'timeout' => 60000];
    }

    /** Whose key answered (and is the answer right): the login, or an error. The key itself is the person (device + fingerprint = both steps). */
    public static function whoAnswered(Request $r, array $in): object
    {
        $pk = DB::table('sys_passkeys')->where('credential_id', (string) ($in['id'] ?? ''))->first() ?? throw new \InvalidArgumentException('This fingerprint / face is not added to any login here – sign in with your password, then add it in My account.');
        $u = DB::table('t_users')->where('id', $pk->user_id)->where('f_active', 1)->first() ?? throw new \InvalidArgumentException('This login is switched off.');
        if (! empty($in['userHandle']) && ! hash_equals(self::b64u(hash('sha256', 'mo-user|' . $u->id, true)), (string) $in['userHandle'])) throw new \InvalidArgumentException('The device named another person – refused.');
        self::verify($r, $u, $in, 'first');
        return $u;
    }

    /** True when the answer is right (the counter is moved on). */
    public static function verify(Request $r, object $u, array $in, string $kind): bool
    {
        $ch = self::taken($r, $kind);
        $pk = DB::table('sys_passkeys')->where('user_id', $u->id)->where('credential_id', (string) ($in['id'] ?? ''))->first() ?? throw new \InvalidArgumentException('This fingerprint / face is not added for this login.');
        $cj = self::unb64u((string) ($in['clientDataJSON'] ?? '')); self::client($cj, 'webauthn.get', $ch, $r);
        $a = self::unb64u((string) ($in['authenticatorData'] ?? '')); $ad = self::authData($a, $r);
        $sig = self::unb64u((string) ($in['signature'] ?? ''));
        if (openssl_verify($a . hash('sha256', $cj, true), $sig, $pk->public_key, OPENSSL_ALGO_SHA256) !== 1) throw new \InvalidArgumentException('The fingerprint answer does not match – refused.');
        if (($ad['count'] || $pk->sign_count) && $ad['count'] <= (int) $pk->sign_count) {
            Audit::log('t_users', (int) $u->id, 'DENIED', ['passkey' => 'counter went back – a copied key?'], null, (int) ($u->fk_id_ent ?? 0));
            foreach (DB::table('t_users')->where('role_code', 'OWNER')->whereNull('custom_role')->where('f_active', 1)->pluck('id') as $o) Notify::push((int) $o, 'ACCESS', '⚠ A fingerprint key of ' . ($u->display_name ?: $u->login_id) . ' answered with an old counter – refused (a copied key?)', '#/me');
            throw new \InvalidArgumentException('This device answered with an old counter – refused (the Owner is told).');
        }
        DB::table('sys_passkeys')->where('id', $pk->id)->update(['sign_count' => $ad['count'], 'last_used_at' => now(), 'updated_at' => now()]);
        return true;
    }

    public static function list(object $u): array
    {
        return DB::table('sys_passkeys')->where('user_id', $u->id)->orderByDesc('created_at')->get(['id', 'name', 'created_at', 'last_used_at'])->map(fn ($p) => (array) $p)->all();
    }
    public static function count(object $u): int { return (int) DB::table('sys_passkeys')->where('user_id', $u->id)->count(); }

    public static function remove(object $u, int $id): void
    {
        $n = DB::table('sys_passkeys')->where('id', $id)->where('user_id', $u->id)->delete();
        if (! $n) throw new \InvalidArgumentException('Not found.');
        Audit::log('t_users', (int) $u->id, 'UPDATE', ['passkey' => 'removed'], 'Fingerprint / face removed', (int) ($u->fk_id_ent ?? 0));
    }
}
