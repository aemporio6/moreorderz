<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Phase 11.9 – separation of duties (the auditors' "maker ≠ checker" matrix). One person should not hold both sides of a pair,
 * because then one person alone can do something wrong and also hide it. The real Owner is never counted.
 * The action itself is already guarded where money is decided (Approvals: "you asked for this yourself – a second person must decide it").
 * Here: which people hold both sides – on their access card, on Risk activity, and the Owner's bell once per new pair.
 */
class Duties
{
    public const PAIRS = [
        'PAY_APPROVE' => [['money.EXPENSE', 'buying.PAY'], ['money.approve'], 'enters payments and also approves money'],
        'BUY_PAY' => [['buying.BUY'], ['buying.PAY'], 'orders from suppliers and also pays them'],
        'STOCK_COUNT' => [['stock.CHANGE'], ['stock.countApprove'], 'changes stock and also approves the stock counts'],
        'REFUND_DECIDE' => [['orders.saleRefund'], ['money.refundDecide'], 'marks refunds and also decides them'],
        'SALES_VA_PAY' => [['orders.saleImport', 'orders.ENTER'], ['orders.vaStatementApprove'], 'puts in the sales and also approves the VA statement built on them'],
        'DELETE_AUDIT' => [['orders.saleDelete', 'orders.saleBulkDelete'], ['orders.salesAudit'], 'deletes sales and also audits them'],
        'RIGHTS_MONEY' => [['admin.users'], ['money.approve', 'buying.PAY'], 'manages logins and also moves money'],
    ];

    private static function any(object $u, array $codes): array { return array_values(array_filter($codes, fn ($c) => Perm::has($u, $c))); }

    /** The pairs this person holds both sides of. */
    public static function conflicts(object $u): array
    {
        if (SecretLock::realOwner($u)) return [];
        $out = [];
        foreach (self::PAIRS as $k => [$a, $b, $text]) { $x = self::any($u, $a); $y = self::any($u, $b); if ($x && $y) $out[] = ['key' => $k, 'text' => $text, 'rights' => array_merge($x, $y)]; }
        return $out;
    }

    /** Everybody active who holds a pair. */
    public static function matrix(): array
    {
        return DB::table('t_users')->where('f_active', 1)->get()->map(fn ($u) => ['user_id' => (int) $u->id, 'who' => (string) ($u->display_name ?: $u->login_id), 'role' => (string) ($u->custom_role ?: $u->role_code), 'pairs' => self::conflicts($u)])
            ->filter(fn ($r) => $r['pairs'])->values()->all();
    }

    /** Hourly: a new pair rings the Owner's bell once. */
    public static function sweep(): int
    {
        $n = 0; $own = DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->whereNull('custom_role')->pluck('id');
        foreach (self::matrix() as $r) foreach ($r['pairs'] as $p) { if (! Cache::add("duty:{$r['user_id']}:{$p['key']}", 1, now()->addDays(30))) continue;
            foreach ($own as $o) Notify::push((int) $o, 'ACCESS', "{$r['who']} {$p['text']} – one person holds both sides. Take one away on the access card, or keep it knowingly.", '#/risk-activity', null, true, 'DAY'); $n++; }
        return $n;
    }
}
