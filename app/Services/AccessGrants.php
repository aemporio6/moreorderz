<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 19-12 19:38: access for a while. "Somebody works with me now – give him full access, set the time; after that time this access ends
 * and his old access is back." Nothing of his own access is changed: a grant is added beside it and simply stops counting at its end time.
 *   ROLE      – everything a role may (Manager, Finance, a made role …)
 *   PERSON    – the same rights as another person (his roles + what was given to him)
 *   ALL       – every right except the Owner's own keys (rights on rights, unlocking, bulk delete)
 *   RIGHT     – one right (a screen, a list, an action)
 *   ALL_SHOPS – sees every shop of the company (rights stay as they are)
 */
class AccessGrants
{
    public const KINDS = ['ROLE' => 'Everything a role may', 'PERSON' => 'The same as another person', 'ALL' => 'Every right (not the Owner\'s own keys)', 'RIGHT' => 'One right', 'ALL_SHOPS' => 'All shops', 'ALL_COMPANIES' => 'All our companies', 'ALL_BANKS' => 'All bank accounts'];
    private static array $cache = [];

    /** Times are kept in the server's time (UTC) and shown in Pakistan time, as everywhere else. */
    public static function show(?string $t, string $f = 'j M Y H:i'): string { return $t ? \Carbon\Carbon::parse($t)->setTimezone('Asia/Karachi')->format($f) : ''; }

    public static function flush(): void { self::$cache = []; self::$ready = null; }

    /** His grants that count right now. */
    private static ?bool $ready = null;

    public static function active(int $userId): array
    {
        if (! (self::$ready ??= \Illuminate\Support\Facades\Schema::hasTable('mo_access_grants'))) return [];
        return self::$cache[$userId] ??= DB::table('mo_access_grants')->where('user_id', $userId)->whereNull('ended_at')->where('starts_at', '<=', now())->where('ends_at', '>', now())->get()->all();
    }

    /** Does a grant of his give this right now? (Perm::has asks; the switched-off things and the Owner's own keys stay refused.) */
    public static function gives(object $u, string $code): bool
    {
        if (in_array($code, Perm::OWNER_ONLY, true)) return false;
        foreach (self::active((int) $u->id) as $g) {
            if ($g->kind === 'ALL') return true;
            if ($g->kind === 'RIGHT' && $g->value === $code) return true;
            if ($g->kind === 'ROLE' && Perm::roleCanAs((string) $g->value, $code)) return true;
            if ($g->kind === 'PERSON' && ($p = DB::table('t_users')->where('id', (int) $g->value)->where('f_active', 1)->first()) && (int) $p->id !== (int) $u->id) {
                if ($p->role_code === 'OWNER' && ! $p->custom_role) { if (! in_array($code, Perm::OWNER_ONLY, true)) return true; continue; }
                if (Perm::rolesCan($p, $code) || DB::table('mo_user_perms')->where('user_id', $p->id)->where('perm_code', $code)->where('effect', 'GRANTED')->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>=', date('Y-m-d')))->exists()) return true;
            }
        }
        return false;
    }

    /** ALL_COMPANIES / ALL_BANKS (and ALL) for a while. */
    public static function allOf(object $u, string $kind): bool
    {
        foreach (self::active((int) $u->id) as $g) if ($g->kind === $kind || $g->kind === 'ALL') return true;
        return false;
    }

    public static function allShops(object $u): bool
    {
        foreach (self::active((int) $u->id) as $g) if (in_array($g->kind, ['ALL_SHOPS', 'ALL'], true)) return true;
        return false;
    }

    /** Give access for a while. $until: a date-time, or $hours from now. */
    public static function give(object $by, int $userId, string $kind, ?string $value, ?string $until, ?float $hours, string $reason, ?string $from = null): array
    {
        if (! SecretLock::realOwner($by) && ! Perm::has($by, 'admin.permissions')) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner gives access.');
        $u = DB::table('t_users')->where('id', $userId)->where('f_active', 1)->first() ?? throw new \InvalidArgumentException('Person not found.');
        if ((int) $by->id === $userId && ! SecretLock::realOwner($by)) throw new \Illuminate\Auth\Access\AuthorizationException('Nobody gives himself more access – the Owner does.');      // Rule 0: a manager with the key to rights cannot raise himself
        if ($u->role_code === 'OWNER' && ! $u->custom_role) throw new \InvalidArgumentException('An Owner has every right already.');
        if (! isset(self::KINDS[$kind])) throw new \InvalidArgumentException('Choose what to give.');
        if (trim($reason) === '') throw new \InvalidArgumentException('Write the reason – it is kept in his history.');
        $value = $value !== null ? trim($value) : null;
        if ($kind === 'ROLE') { if (! $value || $value === 'OWNER' || ! array_key_exists($value, Perm::roles())) throw new \InvalidArgumentException('Choose a role (not Owner).'); }
        elseif ($kind === 'PERSON') { if (! $value || ! DB::table('t_users')->where('id', (int) $value)->where('f_active', 1)->exists() || (int) $value === $userId) throw new \InvalidArgumentException('Choose the other person.'); }
        elseif ($kind === 'RIGHT') { if (! $value || ! Perm::known($value) || in_array($value, Perm::OWNER_ONLY, true)) throw new \InvalidArgumentException('Choose a right (the Owner\'s own keys are never given).'); }
        else $value = null;
        $at = fn (string $x) => \Carbon\Carbon::parse($x, 'Asia/Karachi')->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');      // a time without a zone is Pakistan time; "…Z" is exact
        $start = $from ? $at($from) : now()->format('Y-m-d H:i:s');
        $end = $until ? $at($until) : ($hours ? date('Y-m-d H:i:s', strtotime($start) + (int) round($hours * 3600)) : null);
        if (! $end || $end <= $start) throw new \InvalidArgumentException('Choose when it ends (after it starts).');
        if (strtotime($end) - strtotime($start) > 366 * 86400) throw new \InvalidArgumentException('At most one year – for longer, change his role itself.');
        $id = (int) DB::table('mo_access_grants')->insertGetId(['user_id' => $userId, 'kind' => $kind, 'value' => $value, 'starts_at' => $start, 'ends_at' => $end, 'reason' => mb_substr(trim($reason), 0, 255), 'granted_by' => $by->id, 'created_at' => now(), 'updated_at' => now()]);
        self::flush(); Perm::flush();
        Audit::log('t_users', $userId, 'UPDATE', ['access_for_a_while' => [null, self::label($kind, $value) . ' until ' . self::show($end)]], trim($reason), (int) ($u->fk_id_ent ?? 0));
        Notify::push($userId, 'ACCESS', 'You have ' . self::label($kind, $value) . ' until ' . self::show($end, 'j M H:i') . ' – then your usual access is back.', '/');
        return ['id' => $id, 'message' => (trim((string) ($u->display_name ?: $u->login_id))) . ' has ' . self::label($kind, $value) . ' until ' . self::show($end) . '. After that his usual access is back by itself.'];
    }

    /** End it now (his usual access is back at once). */
    public static function end(object $by, int $id, string $note = ''): array
    {
        if (! SecretLock::realOwner($by) && ! Perm::has($by, 'admin.permissions')) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner ends access.');
        $g = DB::table('mo_access_grants')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Not found.');
        if ($g->ended_at) return ['message' => 'Already ended.'];
        DB::table('mo_access_grants')->where('id', $id)->update(['ended_at' => now(), 'ended_by' => $by->id, 'end_note' => mb_substr($note ?: 'ended by hand', 0, 120), 'updated_at' => now()]);
        self::flush(); Perm::flush();
        Audit::log('t_users', (int) $g->user_id, 'UPDATE', ['access_for_a_while' => [self::label($g->kind, $g->value), 'ended']], $note ?: 'Ended early', 0);
        Notify::push((int) $g->user_id, 'ACCESS', self::label($g->kind, $g->value) . ' has ended – your usual access is back.', '/');
        return ['message' => 'Ended – his usual access is back now.'];
    }

    /** Every few minutes: grants past their end are written as ended (they stopped counting at the minute already) and the person is told. */
    public static function sweep(): int
    {
        $n = 0;
        foreach (DB::table('mo_access_grants')->whereNull('ended_at')->where('ends_at', '<=', now())->get() as $g) {
            DB::table('mo_access_grants')->where('id', $g->id)->update(['ended_at' => $g->ends_at, 'end_note' => 'time over', 'updated_at' => now()]);
            Audit::log('t_users', (int) $g->user_id, 'UPDATE', ['access_for_a_while' => [self::label($g->kind, $g->value), 'time over']], 'Access for a while ended by its time', 0);
            try { Notify::push((int) $g->user_id, 'ACCESS', self::label($g->kind, $g->value) . ' ended by its time – your usual access is back.', '/'); } catch (\Throwable $e) {}
            $n++;
        }
        // self-made logins never approved: switched off after 7 days (the person can make it again); the Owner's list stays clean
        if (\Illuminate\Support\Facades\Schema::hasColumn('t_users', 'signup_at'))
            foreach (DB::table('t_users')->whereNotNull('signup_at')->whereNull('access_approved_at')->where('f_active', 1)->where('signup_at', '<', now()->subDays(7))->pluck('id') as $id) {
                DB::table('t_users')->where('id', $id)->update(['f_active' => 0, 'login_id' => DB::raw("CONCAT('expired-', id, '-', login_id)")]);
                DB::table('sys_login_requests')->where('user_id', $id)->where('status', 'PENDING')->update(['status' => 'EXPIRED']);
                Audit::log('t_users', (int) $id, 'UPDATE', ['self_made_login' => ['waiting', 'not approved in 7 days – switched off']], null, 0);
            }
        self::flush(); return $n;
    }

    /** The Owner's front page: who has more access right now, and when the first ends. */
    public static function todayLines(object $u): array
    {
        if (($u->role_code ?? '') !== 'OWNER' || ! (self::$ready ??= \Illuminate\Support\Facades\Schema::hasTable('mo_access_grants'))) return [];
        $on = DB::table('mo_access_grants as g')->join('t_users as u', 'u.id', '=', 'g.user_id')->whereNull('g.ended_at')->where('g.starts_at', '<=', now())->where('g.ends_at', '>', now())->orderBy('g.ends_at')->get(['g.*', 'u.display_name']);
        if ($on->isEmpty()) return [];
        $f = $on->first();
        return [Today::line('access', 'check', $on->count() . ' person(s) have more access for a while', 'First to end: ' . $f->display_name . ' – ' . self::label($f->kind, $f->value) . ' until ' . self::show($f->ends_at) . '. It ends by itself.', '#/access/' . $f->user_id, 'See', null, 20)];
    }

    public static function label(string $kind, ?string $value): string
    {
        return match ($kind) {
            'ROLE' => 'the access of a ' . (Perm::roles()[$value]['label'] ?? ucfirst(strtolower((string) $value))),
            'PERSON' => 'the same access as ' . (DB::table('t_users')->where('id', (int) $value)->value('display_name') ?: 'person #' . $value),
            'ALL' => 'every right', 'ALL_COMPANIES' => 'all our companies', 'ALL_BANKS' => 'all bank accounts', 'RIGHT' => 'the right "' . Perm::label((string) $value) . '"', 'ALL_SHOPS' => 'all shops', default => $kind };
    }

    /** The person page: his grants (now, coming, ended) and the choices to give one. */
    public static function forPerson(int $userId): array
    {
        $names = DB::table('t_users')->pluck('display_name', 'id');
        $rows = DB::table('mo_access_grants')->where('user_id', $userId)->orderByRaw('ended_at IS NULL DESC')->orderByDesc('ends_at')->limit(30)->get();
        return ['grants' => $rows->map(fn ($g) => ['id' => (int) $g->id, 'kind' => $g->kind, 'what' => self::label($g->kind, $g->value), 'from' => self::show($g->starts_at), 'until' => self::show($g->ends_at),
                'state' => $g->ended_at ? 'ENDED' : ((string) $g->starts_at > now()->format('Y-m-d H:i:s') ? 'COMING' : ((string) $g->ends_at > now()->format('Y-m-d H:i:s') ? 'ON' : 'ENDED')),
                'reason' => $g->reason, 'by' => $names[$g->granted_by] ?? null, 'ended' => $g->ended_at ? self::show($g->ended_at) . ' · ' . ($g->end_note ?: '') : null])->all(),
            'kinds' => self::KINDS,
            'roles' => collect(Perm::roles())->except('OWNER')->filter(fn ($r) => $r['active'])->map(fn ($r, $k) => [$k, $r['label']])->values(),
            'people' => DB::table('t_users')->where('f_active', 1)->where('id', '<>', $userId)->orderBy('display_name')->get(['id', 'display_name', 'login_id', 'role_code'])->map(fn ($p) => [(int) $p->id, trim(($p->display_name ?: $p->login_id) . ' · ' . ucfirst(strtolower((string) $p->role_code)))])->values(),
            'rights' => collect(Perm::catalogue())->except(Perm::OWNER_ONLY)->map(fn ($c, $k) => [$k, Perm::label($k)])->values()];
    }
}
