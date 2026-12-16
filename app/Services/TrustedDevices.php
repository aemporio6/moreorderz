<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9.5 (owner 05-12 04:08: "sign in once per device, not every time"). Built on what was there: the sign-in with its second step
 * (AuthController – phone-app code, or the WhatsApp login code of LOGIN_CODE_ROLES), sys_user_sessions (Access::start / touch – each signed-in
 * session, ended by an admin on Setup › Sign-ins) and the device keys of the phone / Chrome extension (Devices – their own door, unchanged).
 *   - a device that passed the second step once is TRUSTED for 30 days, renewed by use: it stays signed in (a new session is made from its key)
 *     and the second step is not asked again on it; a new device – or the same device from another country when the server is told the
 *     country (a CF-IPCountry / X-Country header) – asks again, and the Owner gets a bell;
 *   - the key: 40 random bytes in an httpOnly, Secure, SameSite=Lax cookie (Laravel encrypts it too); the server keeps only its SHA-256;
 *   - a new password or a login switched off ends every trusted device of that login (pw_mark – a fingerprint of the password hash);
 *   - "Sign out" on a device ends its session but keeps the trust (no code next time); "Sign out this device" in the list ends the trust.
 */
class TrustedDevices
{
    public const COOKIE = 'mo_td';
    public const DAYS = 30;
    public const EASY_DAYS = 400;      // Phase 9.6b: the Owner / a Partner – renewed by use, so it does not run out (400 days = the longest a browser keeps a cookie)
    public static function days(?object $u): int { return EasyLogin::is($u) ? self::EASY_DAYS : self::DAYS; }

    private static function mark(object $u): string { return substr(hash('sha256', 'pw|' . (string) $u->password_hash), 0, 16); }
    private static function country(Request $r): ?string { $c = strtoupper((string) ($r->header('CF-IPCountry') ?? $r->header('X-Country') ?? '')); return preg_match('/^[A-Z]{2}$/', $c) && $c !== 'XX' ? $c : null; }
    public static function label(Request $r): string
    {
        $ua = (string) $r->userAgent();
        $os = preg_match('/iPhone|iPad|Android|Windows|Macintosh|Linux/i', $ua, $m) ? ['Macintosh' => 'Mac'][$m[0]] ?? $m[0] : 'Device';
        $br = preg_match('/Edg|OPR|SamsungBrowser|Chrome|Firefox|Safari/i', $ua, $b) ? ['Edg' => 'Edge', 'OPR' => 'Opera', 'SamsungBrowser' => 'Samsung Internet'][$b[0]] ?? $b[0] : 'browser';
        return "$os · $br";
    }

    /** The live trusted device of this browser (any user), or null. */
    public static function current(Request $r): ?object
    {
        $t = (string) $r->cookie(self::COOKIE, ''); if (strlen($t) < 40) return null;
        $d = DB::table('sys_trusted_devices')->where('token_hash', hash('sha256', $t))->whereNull('ended_at')->where('expires_at', '>', now())->first();
        if (! $d) return null;
        $u = DB::table('t_users')->where('id', $d->user_id)->first();
        if (! $u || ! (int) $u->f_active || ! hash_equals($d->pw_mark, self::mark($u))) { self::endRow($d->id, ! $u || ! (int) $u->f_active ? 'LOGIN_OFF' : 'PASSWORD'); return null; }
        return $d;
    }

    /** At sign-in, after the password: may the second step be skipped on this browser? */
    public static function skipsStep(Request $r, object $u): bool
    {
        $d = self::current($r); if (! $d || (int) $d->user_id !== (int) $u->id) return false;
        $c = self::country($r);
        if ($c && $d->country && $c !== $d->country) { self::endRow($d->id, 'NEW_COUNTRY'); self::tellOwner($u, $r, "from another country ($c, was {$d->country})"); return false; }
        return true;
    }

    /** After a full sign-in (password + second step, or a login without one): trust this browser (or renew it). Returns the cookie. */
    public static function trust(Request $r, object $u): \Symfony\Component\HttpFoundation\Cookie
    {
        $d = self::current($r); $exp = now()->addDays(self::days($u));
        if ($d && (int) $d->user_id === (int) $u->id) {
            DB::table('sys_trusted_devices')->where('id', $d->id)->update(['signed_in' => 1, 'session_hash' => Access::hash($r), 'last_used_at' => now(), 'expires_at' => $exp, 'ip' => $r->ip(), 'updated_at' => now()]);
            return self::cookie((string) $r->cookie(self::COOKIE), self::days($u));
        }
        $tok = bin2hex(random_bytes(40));
        DB::table('sys_trusted_devices')->insert(['user_id' => $u->id, 'token_hash' => hash('sha256', $tok), 'pw_mark' => self::mark($u), 'label' => mb_substr(self::label($r), 0, 120), 'ip' => $r->ip(),
            'country' => self::country($r), 'signed_in' => 1, 'session_hash' => Access::hash($r), 'last_used_at' => now(), 'expires_at' => $exp, 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('t_users', (int) $u->id, 'LOGIN', ['trusted_device' => self::label($r)], 'A new device is trusted for ' . self::DAYS . ' days', (int) ($u->fk_id_ent ?? 0));
        self::tellOwner($u, $r, 'on a new device');
        return self::cookie($tok, self::days($u));
    }

    private static function cookie(string $tok, int $days = self::DAYS): \Symfony\Component\HttpFoundation\Cookie
    {
        return cookie(self::COOKIE, $tok, $days * 24 * 60, '/', null, app()->environment('production') || request()->isSecure(), true, false, 'lax');
    }

    /** Every web request without a signed-in session: a trusted, signed-in device signs its person in again (no password, no code). */
    public static function resume(Request $r): bool
    {
        if (Auth::check() || ! $r->hasSession()) return false;
        $d = self::current($r); if (! $d || ! (int) $d->signed_in) return false;
        $u = \App\Models\User::where('id', $d->user_id)->where('f_active', 1)->first(); if (! $u) return false;
        if (LoginApproval::needed($u)) return false;      // owner 06-12: not approved / stopped – the password page asks for approval
        Auth::login($u); $r->session()->regenerate(); $r->session()->put('ent', $u->fk_id_ent);
        Access::start($r, $u);
        DB::table('sys_trusted_devices')->where('id', $d->id)->update(['session_hash' => Access::hash($r), 'last_used_at' => now(), 'expires_at' => now()->addDays(self::days($u)), 'ip' => $r->ip(), 'updated_at' => now()]);
        if (EasyLogin::is($u)) \Illuminate\Support\Facades\Cookie::queue(self::cookie((string) $r->cookie(self::COOKIE), self::EASY_DAYS));
        return true;
    }

    /** Signed-in use renews the 30 days (at most once an hour). */
    public static function renew(Request $r): void
    {
        $d = self::current($r); if (! $d || ! Auth::check() || (int) $d->user_id !== (int) Auth::id()) return;
        if (! $d->last_used_at || strtotime($d->last_used_at) < time() - 3600) { $u = Auth::user();
            DB::table('sys_trusted_devices')->where('id', $d->id)->update(['last_used_at' => now(), 'expires_at' => now()->addDays(self::days($u)), 'ip' => $r->ip(), 'updated_at' => now()]);
            if (EasyLogin::is($u)) \Illuminate\Support\Facades\Cookie::queue(self::cookie((string) $r->cookie(self::COOKIE), self::EASY_DAYS)); }      // the browser keeps it as long as it is used
    }

    /** "Sign out" on the device: its session ends, it stays trusted (no code next time), it does not sign in by itself. */
    public static function signedOut(Request $r): void
    {
        if ($d = self::current($r)) DB::table('sys_trusted_devices')->where('id', $d->id)->update(['signed_in' => 0, 'updated_at' => now()]);
    }

    private static function endRow(int $id, string $why, ?int $by = null): void
    {
        $d = DB::table('sys_trusted_devices')->where('id', $id)->first(); if (! $d || $d->ended_at) return;
        DB::table('sys_trusted_devices')->where('id', $id)->update(['ended_at' => now(), 'end_reason' => $why, 'ended_by' => $by, 'signed_in' => 0, 'updated_at' => now()]);
        if ($d->session_hash) DB::table('sys_user_sessions')->where('session_hash', $d->session_hash)->whereNull('ended_at')->update(['ended_at' => now(), 'end_reason' => 'DEVICE']);
    }

    /** "Sign out this device": the person himself, or the real Owner for anybody. */
    public static function end(int $id, object $by): void
    {
        $d = DB::table('sys_trusted_devices')->where('id', $id)->whereNull('ended_at')->first() ?? throw new \InvalidArgumentException('This device is not signed in.');
        if ((int) $d->user_id !== (int) $by->id && ! SecretLock::realOwner($by)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner signs out somebody else\'s device.');
        self::endRow($id, (int) $d->user_id === (int) $by->id ? 'SIGNED_OUT' : 'BY_OWNER', (int) $by->id);
        Audit::log('t_users', (int) $d->user_id, 'FORCE_LOGOUT', ['device' => $d->label], 'Trusted device signed out', 0);
    }

    /** My devices (or, for the real Owner, everybody's). */
    public static function list(object $u, bool $all = false, ?int $here = null): array
    {
        $all = $all && SecretLock::realOwner($u);
        return DB::table('sys_trusted_devices as d')->join('t_users as u', 'u.id', '=', 'd.user_id')->whereNull('d.ended_at')->where('d.expires_at', '>', now())
            ->when(! $all, fn ($q) => $q->where('d.user_id', $u->id))->orderByDesc('d.last_used_at')
            ->get(['d.id', 'd.user_id', 'u.display_name', 'u.login_id', 'd.label', 'd.ip', 'd.country', 'd.signed_in', 'd.last_used_at', 'd.created_at', 'd.expires_at'])
            ->map(fn ($x) => ['id' => (int) $x->id, 'user_id' => (int) $x->user_id, 'who' => $x->display_name ?: $x->login_id, 'mine' => (int) $x->user_id === (int) $u->id, 'label' => $x->label, 'ip' => $x->ip, 'country' => $x->country,
                'signed_in' => (bool) $x->signed_in, 'here' => (int) $x->id === (int) $here, 'last_used' => $x->last_used_at, 'since' => $x->created_at, 'until' => $x->expires_at])->all();
    }

    private static function tellOwner(object $u, Request $r, string $what): void
    {
        $who = $u->display_name ?: $u->login_id; $txt = "📱 $who signed in $what: " . self::label($r) . ' · ' . $r->ip() . ' – ' . date('d M H:i');
        try { OwnerWatch::signedIn($u, self::label($r), true); } catch (\Throwable $e) { report($e); }      // owner 16-12: on his WhatsApp too
        foreach (DB::table('t_users')->where('role_code', 'OWNER')->whereNull('custom_role')->where('f_active', 1)->pluck('id') as $o) Notify::push((int) $o, 'ACCESS', $txt, '#/me');
    }
}
