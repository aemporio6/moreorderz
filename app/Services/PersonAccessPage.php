<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Phase 13.1 (owner 07-12 02:49): one full page per person with EVERYTHING of his access in one place – the role is only the starting point,
 * every VA / manager / investor gets his own: companies, accounts (shops) by marketplace, marketplaces, bank accounts, areas and lines,
 * what he may see, limits, time limits, safety. Plus the people list with filters (role, company, shop, marketplace, status, search).
 */
class PersonAccessPage
{
    /** The list: one line per login with what the filters need. */
    public static function people(): array
    {
        $users = DB::table('t_users')->orderByRaw("role_code = 'OWNER' DESC")->orderBy('display_name')->get();
        $shops = DB::table('t_branches as b')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->get(['b.id', 'b.shop_name', 'b.fk_id_ent', 'b.fk_id_marketplace', 'm.marketplace_short'])->keyBy('id');
        $ents = DB::table('t_enterprise')->pluck('ent_name', 'id');
        $rows = $users->map(function ($u) use ($shops, $ents) {
            $owner = $u->role_code === 'OWNER' && ! $u->custom_role; $sid = $owner ? null : Perm::shops($u);
            $mine = $sid === null ? null : collect($sid)->map(fn ($i) => $shops[$i] ?? null)->filter()->values();
            $cos = $owner ? array_keys($ents->all()) : (Perm::companies($u) ?? []);
            return ['id' => (int) $u->id, 'name' => (string) ($u->display_name ?: $u->login_id), 'login' => (string) $u->login_id, 'role' => (string) ($u->custom_role ?: $u->role_code), 'owner' => $owner,
                'companies' => array_map(fn ($c) => ['id' => (int) $c, 'name' => (string) ($ents[$c] ?? ('#' . $c))], $cos),
                'shops' => $mine === null ? null : $mine->map(fn ($s) => ['id' => (int) $s->id, 'name' => (string) $s->shop_name, 'marketplace' => (string) ($s->marketplace_short ?: '')])->all(),
                'marketplaces' => $mine === null ? null : $mine->pluck('marketplace_short')->filter()->unique()->values()->all(),
                'status' => ! $u->f_active ? 'OFF' : ((int) ($u->view_only ?? 0) ? 'VIEW_ONLY' : (! empty($u->access_until) && $u->access_until < date('Y-m-d') ? 'ENDED' : 'ACTIVE')),
                'last_in' => $u->last_login_at, 'duties' => count(Duties::conflicts($u))];
        })->values()->all();
        $roles = collect($rows)->pluck('role')->unique()->sort()->values()->all();
        $mps = DB::table('cat_marketplaces')->whereExists(fn ($q) => $q->from('t_branches as b')->whereColumn('b.fk_id_marketplace', 'cat_marketplaces.id'))->orderBy('marketplace_short')->pluck('marketplace_short')->filter()->unique()->values()->all();
        return ['rows' => $rows, 'filters' => ['roles' => $roles, 'companies' => $ents->map(fn ($n, $i) => ['id' => (int) $i, 'name' => $n])->values()->all(),
            'shops' => $shops->map(fn ($s) => ['id' => (int) $s->id, 'name' => (string) $s->shop_name, 'marketplace' => (string) ($s->marketplace_short ?: '')])->sortBy('name')->values()->all(), 'marketplaces' => $mps]];
    }

    /** Everything of one person, for his own page. */
    public static function page(int $userId): array
    {
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('Person not found.');
        $card = AccessCards::card($userId) ?? [];
        $owner = $u->role_code === 'OWNER' && ! $u->custom_role;
        $scope = fn (string $k) => DB::table('mo_user_scopes')->where('user_id', $userId)->where('kind', $k)->pluck('ref_id')->map(fn ($x) => (int) $x)->all();
        $cos = $owner ? null : (Perm::companies($u) ?? []);
        $ents = DB::table('t_enterprise')->where('f_active', 1)->orderBy('id')->get(['id', 'ent_name']);
        $own = $scope('SHOP'); $fromAssign = $owner ? [] : ShopAssignments::shopsOfUser($u);
        $entIds = $cos ?? $ents->pluck('id')->map(fn ($i) => (int) $i)->all();
        $shops = DB::table('t_branches as b')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->whereIn('b.fk_id_ent', $entIds ?: [0])->where(fn ($w) => $w->whereNull('b.f_active')->orWhere('b.f_active', 1))
            ->orderBy('m.marketplace_short')->orderBy('b.shop_name')->get(['b.id', 'b.shop_name', 'b.shop_no', 'b.fk_id_ent', 'm.marketplace_short']);
        $banks = DB::table('fin_bank_accounts')->whereIn('company_id', $entIds ?: [0])->where('is_active', 1)->orderBy('company_id')->orderBy('id')->get(['id', 'company_id', 'bank_name', 'account_label', 'currency']);
        $myBanks = $scope('BANK');
        $hist = DB::table('sys_audit_log')->where(fn ($w) => $w->where(fn ($x) => $x->whereIn('table_name', ['t_users', 'mo_user_perms', 'mo_user_scopes'])->where('record_id', $userId)))->orderByDesc('id')->limit(40)->get(['created_at', 'user_id', 'reason', 'changes_json', 'table_name']);
        $names = DB::table('t_users')->pluck('display_name', 'id');
        return ['user' => ['id' => (int) $u->id, 'name' => (string) ($u->display_name ?: $u->login_id), 'login' => (string) $u->login_id, 'role' => (string) ($u->custom_role ?: $u->role_code), 'owner' => $owner, 'own_company' => (int) $u->fk_id_ent,
                'active' => (bool) $u->f_active, 'last_in' => $u->last_login_at],
            'card' => $card,
            'companies' => $ents->map(fn ($e) => ['id' => (int) $e->id, 'name' => (string) $e->ent_name, 'on' => $owner || in_array((int) $e->id, $cos ?? [], true), 'own' => (int) $e->id === (int) $u->fk_id_ent])->all(),
            'shops_all' => ! $owner && ! $own && ! $fromAssign && Perm::shops($u) === null,
            'shops' => $shops->map(fn ($s) => ['id' => (int) $s->id, 'name' => trim($s->shop_name ?: ('Shop ' . $s->shop_no)), 'marketplace' => (string) ($s->marketplace_short ?: 'Other'), 'company' => (int) $s->fk_id_ent,
                'on' => $owner || in_array((int) $s->id, $own, true) || in_array((int) $s->id, $fromAssign, true), 'assigned' => in_array((int) $s->id, $fromAssign, true)])->all(),
            'banks_all' => ! $myBanks, 'banks' => $banks->map(fn ($b) => ['id' => (int) $b->id, 'name' => trim(($b->account_label ?: $b->bank_name) . ' · ' . $b->currency), 'bank' => (string) $b->bank_name, 'company' => (int) $b->company_id, 'on' => ! $myBanks || in_array((int) $b->id, $myBanks, true)])->all(),
            'history' => $hist->map(fn ($h) => ['at' => (string) $h->created_at, 'by' => (string) ($names[$h->user_id] ?? ''), 'what' => mb_substr((string) ($h->reason ?: $h->table_name), 0, 160)])->all()];
    }

    /** Save one of his lists: COMPANY / SHOP / BANK ([] = all for SHOP and BANK; own company always stays). */
    public static function saveScope(int $userId, string $kind, array $ids, object $by): array
    {
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('Person not found.');
        if ($u->role_code === 'OWNER' && ! $u->custom_role) throw new \InvalidArgumentException('An Owner sees everything – nothing to limit.');
        if (! in_array($kind, ['COMPANY', 'SHOP', 'BANK'], true)) throw new \InvalidArgumentException('Unknown list.');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($kind === 'COMPANY') $ids = array_values(array_diff($ids, [(int) $u->fk_id_ent]));      // his own company is always his
        if ($kind === 'SHOP') $ids = array_values(array_diff($ids, ShopAssignments::shopsOfUser($u)));      // shops from his assignments stay there
        Perm::setScope($userId, $kind, $ids, (int) $by->id); Perm::flush();
        Audit::log('t_users', $userId, 'UPDATE', [strtolower($kind) . 's' => [null, $ids ? implode(',', $ids) : 'all / none extra']], 'His own access page: ' . ['COMPANY' => 'companies', 'SHOP' => 'accounts (shops)', 'BANK' => 'bank accounts'][$kind]);
        return self::page($userId);
    }
}
