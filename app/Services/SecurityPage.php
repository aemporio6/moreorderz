<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Phase 9.9 (owner 05-12 04:08): ONE security page for the real Owner (#/security). Nothing is copied – every part comes from the
 * service that owns it: access (AccessCards / SecretLock / ViewOnly / ExportLog), two-step (TwoStep), fingerprints (Passkeys),
 * devices (TrustedDevices), who looked at what (the REVEAL lines of the audit log), who took out what (ExportLog), backups (BackupHealth).
 * One press: sign out every device of a person, or switch a login off (never a real Owner, never himself).
 */
class SecurityPage
{
    public static function page(object $me): array
    {
        $ent = (int) Context::ent();
        $two = collect(TwoStep::overview())->keyBy('id');
        $dev = collect(TrustedDevices::list($me, true));
        $people = DB::table('t_users')->orderByDesc('f_active')->orderByRaw("role_code = 'OWNER' DESC")->orderBy('display_name')->get()->map(function ($u) use ($two, $dev) {
            $owner = $u->role_code === 'OWNER' && ! $u->custom_role;
            return ['id' => (int) $u->id, 'name' => $u->display_name ?: $u->login_id, 'login' => $u->login_id, 'role' => $u->custom_role ?: $u->role_code, 'owner' => $owner, 'active' => (bool) $u->f_active,
                'person' => $u->fk_id_account ? (int) $u->fk_id_account : null, 'view_only' => ViewOnly::is($u), 'secrets' => SecretLock::may($u), 'export' => ExportLog::may($u),
                'until' => $u->access_until, 'expired' => ! empty($u->access_until) && $u->access_until < date('Y-m-d'), 'approve_limit' => $u->approve_limit,
                'two_step' => ! empty($u->totp_secret), 'recovery_left' => $two[(int) $u->id]['recovery_left'] ?? 0, 'fingerprints' => Passkeys::count($u),
                'devices' => $dev->where('user_id', (int) $u->id)->count(), 'last_login' => $u->last_login_at, 'easy' => EasyLogin::is($u)];
        })->values();
        $act = $people->where('active', true);
        return [
            'people' => $people,
            'devices' => $dev->values(),
            'reveals' => self::reveals($ent, 30),
            'exports' => ExportLog::latest(30),
            'backup' => BackupHealth::check(),
            'counts' => ['logins' => $act->count(), 'no_two_step' => $act->where('two_step', false)->count(), 'no_fingerprint' => $act->where('fingerprints', 0)->count(), 'secrets' => $act->where('secrets', true)->where('owner', false)->count(),
                'no_export' => $act->where('export', false)->count(), 'view_only' => $act->where('view_only', true)->count(), 'devices' => $dev->count(), 'unusual' => (int) DB::table('sys_exports')->whereNotNull('unusual')->whereNull('seen_at')->count()],
            'me' => (int) $me->id,
        ];
    }

    /** Who looked at what: every REVEAL line (shown, refused, empty) – never the value. Also read by the compliance page. */
    public static function reveals(?int $ent, int $limit = 20): array
    {
        return DB::table('sys_audit_log as l')->leftJoin('t_users as u', 'u.id', '=', 'l.user_id')->where('l.action', 'REVEAL')->when($ent, fn ($x) => $x->where('l.fk_id_ent', $ent))->orderByDesc('l.id')->limit($limit)
            ->get(['l.created_at', 'l.table_name', 'l.record_id', 'l.changes_json', 'u.login_id', 'u.display_name'])->map(function ($x) {
                $j = json_decode((string) $x->changes_json, true) ?: []; $fk = RecordService::formOfTable((string) $x->table_name);
                return ['at' => $x->created_at, 'table' => $x->table_name, 'id' => $x->record_id, 'who' => $x->login_id, 'name' => $x->display_name ?: $x->login_id, 'what' => RecordService::refText((string) $x->table_name, (int) $x->record_id),
                    'field_label' => $fk ? Registry::labelOf($fk, (string) ($j['field'] ?? '')) : null, 'field' => $j['field'] ?? '', 'result' => $j['result'] ?? ''];
            })->all();
    }

    /** One press: every trusted device of this person signed out (and his open sign-ins ended). */
    public static function signOutAll(int $userId, object $by): int
    {
        if (! SecretLock::realOwner($by)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner signs out somebody else.');
        $n = 0;
        foreach (DB::table('sys_trusted_devices')->where('user_id', $userId)->whereNull('ended_at')->pluck('id') as $id) { TrustedDevices::end((int) $id, $by); $n++; }
        $s = DB::table('sys_user_sessions')->where('user_id', $userId)->whereNull('ended_at')->update(['ended_at' => now(), 'end_reason' => 'BY_OWNER']);
        if ((int) $userId !== (int) $by->id) DB::table('t_users')->where('id', $userId)->update(['remember_token' => null]);
        Audit::log('t_users', $userId, 'FORCE_LOGOUT', ['devices' => $n, 'sign_ins' => $s], 'Security page: every device signed out', (int) Context::ent());
        return $n + $s;
    }

    /** One press: the login is switched off – it cannot sign in, every device and sign-in ends. Never a real Owner, never himself. */
    public static function switchLogin(int $userId, bool $on, object $by): string
    {
        if (! SecretLock::realOwner($by)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner switches a login off.');
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('Login not found.');
        if ((int) $u->id === (int) $by->id) throw new \InvalidArgumentException('You cannot switch off your own login.');
        if (! $on && $u->role_code === 'OWNER' && ! $u->custom_role) throw new \InvalidArgumentException('An Owner login is never switched off from here – an Owner can never be locked out.');
        if ((bool) $u->f_active === $on) return $on ? 'Already on' : 'Already off';
        DB::table('t_users')->where('id', $userId)->update(['f_active' => $on ? 1 : 0] + ($on ? [] : ['remember_token' => null]));
        Audit::log('t_users', $userId, 'UPDATE', ['f_active' => [(int) $u->f_active, $on ? 1 : 0]], $on ? 'Security page: login switched on again' : 'Security page: login switched off', (int) Context::ent());
        if ($on) return 'Login switched on – he signs in again (two-step as before).';
        $ended = self::signOutAll($userId, $by);
        Perm::flush();
        return 'Login switched off – he cannot sign in' . ($ended ? ", $ended sign-in(s) ended" : '') . '.';
    }
}
