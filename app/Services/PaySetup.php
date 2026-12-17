<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 17-12 19:35: the tool fills the team pay set-up itself and only asks "yes?" – it reads the newest month of the old salary sheet and the contracts,
 * and proposes what is missing: pay currency, pay model, share %, pay rate, the shop costs every month (Prime, IPBurger, admin fee, proxy), a contract for a
 * person and shop that the sheet pays but the tool has no contract for. Nothing is changed until the proposal is accepted; a value already set is never overwritten.
 */
class PaySetup
{
    private const COSTS = ['prime' => 'AMAZON_PRIME', 'ipburger' => 'IPBURGER', 'admin_fee' => 'ADMIN_FEE', 'proxy_fee' => 'PROXY_FEE'];

    /** Every proposal: key (stable), what, why, the values it would set. */
    public static function proposals(int $ent): array
    {
        $out = []; $today = date('Y-m-d'); $pkr = DB::table('cat_currency')->where('currency_code', 'PKR')->value('id');
        $last = DB::table('pay_import_rows')->where('fk_id_ent', $ent)->where('f_copy', 0)->max('period_month');
        $jobs = DB::table('t_account_job_history as j')->join('t_account as a', 'a.id', '=', 'j.fk_id_account')->leftJoin('t_branches as b', 'b.id', '=', 'j.fk_id_branch')->where('a.fk_id_ent', $ent)
            ->where(fn ($w) => $w->whereNull('j.d_end_date')->orWhere('j.d_end_date', '>=', $today))->where(fn ($w) => $w->whereNull('j.f_active')->orWhere('j.f_active', 1))
            ->get(['j.*', DB::raw("TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)) as person"), DB::raw("TRIM(CONCAT_WS(' ', b.shop_no, b.shop_name)) as shop")]);
        $seen = [];
        if ($last) foreach (DB::table('pay_import_rows as r')->join('t_account as a', 'a.id', '=', 'r.fk_id_account')->join('t_branches as b', 'b.id', '=', 'r.fk_id_branch')->where('r.fk_id_ent', $ent)->where('r.f_copy', 0)->where('r.period_month', $last)
            ->get(['r.*', DB::raw("TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)) as person"), DB::raw("TRIM(CONCAT_WS(' ', b.shop_no, b.shop_name)) as shop"), 'b.fk_id_marketplace']) as $r) {
            $who = "{$r->person} · {$r->shop}"; $sheet = date('M Y', strtotime((string) $r->period_month));
            $j = $jobs->first(fn ($x) => (int) $x->fk_id_account === (int) $r->fk_id_account && (int) $x->fk_id_branch === (int) $r->fk_id_branch);
            $open = $j ? null : $jobs->first(fn ($x) => (int) $x->fk_id_account === (int) $r->fk_id_account && (int) $x->fk_id_marketplace === (int) $r->fk_id_marketplace && ! $x->fk_id_branch);
            if ($open && ! isset($seen["j{$open->id}"])) {      // he has a running contract for the marketplace without a shop: the shop goes on it – a second contract would overlap
                $seen["j{$open->id}"] = 1; $set = ['fk_id_branch' => (int) $r->fk_id_branch];
                if (! $open->pay_model && (float) $r->va_pct > 0) $set['pay_model'] = (float) $open->salary > 0 ? 'SALARY_SHARE' : 'PROFIT_SHARE';
                if (! (float) $open->share_percentage && (float) $r->va_pct > 0) $set['share_percentage'] = (float) $r->va_pct;
                if (! (float) $open->payout_rate && (float) $r->rate > 0) $set['payout_rate'] = (float) $r->rate;
                if (! $open->fk_id_currency && $pkr) $set['fk_id_currency'] = $pkr;
                $out[] = ['key' => "job:{$open->id}", 'kind' => 'Contract', 'who' => $who, 'what' => 'Put the shop on his running contract' . (count($set) > 1 ? ' · ' . self::say(array_diff_key($set, ['fk_id_branch' => 1])) : ''), 'why' => "The old sheet paid him for this shop in $sheet; his running contract for the marketplace has no shop yet.", 'set' => $set];
            } elseif (! $j && ! $open && ! isset($seen["c{$r->fk_id_account}-{$r->fk_id_branch}"])) {
                $seen["c{$r->fk_id_account}-{$r->fk_id_branch}"] = 1;
                $out[] = ['key' => "job:new:{$r->fk_id_account}:{$r->fk_id_branch}", 'kind' => 'Contract', 'who' => $who, 'what' => 'New contract: profit share ' . (float) $r->va_pct . ' %, pay rate ' . (float) $r->rate . ', paid in PKR',
                    'why' => "The old sheet paid this person for this shop in $sheet; the tool has no running contract.", 'set' => ['fk_id_account' => (int) $r->fk_id_account, 'fk_id_marketplace' => (int) $r->fk_id_marketplace, 'fk_id_branch' => (int) $r->fk_id_branch,
                    'pay_model' => 'PROFIT_SHARE', 'share_percentage' => (float) $r->va_pct, 'payout_rate' => (float) $r->rate ?: null, 'fk_id_currency' => $pkr, 'd_job_start_date' => date('Y-m-01', strtotime((string) $r->period_month))]];
            } elseif ($j) {
                $set = [];
                if (! $j->pay_model && (float) $r->va_pct > 0) $set['pay_model'] = (float) $j->salary > 0 ? 'SALARY_SHARE' : 'PROFIT_SHARE';
                if (! (float) $j->share_percentage && (float) $r->va_pct > 0) $set['share_percentage'] = (float) $r->va_pct;
                if (! (float) $j->payout_rate && (float) $r->rate > 0) $set['payout_rate'] = (float) $r->rate;
                if (! $j->fk_id_currency && $pkr) $set['fk_id_currency'] = $pkr;
                if ($set) { $seen["j{$j->id}"] = 1; $out[] = ['key' => "job:{$j->id}", 'kind' => 'Contract', 'who' => $who, 'what' => self::say($set), 'why' => "Taken from the old sheet, $sheet (the empty boxes only).", 'set' => $set]; }
            }
            foreach (self::COSTS as $col => $code) {
                if (! (float) $r->$col || isset($seen["s{$r->fk_id_branch}$code"])) continue; $seen["s{$r->fk_id_branch}$code"] = 1;
                $item = DB::table('pay_items')->where('code', $code)->where(fn ($w) => $w->where('fk_id_ent', $ent)->orWhereNull('fk_id_ent'))->value('id'); if (! $item) continue;
                if (DB::table('pay_standing')->where('fk_id_ent', $ent)->where('fk_id_branch', $r->fk_id_branch)->where('fk_id_pay_item', $item)->where('f_active', 1)->exists()) continue;
                $out[] = ['key' => "line:{$r->fk_id_branch}:$code", 'kind' => 'Shop cost every month', 'who' => $r->shop, 'what' => DB::table('pay_items')->where('id', $item)->value('name') . ' ' . number_format((float) $r->$col, 2) . ' every month (shop money)',
                    'why' => "The old sheet charged it in $sheet.", 'set' => ['fk_id_pay_item' => (int) $item, 'fk_id_branch' => (int) $r->fk_id_branch, 'amount' => round((float) $r->$col, 2), 'month_from' => date('Y-m-01', strtotime('+1 month', strtotime((string) $r->period_month)))]];
            }
        }
        foreach ($jobs as $j) if (! isset($seen["j{$j->id}"]) && Payroll::model($j) && ! $j->fk_id_currency && $pkr)
            $out[] = ['key' => "job:{$j->id}", 'kind' => 'Contract', 'who' => trim($j->person . ($j->shop ? ' · ' . $j->shop : '')), 'what' => 'Pay currency: PKR', 'why' => 'The pay currency is a must; the team is paid in Pakistani rupees unless you choose another.', 'set' => ['fk_id_currency' => $pkr]];
        return array_merge($out, self::learned($ent));
    }

    /** The tool learns: the same entry (person, item, shop, amount) typed by hand in each of the last 3 months becomes a proposed every-month line. */
    public static function learned(int $ent): array
    {
        $out = []; $from = date('Y-m-01', strtotime(date('Y-m-01') . ' -3 months'));
        $rows = DB::table('pay_entries as e')->join('pay_items as i', 'i.id', '=', 'e.fk_id_pay_item')->join('t_account as a', 'a.id', '=', 'e.fk_id_account')->where('e.fk_id_ent', $ent)->where('e.f_active', 1)->where('e.period_month', '>=', $from)
            ->groupBy('e.fk_id_account', 'e.fk_id_pay_item', 'e.fk_id_branch', 'e.amount', 'e.currency_code', 'i.name', 'a.first_name', 'a.sur_name')->havingRaw('COUNT(DISTINCT e.period_month) >= 3')
            ->get(['e.fk_id_account', 'e.fk_id_pay_item', 'e.fk_id_branch', 'e.amount', 'e.currency_code', 'i.name', DB::raw("TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)) as person"), DB::raw('MAX(e.period_month) as last')]);
        foreach ($rows as $r) {
            if (DB::table('pay_standing')->where('fk_id_ent', $ent)->where('fk_id_account', $r->fk_id_account)->where('fk_id_pay_item', $r->fk_id_pay_item)->where('f_active', 1)->when($r->fk_id_branch, fn ($q) => $q->where('fk_id_branch', $r->fk_id_branch))->exists()) continue;
            $out[] = ['key' => "learn:{$r->fk_id_account}:{$r->fk_id_pay_item}:" . (int) $r->fk_id_branch . ':' . (float) $r->amount, 'kind' => 'Learned from your entries', 'who' => $r->person,
                'what' => $r->name . ' ' . number_format((float) $r->amount, 2) . ($r->currency_code ? ' ' . $r->currency_code : '') . ' every month',
                'why' => 'You typed the same entry by hand in each of the last 3 months – the tool can put it in by itself from next month.',
                'set' => ['fk_id_pay_item' => (int) $r->fk_id_pay_item, 'fk_id_account' => (int) $r->fk_id_account, 'fk_id_branch' => $r->fk_id_branch ? (int) $r->fk_id_branch : null, 'amount' => (float) $r->amount, 'currency_code' => $r->currency_code, 'month_from' => date('Y-m-01', strtotime((string) $r->last . ' +1 month'))]];
        }
        return $out;
    }

    private static function say(array $set): string
    {
        $m = ['pay_model' => fn ($v) => 'model ' . strtolower(str_replace('_', ' ', $v)), 'share_percentage' => fn ($v) => "share $v %", 'payout_rate' => fn ($v) => "pay rate $v", 'fk_id_currency' => fn ($v) => 'pay currency ' . DB::table('cat_currency')->where('id', $v)->value('currency_code')];
        return implode(', ', array_map(fn ($k) => ($m[$k] ?? fn ($v) => "$k $v")($set[$k]), array_keys($set)));
    }

    /** Accept the chosen proposals (all when none is named). Each goes through the forms (checks and history); the open months work themselves out again. */
    public static function apply(array $keys, ?object $u): array
    {
        Perm::need($u, 'money.payroll'); $ent = (int) Context::ent(); $done = 0; $errors = [];
        foreach (self::proposals($ent) as $p) {
            if ($keys && ! in_array($p['key'], $keys, true)) continue;
            try {
                if (str_starts_with($p['key'], 'job:new:')) RecordService::save('t_account_job_history', $p['set'] + ['f_active' => 1]);
                elseif (str_starts_with($p['key'], 'job:')) RecordService::save('t_account_job_history', $p['set'], (int) substr($p['key'], 4));
                else RecordService::save('pay_standing', $p['set'] + ['fk_id_ent' => $ent, 'f_active' => 1]);
                $done++;
            } catch (\Throwable $e) { $errors[] = $p['who'] . ': ' . $e->getMessage(); }
        }
        Payroll::refresh($ent);
        return ['message' => "$done proposals taken." . ($errors ? ' ' . count($errors) . ' could not: ' . implode(' · ', array_slice($errors, 0, 3)) : ''), 'done' => $done, 'errors' => $errors];
    }
}
