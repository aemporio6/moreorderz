<?php

namespace App\Services;

use App\Services\Connect\Connections;
use App\Services\Connect\Messenger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Owner 06-12 19:42–19:49: every login except the Owner's own needs his approval ONCE.
 *  - The person signs in → "Waiting for approval" (the page goes on by itself when approved – no second password).
 *  - The Owner logins (and the people behind them, e.g. M Aashiq) get it on WhatsApp (Approve / Refuse buttons inside the 24-hour window,
 *    else "reply YES 1234 / NO 1234" waiting for their next message), by e-mail with a link, and on the bell. Whoever answers first decides;
 *    the others are told.
 *  - One open request per login (pressing again does not send it again); one reminder after LOGIN_REMIND_HOURS (12);
 *    after LOGIN_REQUEST_HOURS (48) it is EXPIRED and can no longer be approved – the person asks again.
 *  - Approved once = he comes and goes freely until the Owner presses Stop (Users page, or WhatsApp "STOP <login>") – then every
 *    sign-in and device ends at once and he needs a new approval.
 *  - Smart notes on every request: new network, many wrong passwords, night time, new device, a login that was stopped before.
 * Choice LOGIN_APPROVAL (ON / OFF). Never for a real Owner.
 */
class LoginApproval
{
    public const OPEN = ['PENDING'];

    public static function on(?int $ent = null): bool { return Choices::get('LOGIN_APPROVAL', $ent ?: 1) !== 'OFF'; }
    public static function hours(?int $ent = null): int { return max(1, (int) (Settings::get('LOGIN_REQUEST_HOURS', $ent ?: 1) ?: 48)); }
    public static function remindHours(?int $ent = null): int { return max(1, (int) (Settings::get('LOGIN_REMIND_HOURS', $ent ?: 1) ?: 12)); }

    public static function exempt(object $u): bool
    {
        return ($u->role_code ?? '') === 'OWNER' && ! ($u->custom_role ?? null);
    }

    /** Does this login still need the Owner's approval? */
    public static function needed(object $u): bool
    {
        if (config('app.practice')) return false;      // owner 19-12: nobody waits for an approval on the practice copy
        if (self::exempt($u) || ! self::on((int) ($u->fk_id_ent ?? 1))) return false;
        return ! ($u->access_approved_at ?? null);
    }

    /**
     * Owner 20-12 (sign-in without a password, part 3): an approved login on a phone / computer it has not used before asks again.
     * Known = this browser carries his live trusted-device mark, or he has signed in before with the same device kind from the same network.
     */
    public static function newDevice(object $u, Request $r): bool
    {
        if (config('app.practice') || self::exempt($u) || ! self::on((int) ($u->fk_id_ent ?? 1)) || ! ($u->access_approved_at ?? null)) return false;
        if (Choices::get('LOGIN_APPROVAL_NEW_DEVICE', (int) ($u->fk_id_ent ?? 1)) === 'OFF') return false;
        $t = TrustedDevices::current($r); if ($t && (int) $t->user_id === (int) $u->id) return false;
        return ! DB::table('sys_user_sessions')->where('user_id', $u->id)->where('device_label', self::device((string) $r->userAgent()))->where('ip', (string) $r->ip())->exists();
    }

    /** The person himself is told that a new device asked to sign in with his login (never the code or link). */
    public static function tellPerson(object $u, Request $r): void
    {
        $text = 'MoreOrderz: a new ' . self::device((string) $r->userAgent()) . ' (network ' . $r->ip() . ') asked to sign in with your login ' . $u->login_id . ' at ' . now()->setTimezone('Asia/Karachi')->format('d M H:i') . '. If it was not you, tell the Owner at once – it cannot get in without his approval.';
        $ent = (int) ($u->fk_id_ent ?? 0); $acc = $u->fk_id_account ? (int) $u->fk_id_account : null;
        if ($acc && ($wa = Messenger::whatsappOf($acc))) Messenger::queueText($ent, $acc, $wa, $text, 't_users', (int) $u->id);
        if (filter_var($u->login_id, FILTER_VALIDATE_EMAIL)) Messenger::queueEmail($ent, $acc, (string) $u->login_id, 'A new device asked to sign in', $text, null, 'NEW_DEVICE', 't_users', (int) $u->id);
    }

    /** The Owner logins that approve. */
    public static function approvers(int $ent): \Illuminate\Support\Collection
    {
        return DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->whereNull('custom_role')->get();
    }

    private static function device(string $ua): string
    {
        return (preg_match('/iPhone|iPad|Android/i', $ua, $m) ? $m[0] : (preg_match('/Windows|Macintosh|Linux/i', $ua, $m) ? $m[0] : 'Device')) . ' · '
            . (preg_match('/Edg|OPR|Chrome|Firefox|Safari/i', $ua, $b) ? ['Edg' => 'Edge', 'OPR' => 'Opera'][$b[0]] ?? $b[0] : 'browser');
    }

    /** What the Owner should notice (never decides for him). */
    public static function risk(object $u, string $ip, string $device): array
    {
        $notes = [];
        $seenIp = DB::table('sys_user_sessions')->where('user_id', $u->id)->where('ip', $ip)->exists() || DB::table('sys_login_requests')->where('user_id', $u->id)->where('ip', $ip)->where('status', 'APPROVED')->exists();
        $seenDev = DB::table('sys_user_sessions')->where('user_id', $u->id)->where('device_label', $device)->exists();
        $fails = DB::table('sys_login_attempts')->where('login_id', $u->login_id)->where('f_success', 0)->where('created_at', '>=', now()->subDay())->count();
        $hour = (int) now()->setTimezone('Asia/Karachi')->format('G');
        if (! $seenIp) $notes[] = ['warn', 'A network (IP ' . $ip . ') this login has not used before'];
        if (! $seenDev) $notes[] = ['warn', 'A phone / computer this login has not used before (' . $device . ')'];
        if ($fails >= 3) $notes[] = ['bad', $fails . ' wrong passwords in the last 24 hours'];
        if ($hour < 6) $notes[] = ['warn', 'Night time in Pakistan (' . now()->setTimezone('Asia/Karachi')->format('H:i') . ')'];
        if (DB::table('t_users')->where('id', $u->id)->value('access_stopped_at')) $notes[] = ['warn', 'This login was stopped before'];
        if (! $notes) $notes[] = ['ok', 'Nothing unusual'];
        return $notes;
    }

    /** The person signed in with the right password: his open request (made once, refreshed on every try). */
    public static function request(Request $r, object $u): object
    {
        $ent = (int) ($u->fk_id_ent ?? 1); $ua = (string) $r->userAgent(); $dev = self::device($ua); $ip = (string) $r->ip();
        $open = DB::table('sys_login_requests')->where('user_id', $u->id)->where('status', 'PENDING')->where('expires_at', '>', now())->orderByDesc('id')->first();
        if ($open) {
            DB::table('sys_login_requests')->where('id', $open->id)->update(['tries' => (int) $open->tries + 1, 'ip' => $ip, 'device' => $dev, 'user_agent' => mb_substr($ua, 0, 255)]);
            return DB::table('sys_login_requests')->where('id', $open->id)->first();
        }
        do { $code = (string) random_int(1000, 9999); } while (DB::table('sys_login_requests')->where('status', 'PENDING')->where('code', $code)->exists());
        $token = bin2hex(random_bytes(20));
        $id = DB::table('sys_login_requests')->insertGetId(['fk_id_ent' => $ent, 'user_id' => $u->id, 'code' => $code, 'token_hash' => hash('sha256', $token), 'status' => 'PENDING', 'ip' => $ip, 'device' => $dev,
            'user_agent' => mb_substr($ua, 0, 255), 'risk_json' => json_encode(self::risk($u, $ip, $dev)), 'tries' => 1, 'created_at' => now(), 'expires_at' => now()->addHours(self::hours($ent))]);
        Audit::log('t_users', (int) $u->id, 'UPDATE', ['login_request' => [null, $id]], 'Asked for the Owner\'s approval to sign in', $ent);
        $req = DB::table('sys_login_requests')->where('id', $id)->first();
        self::tell($req, false);
        return $req;
    }

    private static function who(object $req): array
    {
        $u = DB::table('t_users')->where('id', $req->user_id)->first();
        $role = ucfirst(strtolower(str_replace('_', ' ', (string) ($u->role_code ?? '')))) . ((int) ($u->view_only ?? 0) ? ' · view only' : '');
        return [$u, trim((string) ($u->display_name ?: $u->login_id)), $role];
    }

    public static function text(object $req, bool $reminder = false): string
    {
        [$u, $name, $role] = self::who($req); $notes = json_decode((string) $req->risk_json, true) ?: [];
        $ic = ['ok' => '🟢', 'warn' => '⚠️', 'bad' => '🔴'];
        $left = max(1, (int) ceil((strtotime((string) $req->expires_at) - now()->getTimestamp()) / 3600));
        return ($reminder ? "Reminder – still waiting\n" : '') . "🔐 MoreOrderz – sign-in request\n\n"
            . "$name ($u->login_id) · $role\n" . $req->device . ' · ' . now()->parse((string) $req->created_at)->setTimezone('Asia/Karachi')->format('j M H:i') . " (Pakistan)\n"
            . implode("\n", array_map(fn ($n) => ($ic[$n[0]] ?? '•') . ' ' . $n[1], $notes))
            . "\n\nReply YES $req->code to let in · NO $req->code to refuse.\nOne approval is enough – after that he signs in freely until you stop him. This request ends in $left hours.";
    }

    /** Tell every approver: WhatsApp (buttons inside the 24-hour window, else the reply-code text that waits for his next message), e-mail, bell. */
    public static function tell(object $req, bool $reminder): int
    {
        $ent = (int) $req->fk_id_ent ?: 1; $text = self::text($req, $reminder); [, $name] = self::who($req); $n = 0;
        $link = rtrim((string) config('app.url'), '/') . '/#/login-approvals?r=' . $req->id;
        foreach (self::approvers($ent) as $a) {
            Notify::push((int) $a->id, 'ACCESS', ($reminder ? 'Still waiting: ' : '') . "$name asks to sign in – approve or refuse", '#/login-approvals?r=' . $req->id); $n++;
            $acc = (int) ($a->fk_id_account ?? 0);
            $mail = $acc ? Messenger::emailOf($acc, true) : null; if (! $mail && filter_var((string) $a->login_id, FILTER_VALIDATE_EMAIL)) $mail = (string) $a->login_id;
            if ($mail && Messenger::emailReady($ent)) { Messenger::queueEmail($ent, $acc ?: null, $mail, "Sign-in request: $name", $text . "\n\nApprove or refuse here: $link", null, 'LOGIN_APPROVAL', 'sys_login_requests', (int) $req->id, 'LA:' . $req->id . ':' . ($reminder ? 'r' : 'n') . ':' . $a->id); $n++; }
            $wa = $acc ? Messenger::whatsappOf($acc, true) : null; if (! $wa) continue;
            $sent = false;
            if (TmQueue::inWindow($acc) && ($c = Messenger::waConnection($ent))) {
                try { $ad = Connections::adapter($c);
                    if (method_exists($ad, 'sendButtons')) { $pid = $ad->sendButtons($wa, $text, [['LA:A:' . $req->id, '✅ Approve'], ['LA:R:' . $req->id, '❌ Refuse']]);
                        DB::table('tm_messages')->insert(['fk_id_ent' => $ent, 'fk_id_account' => $acc, 'user_id' => $a->id, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => $wa, 'text' => $text, 'rule_code' => 'LOGIN_APPROVAL',
                            'status' => 'SENT', 'provider_id' => $pid, 'sent_at' => now(), 'created_at' => now(), 'event_key' => 'LA:' . $req->id . ':wa:' . ($reminder ? 'r' : 'n') . ':' . $a->id, 'retry_count' => 0, 'from_address' => 'WhatsApp · ' . $c->label, 'billable' => 0, 'link_table' => 'sys_login_requests', 'link_id' => $req->id]);
                        $sent = true; }
                } catch (\Throwable $e) { report($e); }
            }
            if (! $sent) Messenger::queueText($ent, $acc, $wa, $text, 'sys_login_requests', (int) $req->id);      // outside the 24 hours: it waits for his next message (free) – the e-mail and the bell are there meanwhile
            $n++;
        }
        return $n;
    }

    /** Approve or refuse (Owner only; only while open). $via APP / WHATSAPP / EMAIL. */
    public static function decide(int $id, bool $yes, object $by, string $via = 'APP'): array
    {
        if (! SecretLock::realOwner($by) && ! self::exempt($by)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner approves a sign-in.');
        $req = DB::table('sys_login_requests')->where('id', $id)->first() ?? throw new \InvalidArgumentException('That request is not known.');
        [$u, $name] = self::who($req);
        if ($req->status !== 'PENDING') return ['ok' => false, 'message' => "$name's request was already " . strtolower($req->status) . ($req->decided_by ? ' by ' . (DB::table('t_users')->where('id', $req->decided_by)->value('display_name') ?: 'the Owner') : '') . '.'];
        if (strtotime((string) $req->expires_at) <= now()->getTimestamp()) { DB::table('sys_login_requests')->where('id', $id)->update(['status' => 'EXPIRED']); return ['ok' => false, 'message' => "$name's request ran out (" . self::hours((int) $req->fk_id_ent) . ' hours). He has to ask again.']; }
        DB::table('sys_login_requests')->where('id', $id)->update(['status' => $yes ? 'APPROVED' : 'REFUSED', 'decided_at' => now(), 'decided_by' => $by->id, 'decided_via' => $via]);
        if ($yes) DB::table('t_users')->where('id', $req->user_id)->update(['access_approved_at' => now(), 'access_approved_by' => $by->id, 'access_stopped_at' => null]);
        if ($yes && ! empty($u->signup_at) && empty($u->access_approved_at) && $via !== 'APP') foreach (self::approvers((int) $req->fk_id_ent ?: 1) as $a) Notify::push((int) $a->id, 'ACCESS', "$name made his own login and is approved – he is a view-only VA until you give his role and person (his access page).", '#/access/' . $req->user_id);      // Rule 0: approved by WhatsApp YES – the role still to give
        Audit::log('t_users', (int) $req->user_id, 'UPDATE', ['sign_in_approval' => [null, $yes ? 'APPROVED' : 'REFUSED']], ($yes ? 'Sign-in approved' : 'Sign-in refused') . ' by ' . ($by->display_name ?? 'the Owner') . " ($via)", (int) $req->fk_id_ent);
        $byName = $by->display_name ?: 'the Owner';
        foreach (self::approvers((int) $req->fk_id_ent ?: 1) as $a) if ((int) $a->id !== (int) $by->id) Notify::push((int) $a->id, 'ACCESS', "$name's sign-in was " . ($yes ? 'approved' : 'refused') . " by $byName", '#/login-approvals?r=' . $id);
        return ['ok' => true, 'message' => $yes ? "✅ $name is let in. He signs in freely from now on – until you stop him." : "❌ $name's sign-in is refused.", 'status' => $yes ? 'APPROVED' : 'REFUSED'];
    }

    /** Stop a login: no more signing in, every sign-in and device ends now; a new approval is needed. Never an Owner. */
    public static function stop(int $userId, object $by, string $via = 'APP'): array
    {
        if (! SecretLock::realOwner($by) && ! self::exempt($by)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner stops a login.');
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('Login not found.');
        if (self::exempt($u)) throw new \InvalidArgumentException('An Owner login is never stopped here.');
        DB::table('t_users')->where('id', $userId)->update(['access_approved_at' => null, 'access_approved_by' => null, 'access_stopped_at' => now(), 'remember_token' => null]);
        DB::table('sys_login_requests')->where('user_id', $userId)->where('status', 'PENDING')->update(['status' => 'REFUSED', 'decided_at' => now(), 'decided_by' => $by->id, 'decided_via' => $via]);
        $s = DB::table('sys_user_sessions')->where('user_id', $userId)->whereNull('ended_at')->update(['ended_at' => now(), 'end_reason' => 'STOPPED', 'ended_by' => $by->id]);
        $d = 0; foreach (DB::table('sys_trusted_devices')->where('user_id', $userId)->whereNull('ended_at')->pluck('id') as $tid) { TrustedDevices::end((int) $tid, $by); $d++; }
        Audit::log('t_users', $userId, 'FORCE_LOGOUT', ['access' => ['APPROVED', 'STOPPED'], 'sign_ins' => $s, 'devices' => $d], 'Access stopped by ' . ($by->display_name ?? 'the Owner') . " ($via)", (int) ($u->fk_id_ent ?? 0));
        return ['ok' => true, 'message' => '⛔ ' . ($u->display_name ?: $u->login_id) . " is stopped – signed out everywhere ($s sign-in(s), $d device(s)). He needs your approval again."];
    }

    /** Hourly: requests past their hours are EXPIRED; one reminder for a request still open after LOGIN_REMIND_HOURS. */
    public static function sweep(): array
    {
        $ex = DB::table('sys_login_requests')->where('status', 'PENDING')->where('expires_at', '<=', now())->update(['status' => 'EXPIRED']);
        $rem = 0;
        foreach (DB::table('sys_login_requests')->where('status', 'PENDING')->whereNull('reminded_at')->where('created_at', '<=', now()->subHours(self::remindHours()))->get() as $r) {
            DB::table('sys_login_requests')->where('id', $r->id)->update(['reminded_at' => now()]); self::tell($r, true); $rem++;
        }
        return ['expired' => $ex, 'reminded' => $rem];
    }

    /** A WhatsApp message from an Owner: button "LA:A:<id>" / "LA:R:<id>", "YES 1234" / "NO 1234", "STOP <login>". Null = not ours. */
    public static function whatsapp(object $owner, array $msg, string $text): ?string
    {
        if (! self::exempt($owner)) return null;
        $btn = (string) ($msg['interactive']['button_reply']['id'] ?? '');
        if (preg_match('/^LA:([AR]):(\d+)$/', $btn, $m)) return self::decide((int) $m[2], $m[1] === 'A', $owner, 'WHATSAPP')['message'];
        if (preg_match('/^\s*(YES|Y|OK|APPROVE|NO|N|REFUSE)\s+(\d{4})\s*$/i', $text, $m)) {
            $r = DB::table('sys_login_requests')->where('code', $m[2])->orderByRaw("status = 'PENDING' DESC")->orderByDesc('id')->first();
            if (! $r) return 'No sign-in request has the number ' . $m[2] . '.';
            return self::decide((int) $r->id, in_array(strtoupper($m[1]), ['YES', 'Y', 'OK', 'APPROVE'], true), $owner, 'WHATSAPP')['message'];
        }
        if (preg_match('/^\s*STOP\s+(\S+)\s*$/i', $text, $m)) {
            $u = DB::table('t_users')->where('login_id', $m[1])->first() ?? DB::table('t_users')->where('display_name', 'like', $m[1] . '%')->first();
            if (! $u) return 'No login called "' . $m[1] . '".';
            try { return self::stop((int) $u->id, $owner, 'WHATSAPP')['message']; } catch (\InvalidArgumentException $e) { return $e->getMessage(); }
        }
        return null;
    }

    /** The waiting page's question: what happened to my request? */
    public static function state(int $id, int $userId): array
    {
        $r = DB::table('sys_login_requests')->where('id', $id)->where('user_id', $userId)->first();
        if (! $r) return ['status' => 'GONE'];
        if ($r->status === 'PENDING' && strtotime((string) $r->expires_at) <= now()->getTimestamp()) { DB::table('sys_login_requests')->where('id', $id)->update(['status' => 'EXPIRED']); $r->status = 'EXPIRED'; }
        return ['status' => $r->status, 'hours' => max(0, (int) ceil((strtotime((string) $r->expires_at) - now()->getTimestamp()) / 3600))];
    }

    /** Login approvals page: open requests first, then the history; every login and its state. */
    public static function page(int $ent): array
    {
        $users = DB::table('t_users')->where('f_active', 1)->orderBy('id')->get(['id', 'login_id', 'display_name', 'role_code', 'custom_role', 'view_only', 'access_approved_at', 'access_approved_by', 'access_stopped_at', 'last_login_at', 'fk_id_account', 'signup_at']);
        $wa = DB::table('t_account')->whereIn('id', $users->pluck('fk_id_account')->filter()->all())->whereNotNull('whatsapp_number')->where('whatsapp_number', '<>', '')->pluck('id')->flip();
        $names = $users->pluck('display_name', 'id');
        $reqs = DB::table('sys_login_requests')->orderByRaw("status = 'PENDING' DESC")->orderByDesc('id')->limit(200)->get();
        return [
            'roles' => collect(Perm::roles())->except('OWNER')->filter(fn ($x) => $x['active'])->map(fn ($x, $k) => [$k, $x['label']])->values(),
            'persons' => DB::table('t_account as a')->leftJoin('t_users as u', fn ($j) => $j->on('u.fk_id_account', '=', 'a.id')->where('u.f_active', 1))->whereNull('u.id')->where('a.f_active', 1)->orderBy('a.first_name')->limit(500)
                ->get(['a.id', DB::raw("TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)) n")])->map(fn ($p) => [(string) $p->id, $p->n ?: '#' . $p->id])->values(),      // people without a login – a self-made login is linked to one of them
            'requests' => $reqs->map(fn ($r) => ['id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'signup' => ($x = $users->firstWhere('id', $r->user_id)) && $x->signup_at && ! $x->access_approved_at, 'name' => $names[$r->user_id] ?? ('#' . $r->user_id), 'login' => $users->firstWhere('id', $r->user_id)->login_id ?? '', 'code' => $r->status === 'PENDING' ? $r->code : null,
                'status' => $r->status === 'PENDING' && strtotime((string) $r->expires_at) <= now()->getTimestamp() ? 'EXPIRED' : $r->status, 'device' => $r->device, 'ip' => $r->ip, 'tries' => (int) $r->tries, 'notes' => json_decode((string) $r->risk_json, true) ?: [],
                'at' => (string) $r->created_at, 'expires_at' => (string) $r->expires_at, 'decided_at' => $r->decided_at, 'decided_by' => $r->decided_by ? ($names[$r->decided_by] ?? null) : null, 'via' => $r->decided_via])->all(),
            'logins' => $users->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->display_name ?: $u->login_id, 'login' => $u->login_id, 'role' => $u->role_code, 'view_only' => (bool) $u->view_only,
                'state' => self::exempt($u) ? 'OWNER' : ($u->access_approved_at ? 'APPROVED' : ($u->access_stopped_at ? 'STOPPED' : 'NOT_YET')), 'approved_at' => $u->access_approved_at, 'approved_by' => $u->access_approved_by ? ($names[$u->access_approved_by] ?? null) : null,
                'stopped_at' => $u->access_stopped_at, 'last_login_at' => $u->last_login_at, 'account_id' => $u->fk_id_account ? (int) $u->fk_id_account : null, 'whatsapp' => $u->fk_id_account && isset($wa[$u->fk_id_account])])->all(),
            'on' => self::on($ent), 'hours' => self::hours($ent), 'remind' => self::remindHours($ent),
        ];
    }
}
