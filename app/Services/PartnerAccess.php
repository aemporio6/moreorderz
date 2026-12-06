<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Phase 11.11 – a partner's login follows his agreement: when his last agreement has ended (status ENDED / past its end date), his login
 * turns View only by itself – he still sees his own figures, he can change nothing. Written in his history; the Owner and he are told once.
 * It never switches back by itself: a new agreement is the Owner's decision, and the Owner gives the changes back on the access card.
 */
class PartnerAccess
{
    public static function active(int $investorId): bool
    {
        $today = date('Y-m-d');
        return DB::table('fin_investor_agreements')->where('investor_id', $investorId)->where('status', 'ACTIVE')->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $today))->exists();
    }

    public static function sweep(): int
    {
        $n = 0;
        foreach (DB::table('fin_partner_users as p')->join('t_users as u', 'u.id', '=', 'p.user_id')->where('u.f_active', 1)->where('u.view_only', 0)->get(['u.id', 'u.display_name', 'u.role_code', 'u.custom_role', 'p.investor_id']) as $u) {
            if ($u->role_code === 'OWNER' && ! $u->custom_role) continue;
            if (! DB::table('fin_investor_agreements')->where('investor_id', $u->investor_id)->exists() || self::active((int) $u->investor_id)) continue;      // no agreement yet, or still running
            ViewOnly::set((int) $u->id, true, 0);
            Audit::log('t_users', (int) $u->id, 'UPDATE', ['view_only' => [false, true]], 'Partner agreement ended – his login turned view only by itself');
            Notify::push((int) $u->id, 'ACCESS', 'Your partner agreement has ended – you can still see your figures; changes are closed.', '#/my-account');
            foreach (DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->whereNull('custom_role')->pluck('id') as $o) Notify::push((int) $o, 'ACCESS', "{$u->display_name}'s partner agreement has ended – his login is now view only. A new agreement? Give the changes back on his access card.", '#/permissions');
            $n++;
        }
        return $n;
    }
}
