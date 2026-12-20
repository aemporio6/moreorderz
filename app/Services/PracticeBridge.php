<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 20-12 04:29: signed in at the real tool but the practice copy will not let him in (nothing leaves the copy – no link, no code, no approval reaches him).
 * "Open the practice copy" in the real tool gives a one-time key (2 minutes, once, signed) that the copy checks and signs the SAME person in.
 * The two databases stay apart; the key is a file of the real tool on the same server that the copy can read. Every entry is in the history.
 */
class PracticeBridge
{
    private static function path(): string
    {
        return Sandbox::site() ? (string) (config('app.practice_bridge_key') ?: dirname(base_path()) . '/moreorderz_app/storage/app/practice_bridge.key') : storage_path('app/practice_bridge.key');
    }

    private static function key(): string
    {
        $p = self::path();
        if (! is_file($p)) { if (Sandbox::site()) throw new \RuntimeException('Open the practice copy once from the real tool (My account › Open the practice copy).'); file_put_contents($p, bin2hex(random_bytes(32))); @chmod($p, 0600); }
        return trim((string) file_get_contents($p));
    }

    private static function b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

    /** The real tool: a key for the signed-in person (only his own login). */
    public static function make(object $u): string
    {
        if (Sandbox::site()) throw new \RuntimeException('This is the practice copy already.');
        $p = self::b64(json_encode(['u' => (int) $u->id, 'l' => (string) $u->login_id, 'e' => time() + 120, 'n' => bin2hex(random_bytes(16))]));
        Audit::log('t_users', (int) $u->id, 'UPDATE', ['for' => [null, 'practice copy']], 'one-time key to open the practice copy', (int) ($u->fk_id_ent ?? 0));
        return $p . '.' . self::b64(hash_hmac('sha256', $p, self::key(), true));
    }

    /** The practice copy: the person the key is for, or a plain reason. */
    public static function check(string $token): object
    {
        if (! Sandbox::site()) throw new \RuntimeException('Only the practice copy takes this key.');
        [$p, $sig] = array_pad(explode('.', $token, 2), 2, '');
        if ($p === '' || ! hash_equals(self::b64(hash_hmac('sha256', $p, self::key(), true)), $sig)) throw new \RuntimeException('This key is not right – open the practice copy again from the real tool.');
        $d = json_decode(base64_decode(strtr($p, '-_', '+/')), true) ?: [];
        if (($d['e'] ?? 0) < time()) throw new \RuntimeException('This key is older than 2 minutes – open the practice copy again from the real tool.');
        if (DB::table('mo_bridge_nonces')->where('nonce', (string) ($d['n'] ?? ''))->exists()) throw new \RuntimeException('This key was used already – open the practice copy again from the real tool.');
        DB::table('mo_bridge_nonces')->insert(['nonce' => (string) $d['n'], 'user_id' => (int) ($d['u'] ?? 0), 'created_at' => now()]);
        $u = \App\Models\User::where('id', (int) ($d['u'] ?? 0))->where('f_active', 1)->first();
        if (! $u || strcasecmp((string) $u->login_id, (string) ($d['l'] ?? '')) !== 0) throw new \RuntimeException('Your login is not in the practice copy (or has another e-mail there) – the practice copy is refreshed from the real tool; ask the Owner.');
        return $u;
    }
}
