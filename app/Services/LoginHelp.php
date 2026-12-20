<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 10-12 08:41: "jab bhi kisi ke login ka masla ho fauran pata chal jaye – yeh masla hai, yahan se theek karo".
 * Every login that cannot get in, with the reason in plain words and ONE button that fixes it. Shown on the Owner's Today,
 * on top of Security, and the Owner gets a bell the moment a sign-in is refused. Reads the sign-in log; a fix is logged like any change.
 */
class LoginHelp
{
    /** [user id, name, login, role, problem, since, fix => [key, label] | null, go => [label, url] | null] */
    public static function problems(): array
    {
        $out = []; $since = now()->subDays(14);
        $fails = DB::table('sys_audit_log')->where('table_name', 't_users')->where('action', 'LOGIN_FAIL')->where('created_at', '>=', $since)->orderByDesc('id')->limit(500)->get(['record_id', 'reason', 'changes_json', 'created_at'])->groupBy('record_id');
        foreach (DB::table('t_users')->where('f_active', 1)->orderBy('display_name')->get() as $u) {
            if ($u->role_code === 'OWNER' && ! $u->custom_role) continue;
            $f = collect($fails[$u->id] ?? [])->filter(fn ($x) => ! $u->last_login_at || $x->created_at > $u->last_login_at)->values();      // only what happened after his last good sign-in
            $last = $f->first(); $why = $last ? (string) ($last->reason ?: (json_decode((string) $last->changes_json, true)['reason'] ?? 'wrong password')) : null;
            $row = fn (string $problem, ?array $fix, ?array $go) => ['id' => (int) $u->id, 'name' => $u->display_name ?: $u->login_id, 'login' => $u->login_id, 'role' => $u->custom_role ?: $u->role_code, 'problem' => $problem, 'tries' => $f->count(), 'since' => $last->created_at ?? null, 'fix' => $fix, 'go' => $go];
            if (strtoupper((string) $u->role_code) === 'PARTNER' && ($block = PartnerOnboarding::blocked($u))) {
                $out[] = $row('Cannot sign in – partner papers are not complete. ' . trim(str_replace('Partner Account is blocked until onboarding is complete.', '', $block)), ['ONBOARDING', 'Let him in now (papers can follow)'], ['Add the papers', '#/partner/' . (int) ($u->fk_id_account ?: 0)]); continue; }
            if (! empty($u->access_until) && $u->access_until < date('Y-m-d')) { $out[] = $row('His access ended on ' . $u->access_until . ' – he only looks.', ['EXTEND', 'Give 1 more year'], ['Access card', '#/access/' . $u->id]); continue; }
            if (! empty($u->access_stopped_at)) { $out[] = $row('You stopped this login.', ['UNSTOP', 'Let him sign in again'], null); continue; }
            if (DB::table('sys_login_requests')->where('user_id', $u->id)->where('status', 'PENDING')->exists()) { $out[] = $row('Signed in and waits for your approval.', null, ['Approve', '#/login-approvals']); continue; }
            if (empty($u->password_hash)) { $out[] = $row('Has no password yet – he never opened his invitation.', null, ['Send the sign-in link', '#/access/' . $u->id]); continue; }
            if ($last && str_contains($why, 'address not allowed')) { $out[] = $row('Refused: he signs in from a network that is not allowed for him.', null, ['Open his access', '#/access/' . $u->id]); continue; }
            if ($f->count() >= 3) { $out[] = $row($f->count() . ' wrong passwords since his last sign-in – he may have forgotten it.', null, ['Send a new sign-in link', '#/access/' . $u->id]); continue; }
        }
        usort($out, fn ($a, $b) => [(int) ! $a['fix'], -$a['tries']] <=> [(int) ! $b['fix'], -$b['tries']]);      /* what one press fixes, and who is trying right now, first */
        return $out;
    }

    /** One press on the button. Only the real Owner. */
    public static function fix(int $userId, string $key, object $by): string
    {
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('Person not found.');
        $name = $u->display_name ?: $u->login_id;
        switch ($key) {
            case 'ONBOARDING': ApprovalSkips::save($userId, ['ONBOARDING' => true], $by); return "$name can sign in now – the missing papers stay on his partner page as to-do.";
            case 'EXTEND': $d = date('Y-m-d', strtotime('+1 year')); DB::table('t_users')->where('id', $userId)->update(['access_until' => $d]); Audit::log('t_users', $userId, 'UPDATE', ['access_until' => [$u->access_until, $d]], 'Sign-in help: 1 more year'); Perm::flush(); return "$name has access until $d.";
            case 'UNSTOP': DB::table('t_users')->where('id', $userId)->update(['access_stopped_at' => null]); Audit::log('t_users', $userId, 'UPDATE', ['access_stopped_at' => [$u->access_stopped_at, null]], 'Sign-in help: let in again'); return "$name may sign in again.";
        }
        throw new \InvalidArgumentException('Unknown fix.');
    }

    /** The moment a sign-in is refused for a reason only the Owner can clear: a bell to every Owner (once an hour per login). */
    public static function tell(object $u, string $why): void
    {
        try {
            OwnerWatch::stuck($u, $why);      // owner 16-12: on his WhatsApp too
            $k = 'loginhelp:' . $u->id; if (\Illuminate\Support\Facades\Cache::get($k)) return; \Illuminate\Support\Facades\Cache::put($k, 1, 3600);
            foreach (Owners::ids() as $o) Notify::push($o, 'ACCESS', '🚪 ' . ($u->display_name ?: $u->login_id) . ' could not sign in: ' . mb_substr($why, 0, 140) . ' – fix it with one press', '#/security');
        } catch (\Throwable $e) {}
    }

    public static function todayLines(object $u, int $ent): array
    {
        if (! SecretLock::realOwner($u)) return [];
        $out = [];
        // owner 20-12 (sign-in without a password, part 6): the Owner's own account must never be locked – two keys, so one lost still opens
        $keys = self::ownerKeys($u);
        if ($keys < 2) $out[] = Today::line('loginhelp', 'check', 'Add a second key to your own sign-in', 'You have ' . $keys . ' of 2. Lose your phone and a second key still opens your account: add your fingerprint / face on a second phone or computer, or make recovery codes and keep them safe.', '#/me', 'Add a key', null, 90);
        $p = self::problems();
        if ($p) $out[] = Today::line('loginhelp', 'check', count($p) . ' login' . (count($p) > 1 ? 's' : '') . ' cannot get in', $p[0]['name'] . ': ' . mb_substr($p[0]['problem'], 0, 110), '#/security', 'Fix', null, 85);
        return $out;
    }

    /** Ways the Owner can open his own account: each fingerprint / face (passkey), the phone code app, and his recovery codes (as one key). */
    public static function ownerKeys(object $u): int
    {
        $r = DB::table('t_users')->where('id', $u->id)->first(['totp_secret', 'recovery_codes']);
        return Passkeys::count($u) + (! empty($r->totp_secret) ? 1 : 0) + (count(json_decode((string) ($r->recovery_codes ?? ''), true) ?: []) > 0 ? 1 : 0);
    }
}
