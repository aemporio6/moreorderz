<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 2.0 (owner 04-12-2026 05:52): a phone or the Chrome extension is linked ONE time with ONE press, and never again.
 *
 * - From another place (the Chrome extension): it asks for a link (start) and opens the tool on "Allow this device" (#/connect-device?pair=…),
 *   where the person is already signed in → one press (allow) → the extension collects its own key (claim, with the secret only it holds).
 *   No key is ever shown, typed or pasted; the key travels only from the server to the device that asked.
 * - Inside the tool (the phone app, on the first Share): one press "Keep this phone connected" (here) – the key goes straight to that phone.
 * The key is long and random; only its hash is kept. It renews itself: every use moves its end LIFE_DAYS further (a device used once
 * in half a year stays linked), and the device can change its key for a new one (rotate). Setup › My devices lists every device
 * with its last use – Switch off ends it at once. A Chrome key opens only the device door (capture, Phase 2); a phone key may also open
 * the app itself without a password (only kind PHONE, only for that person, with his network rules).
 */
class Devices
{
    public const LIFE_DAYS = 180;
    public const PAIR_MINUTES = 10;
    public const KINDS = ['CHROME' => 'Chrome extension', 'PHONE' => 'Phone app', 'APP' => 'Android app'];

    private static function h(string $s): string { return hash('sha256', $s); }
    private static function kind(string $k): string { $k = strtoupper($k); return isset(self::KINDS[$k]) ? $k : 'CHROME'; }
    private static function name(?string $n, string $kind, ?string $ua): string
    {
        $n = trim((string) $n); if ($n !== '') return mb_substr(strip_tags($n), 0, 120);
        $ua = (string) $ua; $os = str_contains($ua, 'Android') ? 'Android' : (str_contains($ua, 'iPhone') ? 'iPhone' : (str_contains($ua, 'Windows') ? 'Windows' : (str_contains($ua, 'Mac OS') ? 'Mac' : (str_contains($ua, 'Linux') ? 'Linux' : ''))));
        return self::KINDS[$kind] . ($os ? " on $os" : '');
    }

    // ---------------- linking from another place (Chrome extension) ----------------

    /** The device asks for a link: it gets a short code (shown in the tool) and a secret only it keeps. */
    public static function start(string $kind, ?string $name, ?string $ua, ?string $ip): array
    {
        $kind = self::kind($kind); $code = strtoupper(substr(bin2hex(random_bytes(8)), 0, 10)); $secret = bin2hex(random_bytes(24));
        DB::table('sys_devices')->where('status', 'PAIRING')->where('expires_at', '<', now())->delete();      // old unused requests go
        DB::table('sys_devices')->insert(['kind' => $kind, 'name' => self::name($name, $kind, $ua), 'status' => 'PAIRING', 'pair_code' => $code, 'pair_hash' => self::h($secret),
            'user_agent' => mb_substr((string) $ua, 0, 255), 'last_ip' => $ip, 'created_at' => now(), 'expires_at' => now()->addMinutes(self::PAIR_MINUTES)]);
        return ['pair' => $code, 'secret' => $secret, 'open' => rtrim((string) config('app.url'), '/') . '/#/connect-device?pair=' . $code, 'poll_seconds' => 2, 'valid_minutes' => self::PAIR_MINUTES];
    }

    /** What the "Allow this device" page shows. */
    public static function pending(string $code): array
    {
        $d = DB::table('sys_devices')->where('pair_code', strtoupper($code))->first();
        if (! $d || $d->status !== 'PAIRING' || $d->expires_at < now()) throw new \InvalidArgumentException('This link request is no longer valid – press Connect on the device again.');
        return ['kind' => $d->kind, 'kind_name' => self::KINDS[$d->kind], 'name' => $d->name, 'asked_at' => (string) $d->created_at, 'from_ip' => $d->last_ip];
    }

    /** One press in the tool: this device is the signed-in person's. */
    public static function allow(object $u, int $ent, string $code, bool $yes): array
    {
        $d = DB::table('sys_devices')->where('pair_code', strtoupper($code))->lockForUpdate()->first();
        if (! $d || $d->status !== 'PAIRING' || $d->expires_at < now()) throw new \InvalidArgumentException('This link request is no longer valid – press Connect on the device again.');
        DB::table('sys_devices')->where('id', $d->id)->update(['user_id' => $u->id, 'fk_id_ent' => $ent, 'status' => $yes ? 'ALLOWED' : 'REFUSED', 'approved_at' => now(), 'expires_at' => now()->addMinutes(self::PAIR_MINUTES)]);
        Audit::log('sys_devices', $d->id, $yes ? 'APPROVE' : 'REJECT', ['device' => [null, $d->name]], $yes ? 'Device linked' : 'Device refused', $ent);
        return ['message' => $yes ? $d->name . ' is linked to you – it connects by itself now. It stays linked until you switch it off in My devices.' : 'Refused – the device is not linked.'];
    }

    /** The device collects its key (once) with the secret only it holds; until the press it hears "waiting". */
    public static function claim(string $code, string $secret, ?string $ip): array
    {
        return DB::transaction(function () use ($code, $secret, $ip) {
            $d = DB::table('sys_devices')->where('pair_code', strtoupper($code))->lockForUpdate()->first();
            if (! $d || ! $d->pair_hash || ! hash_equals($d->pair_hash, self::h($secret)) || $d->expires_at < now()) throw new \InvalidArgumentException('This link request is no longer valid – press Connect again.');
            if ($d->status === 'PAIRING') return ['waiting' => true];
            if ($d->status === 'REFUSED') { DB::table('sys_devices')->where('id', $d->id)->update(['pair_code' => null, 'pair_hash' => null]); throw new \InvalidArgumentException('The link was refused in the tool.'); }
            $token = self::issue((int) $d->id, $ip);
            return ['token' => $token, 'device' => (int) $d->id] + self::who((int) $d->user_id, (int) $d->fk_id_ent);
        });
    }

    // ---------------- linking from inside the tool (phone app) ----------------

    /** One press "Keep this phone connected": the signed-in person's own device, the key goes straight to it. */
    public static function here(object $u, int $ent, string $kind, ?string $name, ?string $ua, ?string $ip): array
    {
        $kind = self::kind($kind);
        $id = (int) DB::table('sys_devices')->insertGetId(['fk_id_ent' => $ent, 'user_id' => $u->id, 'kind' => $kind, 'name' => self::name($name, $kind, $ua), 'status' => 'ALLOWED', 'user_agent' => mb_substr((string) $ua, 0, 255),
            'last_ip' => $ip, 'created_at' => now(), 'approved_at' => now(), 'expires_at' => now()->addMinutes(1)]);
        Audit::log('sys_devices', $id, 'APPROVE', ['device' => [null, self::name($name, $kind, $ua)]], 'Device linked (here)', $ent);
        return ['token' => self::issue($id, $ip), 'device' => $id, 'message' => 'This ' . strtolower(self::KINDS[$kind]) . ' stays connected – you will not be asked to sign in here again. Switch it off any time in Setup › My devices.'] + self::who((int) $u->id, $ent);
    }

    private static function issue(int $id, ?string $ip): string
    {
        $token = 'mod_' . bin2hex(random_bytes(32));
        DB::table('sys_devices')->where('id', $id)->update(['token_hash' => self::h($token), 'status' => 'ACTIVE', 'pair_code' => null, 'pair_hash' => null, 'renewed_at' => now(), 'last_ip' => $ip, 'expires_at' => now()->addDays(self::LIFE_DAYS)]);
        return $token;
    }

    private static function who(int $userId, int $ent): array
    {
        return ['user' => (string) DB::table('t_users')->where('id', $userId)->value('display_name'), 'company' => (string) DB::table('t_enterprise')->where('id', $ent)->value('ent_name')];
    }

    // ---------------- using the key ----------------

    /** The device and its person for a key – null when unknown, switched off, ended, or the person is no longer active. Every use renews it. */
    public static function auth(?string $token, ?string $ip = null): ?array
    {
        if (! $token || ! str_starts_with($token, 'mod_') || strlen($token) !== 68) return null;
        $d = DB::table('sys_devices')->where('token_hash', self::h($token))->first();
        if (! $d || $d->status !== 'ACTIVE' || $d->expires_at < now()) return null;
        $u = \App\Models\User::where('id', $d->user_id)->where('f_active', 1)->first(); if (! $u) return null;
        if (! Access::ipAllowed((int) $d->fk_id_ent, (int) $u->id, $u->role_code, $ip)) return null;
        if (! $d->last_used_at || $d->last_used_at < now()->subMinutes(5)) DB::table('sys_devices')->where('id', $d->id)->update(['last_used_at' => now(), 'last_ip' => $ip, 'uses' => DB::raw('uses + 1'), 'expires_at' => now()->addDays(self::LIFE_DAYS)]);
        return ['device' => $d, 'user' => $u];
    }

    /** The device changes its key for a new one (the old one stops at once). */
    public static function rotate(object $d, ?string $ip): array { return ['token' => self::issue((int) $d->id, $ip)]; }

    // ---------------- My devices ----------------

    public static function list(object $u): array
    {
        $all = ($u->role_code ?? '') === 'OWNER';
        $q = DB::table('sys_devices as d')->leftJoin('t_users as u', 'u.id', '=', 'd.user_id')->whereIn('d.status', ['ACTIVE', 'OFF'])->orderByRaw("d.status = 'ACTIVE' DESC")->orderByDesc('d.last_used_at')->orderByDesc('d.id');
        if (! $all) $q->where('d.user_id', $u->id);
        return ['all' => $all, 'life_days' => self::LIFE_DAYS, 'rows' => $q->limit(200)->get(['d.id', 'd.kind', 'd.name', 'd.status', 'd.approved_at', 'd.last_used_at', 'd.last_ip', 'd.expires_at', 'd.uses', 'd.off_at', 'u.display_name as person', 'd.user_id'])
            ->map(fn ($r) => (array) $r + ['kind_name' => self::KINDS[$r->kind] ?? $r->kind, 'mine' => (int) $r->user_id === (int) $u->id])->all()];
    }

    public static function off(object $u, int $id): array
    {
        $d = DB::table('sys_devices')->where('id', $id)->first();
        if (! $d || ((int) $d->user_id !== (int) $u->id && ($u->role_code ?? '') !== 'OWNER')) throw new \InvalidArgumentException('Only the person of the device or the Owner can switch it off.');
        DB::table('sys_devices')->where('id', $id)->update(['status' => 'OFF', 'token_hash' => null, 'off_at' => now(), 'off_by' => $u->id]);
        Audit::log('sys_devices', $id, 'UPDATE', ['status' => [$d->status, 'OFF']], 'Device switched off', (int) $d->fk_id_ent);
        return ['message' => $d->name . ' is switched off – it cannot connect any more. To use it again, press Connect on it once.'];
    }

    public static function rename(object $u, int $id, string $name): array
    {
        $n = DB::table('sys_devices')->where('id', $id)->where('user_id', $u->id)->update(['name' => mb_substr(strip_tags(trim($name)), 0, 120) ?: 'Device']);
        if (! $n) throw new \InvalidArgumentException('Only your own device can be renamed.');
        return ['message' => 'Renamed.'];
    }
}
