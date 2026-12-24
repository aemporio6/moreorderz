<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 26-11 21:31 – access the MY TOOL way, made easier: one card per person, eight plain ticks (each a bundle of the exact rights
 * underneath), the role fills them, any tick changed for that one person, "approve up to £", "access until" (after it: look only),
 * the shops / companies seen, and a plain sentence "Omer can … · cannot …". A suggestion per person from what the role normally has
 * and what the person really uses. Every change goes through Perm (history, owner-only rights stay with the Owner).
 */
class AccessCards
{
    /** tick => [label, pattern over the right codes] */
    public const TICKS = [
        'view' => ['See the screens and reports of their work', '/(\.SEE$|^report:|^work\.TASK|:VIEW$)/'],
        'create' => ['Create new records', '/(\.(ENTER|BUY)$|Add$|\.create$|\.build$|Import$|:ADD$)/'],
        'edit' => ['Edit / correct records', '/(\.(EDIT|CHANGE)$|Edit$|\.edit(_|$)|setPrice|saleCarrier|:EDIT$)/'],
        'delete' => ['Delete (goes to the recycle bin)', '/(delete|Delete|void$|deactivate|:DELETE$)/'],
        'restore' => ['Bring back / undo', '/(Undo$|undo|reopen|Unlock$)/'],
        'export' => ['Download / export', '/(export|Export|EXPORT)/'],
        'money' => ['See money (costs, profit, landed price)', '/(\.MONEY$|^money\.SEE$|\.COST$|LANDED|lotCost|waterfall)/'],
        'bank' => ['See bank details and personal data', '/(personal_data|SeeContact|SeeInvestor)/'],
        'approve' => ['Approve payments, counts and changes', '/(approve$|Approve$|APPROVE|Decide$|\.CONFIRM$)/'],
        'setup' => ['Change settings, lists and rights', '/(^admin\.|^setup\.|settings|\.SETUP$|Templates$|mapping\.manage|csvFormats|alertRules)/'],
    ];

    /**
     * Next #4 – access by AREA (the menu groups): Edit / View only / Hidden for one person. area => [label, codes of the area, view codes, main right, menu groups]
     * View = the area's looking rights (.SEE, its reports, the task dashboard); Edit = every right of the area; Hidden = none. Owner-only rights never move.
     */
    public const AREAS = [
        'buying' => ['Buying & sourcing', '/^(buying\.|report:(purchases|suppliers|research|landed|in_transit|supplier_perf|po_payments)$)/', 'buying.SEE', ['Buy & Receive']],
        'stock' => ['Inventory & warehouse', '/^(stock\.|wh\.|report:(stock|stock_location|wh_\w+|valuation|slow_dead)$)/', 'stock.SEE', ['Inventory']],
        'selling' => ['Products & selling', '/^(orders\.|products\.|print\.|report:(sales_\w+|price_log)$)/', 'orders.SEE', ['Products & Selling']],
        'money' => ['Money', '/^(money\.|finance\.|close\.|tax\.|report:(cash|vat|ledger|expenses|close)$)/', 'money.SEE', ['Money']],
        'partners' => ['Partners & investors', '/^(partners\.|report:partners$)/', 'partners.SEE', ['Partners']],
        'work' => ['Team tasks & people (own tasks are always open)', '/^(work\.|people\.|report:(tasks_week|team_engagements|users)$)/', 'work.TASK_DASH', ['Tasks', 'Team & Documents']],
        'setup' => ['Setup', '/^(admin\.|setup\.|connect\.|company\.|import\.|app\.|report:menu$)/', 'admin.audit', ['Setup']],
    ];
    private const VIEW = '/(\.SEE$|^report:|^work\.TASK_DASH$|^work\.tasks_may$|^admin\.audit$)/';

    /** [all codes, view codes] of an area, without owner-only rights */
    public static function areaCodes(string $area): array
    {
        $re = self::AREAS[$area][1]; $all = [];
        foreach (array_keys(Perm::catalogue()) as $c) if (preg_match($re, $c) && ! in_array($c, Perm::OWNER_ONLY, true) && ! preg_match('/_owner$/', $c)) $all[] = $c;
        return [$all, array_values(array_filter($all, fn ($c) => preg_match(self::VIEW, $c) || $c === self::AREAS[$area][2]))];
    }

    /** edit / view / hidden for a person (or his role alone), and whether it is only part of it */
    public static function areaLevel(object $u, string $area, bool $roleOnly = false): array
    {
        [$all, $view] = self::areaCodes($area); [$base, $key] = Perm::rolesOf($u);
        $has = fn ($c) => $roleOnly ? Perm::rolesCan($u, $c) : Perm::has($u, $c);
        $v = count(array_filter($view, $has)); $e = count(array_filter(array_diff($all, $view), $has)); $ne = count($all) - count($view);
        $level = $v === 0 && $e === 0 ? 'hidden' : ($e > 0 ? 'edit' : 'view');
        return ['level' => $level, 'part' => $level === 'edit' ? $e < $ne : ($level === 'view' ? $v < count($view) : false)];
    }

    /** The areas a person cannot open (for Home: "Ask the Owner"), with the main right to ask for and whether he asked already. */
    public static function blocked(object $u): array
    {
        if (($u->role_code ?? '') === 'OWNER' && empty($u->custom_role)) return [];
        $out = [];
        foreach (self::AREAS as $k => [$label, , $main]) if ($k !== 'work' && Perm::known($main) && ! Perm::has($u, $main))
            $out[] = ['area' => $k, 'label' => $label, 'right' => $main, 'asked' => DB::table('mo_access_requests')->where(['user_id' => $u->id, 'perm_code' => $main, 'status' => 'OPEN'])->exists()];
        return $out;
    }

    private static function codes(string $tick): array
    {
        $re = self::TICKS[$tick][1]; $out = [];
        foreach (array_keys(Perm::catalogue()) as $c) if (preg_match($re, $c) && ! in_array($c, Perm::OWNER_ONLY, true)) $out[] = $c;
        return $out;
    }

    /** on (all), off (none) or part (some) – for a person, or for a role alone */
    private static function state(object $u, string $tick, bool $roleOnly = false): string
    {
        $codes = self::codes($tick); if (! $codes) return 'off'; $yes = 0;
        [$base, $key] = Perm::rolesOf($u);
        foreach ($codes as $c) if ($roleOnly ? Perm::rolesCan($u, $c) : Perm::has($u, $c)) $yes++;
        return $yes === 0 ? 'off' : ($yes === count($codes) ? 'on' : 'part');
    }

    public static function cards(int $ent): array
    {
        $users = DB::table('t_users')->where('f_active', 1)->orderByRaw("role_code = 'OWNER' DESC")->orderBy('display_name')->get();
        return ['cards' => $users->map(fn ($u) => self::one($u))->all(), 'roles' => self::roles(), 'ticks' => array_map(fn ($k, $t) => ['key' => $k, 'label' => $t[0]], array_keys(self::TICKS), self::TICKS)];
    }

    /** Phase 9.6c (owner 05-12 11:27 / 11:30): ONE card – the same one the Access cards page draws – for one login, e.g. on the person's own page. A switched-off login keeps its card. */
    public static function card(int $userId): ?array
    {
        $u = DB::table('t_users')->where('id', $userId)->first();
        return $u ? self::one($u) : null;
    }

    public static function roles(): array
    {
        return collect(Perm::roles())->map(fn ($r) => ['code' => $r['code'] ?? $r->code ?? null, 'label' => $r['label'] ?? $r->label ?? null])->filter(fn ($r) => $r['code'])->values()->all();
    }

    /** A login got another role (here, on the person or on the Users page): its own ticks are cleared – the ticks come from the new role again. One rule for every place. */
    public static function roleChanged(int $userId): void
    {
        DB::table('mo_user_perms')->where('user_id', $userId)->delete(); Perm::flush();
    }

    private static function one(object $u): array
    {
        $owner = $u->role_code === 'OWNER' && ! $u->custom_role;
        $ticks = [];
        foreach (self::TICKS as $k => [$label]) { $mine = $owner ? 'on' : self::state($u, $k); $role = $owner ? 'on' : self::state($u, $k, true); $ticks[] = ['key' => $k, 'label' => $label, 'state' => $mine, 'role' => $role, 'changed' => $mine !== $role]; }
        $scope = Perm::shops($u);
        return ['id' => (int) $u->id, 'name' => $u->display_name ?: $u->login_id, 'login' => $u->login_id, 'role' => $u->custom_role ?: $u->role_code, 'owner' => $owner, 'active' => (bool) $u->f_active, 'person' => $u->fk_id_account ? (int) $u->fk_id_account : null,
            'until' => $u->access_until ?? null, 'expired' => ! empty($u->access_until) && $u->access_until < date('Y-m-d'), 'approve_limit' => $u->approve_limit ?? null,
            'temporary' => self::temporary((int) $u->id),      // Phase 11.8
            'duties' => Duties::conflicts($u),      // Phase 11.9
            'shops' => $scope === null ? null : DB::table('t_branches')->whereIn('id', $scope ?: [0])->orderBy('shop_name')->pluck('shop_name')->all(),
            'ticks' => $ticks, 'areas' => $owner ? [] : array_map(fn ($k) => ['key' => $k, 'label' => self::AREAS[$k][0]] + self::areaLevel($u, $k) + ['role' => self::areaLevel($u, $k, true)['level']], array_keys(self::AREAS)), 'last_login' => $u->last_login_at, 'requests' => DB::table('mo_access_requests')->where('user_id', $u->id)->where('status', 'OPEN')->count(),
            'see' => $owner ? [] : Hide::card($u), 'view_only' => ! $owner && (bool) ($u->view_only ?? 0),      // Phase 9.2
            'may_reveal' => $owner || (bool) (int) ($u->may_reveal ?? 0), 'two_step' => ! empty($u->totp_secret),      // Phase 9.3      // Phase 9.1 what this person may see
            'approvals' => $owner ? [] : ApprovalSkips::card($u),      // owner 10-12 07:56: what he may do without approval
            'suggest' => $owner ? null : self::suggest($u, $ticks)];
    }

    /** One plain suggestion per person: a right the role has but the person was refused, a person who never signed in, a past "until". */
    private static function suggest(object $u, array $ticks): ?string
    {
        if (! empty($u->access_until) && $u->access_until < date('Y-m-d')) return 'Access ended on ' . $u->access_until . ' – set a new date or switch the person off.';
        if (! $u->last_login_at) return 'Has never signed in – send the sign-in link, or switch off if not needed.';
        $off = array_filter($ticks, fn ($t) => $t['changed'] && $t['state'] !== 'on' && $t['role'] === 'on');
        if ($off) return 'Has less than the role: ' . implode(', ', array_map(fn ($t) => mb_strtolower($t['label']), $off)) . '. "Back to the role" gives it again.';
        $more = array_filter($ticks, fn ($t) => $t['changed'] && $t['state'] === 'on' && $t['role'] !== 'on');
        if ($more) return 'Has more than the role: ' . implode(', ', array_map(fn ($t) => mb_strtolower($t['label']), $more)) . '. Check it is still needed.';
        return null;
    }

    /** Phase 11.5 (owner 06-12 20:53): what in this change gives a HIGH-risk power – each as a plain sentence. Empty = nothing risky. */
    public const RISKY_TICKS = ['bank' => 'see bank details and personal data', 'approve' => 'approve payments, counts and changes', 'setup' => 'change settings, lists and rights', 'delete' => 'delete records', 'export' => 'download / export data', 'money' => 'see money – costs, profit, landed price'];
    public const RISKY_AREAS = ['money' => 'Money', 'partners' => 'Partners & investors', 'setup' => 'Setup'];
    public const RISKY_ROLES = ['PARTNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT'];

    /** Phase 11.7 (owner 06-12 20:53): before a role changes – what the person gets, what he loses (by the role's defaults), his own ticks that go, his shops. */
    public static function rolePreview(int $userId, string $role): array
    {
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('Person not found.');
        if ($u->role_code === 'OWNER' && ! $u->custom_role) throw new \InvalidArgumentException('An Owner account keeps everything.');
        $known = collect(Perm::roles())->map(fn ($r) => $r['code'] ?? $r->code ?? null)->filter()->all(); if (! in_array($role, $known, true)) throw new \InvalidArgumentException('Unknown role.');
        $sys = in_array($role, ['OWNER', 'PARTNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT', 'TL', 'VA', 'WAREHOUSE', 'SOURCING'], true);
        $new = clone $u; $new->role_code = $sys ? $role : (string) (DB::table('mo_roles')->where('role_code', $role)->value('like_role') ?? 'VA'); $new->custom_role = $sys ? null : $role;
        $rank = ['hidden' => 0, 'view' => 1, 'edit' => 2]; $word = ['hidden' => 'hidden', 'view' => 'view only', 'edit' => 'can change'];
        $gets = []; $loses = []; $same = [];
        foreach (self::AREAS as $k => $a) {
            $before = self::areaLevel($u, $k)['level']; $after = self::areaLevel($new, $k, true)['level'];
            $line = ['area' => $a[0], 'before' => $word[$before], 'after' => $word[$after], 'risk' => isset(self::RISKY_AREAS[$k]) && $after === 'edit'];
            if ($rank[$after] > $rank[$before]) $gets[] = $line; elseif ($rank[$after] < $rank[$before]) $loses[] = $line; else $same[] = $line;
        }
        $own = DB::table('mo_user_perms')->where('user_id', $userId)->count();
        $shops = DB::table('mo_user_scopes as s')->join('t_branches as b', 'b.id', '=', 's.ref_id')->where('s.user_id', $userId)->where('s.kind', 'SHOP')->pluck('b.shop_name')->all();
        return ['from' => $u->custom_role ?: $u->role_code, 'to' => $role, 'gets' => $gets, 'loses' => $loses, 'same' => $same, 'own_ticks' => $own, 'shops' => $shops,
            'risky' => in_array($role, self::RISKY_ROLES, true) || collect($gets)->contains('risk', true)];
    }

    public static function risky(int $userId, array $in): array
    {
        $c = self::card($userId); if (! $c || ($c['owner'] ?? false)) return [];
        $out = []; $tick = collect($c['ticks'] ?? [])->keyBy('key'); $area = collect($c['areas'] ?? [])->keyBy('key');
        if (! empty($in['role']) && $in['role'] !== $c['role'] && in_array($in['role'], self::RISKY_ROLES, true)) $out[] = 'Role becomes ' . $in['role'] . ' – with everything that role may do';
        foreach ((array) ($in['ticks'] ?? []) as $k => $on) if ($on && isset(self::RISKY_TICKS[$k]) && ($tick[$k]['state'] ?? 'off') !== 'on') $out[] = 'May ' . self::RISKY_TICKS[$k];
        $money = array_column(FourEyes::FORMS, 4, 0);
        foreach ((array) ($in['approvals'] ?? []) as $k => $on) if ($on && (isset($money[$k]) || in_array($k, ['SUP_BANK', 'COMPANY_SETTINGS', 'APPROVAL_LIMITS', 'ONBOARDING'], true))) $out[] = 'No approval for: ' . ($money[$k] ?? ucfirst(strtolower(str_replace('_', ' ', $k))));      // owner 10-12 07:56: money / bank / setup without approval asks twice
        foreach ((array) ($in['areas'] ?? []) as $k => $lvl) if ($lvl === 'edit' && isset(self::RISKY_AREAS[$k]) && ($area[$k]['level'] ?? 'hidden') !== 'edit') $out[] = self::RISKY_AREAS[$k] . ': may change everything there';
        if (! empty($in['may_reveal']) && ! ($c['may_reveal'] ?? false)) $out[] = 'May open secrets – bank numbers, IDs, passwords';
        if (array_key_exists('view_only', $in) && $in['view_only'] === false && ($c['view_only'] ?? false)) $out[] = 'No longer view only – may change things';
        if (isset($in['approve_limit']) && $in['approve_limit'] !== '' && (float) $in['approve_limit'] > (float) ($c['approve_limit'] ?? 0) && (float) $in['approve_limit'] >= 1000) $out[] = 'May approve up to £' . number_format((float) $in['approve_limit']);
        return $out;
    }

    /** The second "yes": a token bound to the giver, the person, exactly these powers and this hour. */
    public static function riskToken(object $by, int $userId, array $items): string
    {
        return substr(hash_hmac('sha256', $by->id . '|' . $userId . '|' . json_encode($items) . '|' . date('YmdH'), (string) config('app.key')), 0, 32);
    }

    public static function save(int $userId, array $in, object $by): array
    {
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('Person not found.');
        if ($u->role_code === 'OWNER' && ! $u->custom_role) throw new \InvalidArgumentException('An Owner account can do everything and can never be locked out.');
        $upd = [];
        if (array_key_exists('until', $in)) $upd['access_until'] = $in['until'] ?: null;
        if (array_key_exists('approve_limit', $in)) $upd['approve_limit'] = $in['approve_limit'] === '' || $in['approve_limit'] === null ? null : max(0, (float) $in['approve_limit']);
        if (! empty($in['role']) && $in['role'] !== ($u->custom_role ?: $u->role_code)) {
            $known = collect(Perm::roles())->map(fn ($r) => $r['code'] ?? $r->code ?? null)->filter()->all(); if (! in_array($in['role'], $known, true)) throw new \InvalidArgumentException('Unknown role.');
            $sys = in_array($in['role'], ['OWNER', 'PARTNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT', 'TL', 'VA', 'WAREHOUSE', 'SOURCING'], true);
            $upd['role_code'] = $sys ? $in['role'] : (string) (DB::table('mo_roles')->where('role_code', $in['role'])->value('like_role') ?? 'VA'); $upd['custom_role'] = $sys ? null : $in['role'];
            self::roleChanged($userId);      // a new role: the ticks come from the role again
            if (array_key_exists('keep_shops', $in) && ! $in['keep_shops']) { DB::table('mo_user_scopes')->where('user_id', $userId)->where('kind', 'SHOP')->delete(); Audit::log('t_users', $userId, 'UPDATE', ['shops' => ['kept', 'removed']], 'Role change: his shops removed'); }
        }
        if ($upd) { DB::table('t_users')->where('id', $userId)->update($upd); Audit::log('t_users', $userId, 'UPDATE', array_map(fn ($v) => [null, $v], $upd), 'Access card'); Perm::flush(); }
        if (! empty($in['reset'])) { DB::table('mo_user_perms')->where('user_id', $userId)->delete(); Perm::flush(); Audit::log('t_users', $userId, 'UPDATE', ['access' => [null, 'back to the role']], 'Access card'); }
        $tmp = ! empty($in['for_days']) ? date('Y-m-d', strtotime('+' . max(1, min(365, (int) $in['for_days'])) . ' days')) : null;      // Phase 11.8: "Money for 3 days" – the rights given now end by themselves
        foreach ((array) ($in['ticks'] ?? []) as $k => $on) {
            if (! isset(self::TICKS[$k])) continue; $fresh = DB::table('t_users')->where('id', $userId)->first(); [$base, $key] = Perm::rolesOf($fresh);
            foreach (self::codes($k) as $c) { $role = Perm::rolesCan($fresh, $c); Perm::setUser($userId, $c, $role === (bool) $on ? null : ($on ? 'GRANTED' : 'REVOKED'), 'Access card: ' . self::TICKS[$k][0] . ($on ? ' on' : ' off') . ($on && $tmp ? " until $tmp" : ''), $on ? $tmp : null, (int) $by->id); }
        }
        foreach ((array) ($in['areas'] ?? []) as $k => $lvl) {
            if (! isset(self::AREAS[$k]) || ! in_array($lvl, ['edit', 'view', 'hidden'], true)) continue;
            $fresh = DB::table('t_users')->where('id', $userId)->first(); [$base, $key] = Perm::rolesOf($fresh); [$all, $view] = self::areaCodes($k);
            foreach ($all as $c) { $on = $lvl === 'edit' || ($lvl === 'view' && in_array($c, $view, true)); $role = Perm::rolesCan($fresh, $c);      // owner 05-12 15:19: his extra roles count too, else "View only" left the extra role's rights on
                Perm::setUser($userId, $c, $role === $on ? null : ($on ? 'GRANTED' : 'REVOKED'), 'Access card: ' . self::AREAS[$k][0] . ' – ' . $lvl . ($on && $tmp ? " until $tmp" : ''), $on ? $tmp : null, (int) $by->id); }
        }
        if (! empty($in['see']) && is_array($in['see'])) Hide::save($userId, $in['see'], (int) $by->id);
        if (! empty($in['approvals']) && is_array($in['approvals'])) ApprovalSkips::save($userId, $in['approvals'], $by);      // owner 10-12 07:56
        if (array_key_exists('view_only', $in) && $in['view_only'] !== null) ViewOnly::set($userId, (bool) $in['view_only'], (int) $by->id);      // Phase 9.2
        if (array_key_exists('may_reveal', $in) && $in['may_reveal'] !== null) SecretLock::set($userId, (bool) $in['may_reveal'], $by);      // Phase 9.3 (the Owner himself only)
        return self::card($userId) ?? [];
    }

    /** Phase 11.8: the rights a person has only for a while – grouped by area / tick, with the last day. */
    public static function temporary(int $userId): array
    {
        $rows = DB::table('mo_user_perms')->where('user_id', $userId)->where('effect', 'GRANTED')->whereNotNull('until')->get(['perm_code', 'until']); if ($rows->isEmpty()) return [];
        $label = function (string $code): string { foreach (self::TICKS as $k => $t) if (in_array($code, self::codes($k), true)) return $t[0]; foreach (self::AREAS as $k => $a) if (in_array($code, self::areaCodes($k)[0], true)) return $a[0]; return $code; };
        return $rows->groupBy(fn ($r) => $label($r->perm_code) . '|' . $r->until)->map(fn ($g, $k) => ['what' => explode('|', $k)[0], 'until' => (string) $g->first()->until, 'rights' => $g->count(), 'ended' => $g->first()->until < date('Y-m-d')])->values()->all();
    }

    /** Phase 11.8, hourly: a right given "for 3 days" goes back by itself after its last day – written in the history, the person and the Owner are told once. */
    public static function expire(): int
    {
        $n = 0;
        foreach (DB::table('mo_user_perms')->where('effect', 'GRANTED')->whereNotNull('until')->where('until', '<', date('Y-m-d'))->get()->groupBy('user_id') as $uid => $g) {
            $what = collect(self::temporary((int) $uid))->where('ended', true)->pluck('what')->unique()->implode(', ') ?: $g->count() . ' right(s)';
            DB::table('mo_user_perms')->whereIn('id', $g->pluck('id'))->delete(); Perm::flush();
            Audit::log('mo_user_perms', (int) $uid, 'DELETE', ['ended' => [$g->pluck('perm_code')->implode(', '), null]], 'Time-limited access ended by itself: ' . $what);
            $name = (string) DB::table('t_users')->where('id', $uid)->value('display_name');
            Notify::push((int) $uid, 'ACCESS', "Your time-limited access ended: $what", '#/me');
            foreach (DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->whereNull('custom_role')->pluck('id') as $o) Notify::push((int) $o, 'ACCESS', "$name's time-limited access ended by itself: $what", '#/permissions', null, true, 'DAY');
            $n++;
        }
        return $n;
    }
}
