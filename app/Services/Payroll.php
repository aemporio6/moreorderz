<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Team pay (owner 17-12): one pay slip per person and month, built by itself from what the tool already knows.
 * - Contract = the job-history row (person × marketplace × shop, dated, On/Off): pay model, who bears the shop costs, a minus month, recovery cap, fixed amount, pay rate.
 * - Earnings: approved VA statement share (profit share), salary, commission on sales, lump sum; one-off entries (bonus, overtime …) and standing person lines.
 * - Shop costs (Prime, IPBurger, admin fee, proxy …): standing lines of the shop; the bearer decides: the person, the store, or split by the share %.
 * - A minus shop: the loss rule decides (carried to the next months, store, split). A minus month of the person is carried and recovered later.
 * - Recoveries (minus carried, advance, loan instalment) never take more than the cap % of the month's pay.
 * - Pay run → WAITING → Owner approves (locked) → one payable per person (bank match closes it) → loan instalments booked.
 */
class Payroll
{
    public static function month(string $m): string { if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) throw new \InvalidArgumentException('Choose the month.'); return $m; }

    /** Model of a contract row; an old row without a model is read from what it has. */
    public static function model(object $j): ?string
    {
        if (! empty($j->pay_model)) return (string) $j->pay_model;
        $share = (float) ($j->share_percentage ?? 0) > 0; $sal = (float) ($j->salary ?? 0) > 0;
        return $share && $sal ? 'SALARY_SHARE' : ($share ? 'PROFIT_SHARE' : ($sal ? 'SALARY' : null));
    }

    public static function bearerOf(object $j): string
    {
        if (! empty($j->cost_bearer)) return (string) $j->cost_bearer;
        return in_array(self::model($j), ['SALARY', 'LUMP_SUM', 'RENT_OURS'], true) ? 'STORE' : 'VA';      // the old sheet: costs came off the VA share
    }

    public static function lossOf(object $j): string
    {
        if (! empty($j->loss_rule)) return (string) $j->loss_rule;      // what the contract says always wins
        if (! self::carries((int) $j->fk_id_account)) return 'STORE';      // owner 17-12 21:22: the carry rule runs for the people still with us from the carry day; who stopped before keeps his own account
        return in_array(self::model($j), ['PROFIT_SHARE', 'SALARY_SHARE', 'RENT_THEIRS', 'COMMISSION'], true) ? 'CARRY' : 'STORE';
    }

    /** The day the minus-carried rule starts (setting PAY_CARRY_FROM, 2026-01-01). */
    public static function carryFrom(): string
    {
        $d = (string) (Settings::get('PAY_CARRY_FROM', (int) Context::ent() ?: null, '2026-01-01') ?: '2026-01-01'); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '2026-01-01';
    }

    /** The last day the person is seen working: today when a contract still runs, else the latest end of his contracts or his last month in the old salary sheet (null = nothing known). */
    public static function lastSeen(int $person): ?string
    {
        $jobs = DB::table('t_account_job_history')->where('fk_id_account', $person)->get(['d_end_date', 'f_active']); $d = [];
        foreach ($jobs as $j) { $on = $j->f_active === null || (int) $j->f_active === 1; $end = $j->d_end_date && (string) $j->d_end_date > '1900-01-01' ? substr((string) $j->d_end_date, 0, 10) : null;
            if ($on && (! $end || $end >= date('Y-m-d'))) return date('Y-m-d'); if ($end) $d[] = min($end, date('Y-m-d')); }
        $m = DB::table('pay_import_rows')->where('fk_id_account', $person)->where('f_copy', 0)->max('period_month'); if ($m) $d[] = date('Y-m-t', strtotime((string) $m));
        return $d ? max($d) : null;
    }

    /**
     * Does the minus-carried rule run for this person by itself? Owner 17-12 21:22: for everyone who is still with us on or after the day PAY_CARRY_FROM –
     * whatever year he came (2022, 2024, 2025 …). Someone who stopped before that day keeps his own, older account. Nothing known = a new person = yes.
     */
    public static function carries(int $person): bool
    {
        $d = self::lastSeen($person); return $d === null || $d >= self::carryFrom();
    }

    /** Contract rows running at the end of the month (On only). */
    public static function jobs(int $ent, string $ym, ?int $person = null): \Illuminate\Support\Collection
    {
        $end = date('Y-m-t', strtotime($ym . '-01'));
        return DB::table('t_account_job_history as j')->join('t_account as a', 'a.id', '=', 'j.fk_id_account')->leftJoin('t_branches as b', 'b.id', '=', 'j.fk_id_branch')
            ->where(fn ($w) => $w->whereNull('j.f_active')->orWhere('j.f_active', 1))->where(fn ($w) => $w->where('a.fk_id_ent', $ent)->orWhere('b.fk_id_ent', $ent))
            ->where(fn ($w) => $w->whereNull('j.d_job_start_date')->orWhere('j.d_job_start_date', '<=', $end))->where(fn ($w) => $w->whereNull('j.d_end_date')->orWhere('j.d_end_date', '>=', $ym . '-01'))
            ->when($person, fn ($q) => $q->where('j.fk_id_account', $person))->orderBy('j.fk_id_account')->orderBy('j.id')
            ->get(['j.*', 'b.shop_no', 'b.shop_name', 'b.fk_id_payout_currency'])->filter(fn ($j) => self::model($j) !== null)->values();
    }

    /**
     * Checks before approval (owner 17-12 19:35 – the system points at what looks wrong): the net pay far from the last months,
     * the same entry twice, a payout rate far from the last month's. Only warnings – nothing is changed.
     */
    public static function checks(int $ent, int $person, string $ym, float $net, string $pay, array $lines): array
    {
        $w = []; $from = date('Y-m-01', strtotime($ym . '-01 -3 months'));
        $last = DB::table('pay_slips')->where('fk_id_ent', $ent)->where('fk_id_account', $person)->where('period_month', '>=', $from)->where('period_month', '<', $ym . '-01')->whereIn('status', ['APPROVED', 'PAID'])->where('pay_currency', $pay)->pluck('net_pay')->map(fn ($v) => (float) $v)->filter(fn ($v) => $v > 0);
        if ($last->count() >= 2 && $net > 0) { $avg = $last->avg(); $d = ($net - $avg) / $avg * 100;
            if (abs($d) >= 50) $w[] = 'Net pay ' . number_format($net, 2) . " $pay is " . round(abs($d)) . ' % ' . ($d > 0 ? 'more' : 'less') . ' than the average of the last ' . $last->count() . ' months (' . number_format($avg, 2) . ') – check before approval.'; }
        $seen = [];
        foreach ($lines as $l) if (in_array($l['source_table'] ?? '', ['pay_entries', 'pay_standing'], true)) { $k = $l['item_code'] . '|' . round((float) $l['amount'], 2) . '|' . ($l['fk_id_branch'] ?? ''); if (isset($seen[$k])) $w[] = 'The same entry twice: ' . $l['label'] . ' ' . number_format((float) $l['amount'], 2) . ' – check it is not a double.'; $seen[$k] = 1; }
        $prev = DB::table('pay_slip_lines as l')->join('pay_slips as s', 's.id', '=', 'l.fk_id_slip')->where('s.fk_id_ent', $ent)->where('s.fk_id_account', $person)->where('s.period_month', date('Y-m-01', strtotime($ym . '-01 -1 month')))->whereIn('s.status', ['APPROVED', 'PAID'])->whereNotNull('l.rate')->where('l.rate', '>', 0)->pluck('l.rate', 'l.src_currency');
        foreach ($lines as $l) { $c = $l['src_currency'] ?? null; $r = (float) ($l['rate'] ?? 0); if ($c && $r > 0 && isset($prev[$c]) && abs($r - (float) $prev[$c]) / (float) $prev[$c] >= 0.15) { $w[] = "Rate $c " . rtrim(rtrim(number_format($r, 4), '0'), '.') . ' is far from last month (' . rtrim(rtrim(number_format((float) $prev[$c], 4), '0'), '.') . ') – check the payout rate.'; unset($prev[$c]); } }
        return $w;
    }

    /** The part of the month a contract runs: [share 0..1, label]. Calendar days, as the month has them; a whole month is [1, '']. */
    public static function part(object $j, string $ym): array
    {
        $from = strtotime($ym . '-01'); $to = strtotime(date('Y-m-t', $from)); $all = (int) date('t', $from);
        $a = $j->d_job_start_date ? max($from, strtotime((string) $j->d_job_start_date)) : $from; $b = $j->d_end_date ? min($to, strtotime((string) $j->d_end_date)) : $to;
        $n = max(0, (int) round(($b - $a) / 86400) + 1); if ($n >= $all) return [1.0, ''];
        return [$n / $all, " · $n of $all days (" . date('j M', $a) . ' – ' . date('j M', $b) . ')'];
    }

    /** Everyone who has pay in the month: a running contract, an entry, a person line or a loan taken from the pay. */
    public static function people(int $ent, string $ym): array
    {
        $first = $ym . '-01'; $ids = self::jobs($ent, $ym)->pluck('fk_id_account')->all();
        $ids = array_merge($ids, DB::table('pay_entries')->where('fk_id_ent', $ent)->where('period_month', $first)->where('f_active', 1)->pluck('fk_id_account')->all());
        $ids = array_merge($ids, self::standing($ent, $ym)->whereNotNull('fk_id_account')->whereNull('fk_id_branch')->pluck('fk_id_account')->all());
        $ids = array_merge($ids, DB::table('fin_loans')->where('company_id', $ent)->where('f_payroll', 1)->where('is_active', 1)->where('balance', '>', 0)->get(['fk_id_account', 'counterparty'])->map(fn ($l) => $l->fk_id_account ?: (ctype_digit((string) $l->counterparty) ? (int) $l->counterparty : null))->all());      // the loan form keeps the person in Counterparty
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    private static function standing(int $ent, string $ym): \Illuminate\Support\Collection
    {
        $first = $ym . '-01';
        return DB::table('pay_standing as s')->join('pay_items as i', 'i.id', '=', 's.fk_id_pay_item')->where('s.fk_id_ent', $ent)->where('s.f_active', 1)
            ->where(fn ($w) => $w->whereNull('s.month_from')->orWhere('s.month_from', '<=', date('Y-m-t', strtotime($first))))->where(fn ($w) => $w->whereNull('s.month_to')->orWhere('s.month_to', '>=', $first))
            ->get(['s.*', 'i.code', 'i.name', 'i.kind', 'i.f_shop_cost', 'i.default_currency']);
    }

    /** The money a loan's balance is kept in: a loan made on Money › Loans is kept in the base money (as booked), any other in its own currency. */
    private static function loanCur(object $l, string $pay, int $ent): string { return strtoupper((string) (! empty($l->journal_id) ? Fx::base($ent) : ($l->currency ?: $pay))); }

    /** Amount in the pay currency: the contract's pay rate for the shop's money, else FX through the base currency. Returns [value, rate]. */
    private static function conv(float $amt, ?string $cur, ?object $job, string $pay, string $end, int $ent): array
    {
        $cur = strtoupper((string) ($cur ?: $pay));
        if ($cur === $pay || $amt == 0.0) return [round($amt, 2), 1.0];
        if ($job && (float) ($job->payout_rate ?? 0) > 0 && $cur === self::shopCur($job, $ent)) return [round($amt * (float) $job->payout_rate, 2), (float) $job->payout_rate];
        $r = Fx::rate($cur, $end, $ent) / Fx::rate($pay, $end, $ent);
        return [round($amt * $r, 2), round($r, 6)];
    }

    private static function shopCur(?object $job, int $ent): string { return $job && ! empty($job->fk_id_payout_currency) ? Fx::code((int) $job->fk_id_payout_currency, $ent) : Fx::base($ent); }

    private static function payCur(\Illuminate\Support\Collection $jobs, int $ent): string
    {
        foreach ($jobs as $j) if ($j->fk_id_currency) return Fx::code((int) $j->fk_id_currency, $ent);
        return Fx::base($ent);
    }

    /** Minus still owed by the person before this month: the newest slip of an earlier month that counts. */
    public static function carryIn(int $ent, int $person, string $ym): float
    {
        $s = DB::table('pay_slips')->where('fk_id_ent', $ent)->where('fk_id_account', $person)->where('period_month', '<', $ym . '-01')->whereNotIn('status', ['REPLACED', 'DRAFT'])->orderByDesc('period_month')->orderByDesc('id')->first();
        return $s ? round(max(0.0, (float) $s->carry_out - (float) DB::table('pay_slip_lines')->where('fk_id_slip', $s->id)->where('item_code', 'CARRY_OUT')->sum('src_amount')), 2) : 0.0;      // the shop minus is taken shop by shop (shopCarryIn)
    }

    /** Minus of one shop still to be taken from the person's next months there (the newest earlier slip that counts). */
    public static function shopCarryIn(int $ent, int $person, int $branch, string $ym): float
    {
        $s = DB::table('pay_slips')->where('fk_id_ent', $ent)->where('fk_id_account', $person)->where('period_month', '<', $ym . '-01')->whereNotIn('status', ['REPLACED', 'DRAFT'])
            ->whereExists(fn ($q) => $q->from('pay_slip_lines as l')->whereColumn('l.fk_id_slip', 'pay_slips.id')->where('l.fk_id_branch', $branch))->orderByDesc('period_month')->orderByDesc('id')->first();
        return $s ? round((float) DB::table('pay_slip_lines')->where('fk_id_slip', $s->id)->where('fk_id_branch', $branch)->where('item_code', 'CARRY_OUT')->sum('src_amount'), 2) : 0.0;
    }

    public static function capPct(int $ent, \Illuminate\Support\Collection $jobs): float
    {
        foreach ($jobs as $j) if ($j->deduct_cap_pct !== null && $j->deduct_cap_pct !== '') return max(0.0, min(100.0, (float) $j->deduct_cap_pct));
        return max(0.0, min(100.0, (float) (Settings::get('PAY_DEDUCT_CAP_PCT', $ent, '30') ?: 30)));
    }

    /** The pay slip of one person and month, worked out now (nothing saved). */
    public static function slip(int $ent, int $person, string $ym): array
    {
        $ym = self::month($ym); $first = $ym . '-01'; $end = date('Y-m-t', strtotime($first));
        $jobs = self::jobs($ent, $ym, $person); $pay = self::payCur($jobs, $ent); $lines = []; $warn = []; $storeBears = 0.0;
        $items = DB::table('pay_items')->where(fn ($w) => $w->where('fk_id_ent', $ent)->orWhereNull('fk_id_ent'))->get()->keyBy('code');
        $line = function (string $code, string $label, float $amt, ?float $src = null, ?string $cur = null, ?float $rate = null, array $x = []) use (&$lines, $items) {
            if (round($amt, 2) == 0.0 && empty($x['keep'])) return; unset($x['keep']);
            $lines[] = ['item_code' => $code, 'fk_id_pay_item' => $items[$code]->id ?? null, 'label' => mb_substr($label, 0, 160), 'amount' => round($amt, 2), 'src_amount' => $src !== null ? round($src, 2) : null, 'src_currency' => $cur, 'rate' => $rate] + $x;
        };
        $standing = self::standing($ent, $ym);
        foreach ($jobs as $j) {
            $model = self::model($j); $shop = $j->shop_no ? trim($j->shop_no . ' ' . $j->shop_name) : 'no shop'; $sc = self::shopCur($j, $ent); $pct = (float) $j->share_percentage;
            $base = ['fk_id_job' => (int) $j->id, 'fk_id_branch' => $j->fk_id_branch ?: null];
            $rowPart = 0.0;      // what this shop gives / takes before the loss rule (share, commission, rent, shop costs)
            $st = $j->fk_id_branch ? DB::table('va_statements')->where('fk_id_ent', $ent)->where('fk_id_branch', $j->fk_id_branch)->where('period_month', $first)->whereIn('status', ['APPROVED', 'WAITING'])->orderByRaw("status = 'APPROVED' DESC")->orderByDesc('version_no')->first() : null;
            if (in_array($model, ['PROFIT_SHARE', 'SALARY_SHARE'], true)) {
                $est = ! $st && $j->fk_id_branch ? DB::table('pay_estimates')->where('fk_id_ent', $ent)->where('fk_id_account', $person)->where('fk_id_branch', $j->fk_id_branch)->where('period_month', $first)->where('f_active', 1)->first() : null;
                if ($est) {      // owner 17-12 22:24: the month runs on an estimate until the real statement comes – marked on the line, and the statement takes its place by itself
                    $amt = round((float) $est->profit * $pct / 100, 2); [$v, $r] = self::conv($amt, $sc, $j, $pay, $end, $ent); $rowPart += $v;
                    $line('VA_SHARE', "ESTIMATE · VA share $shop · " . rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . ' % of ' . number_format((float) $est->profit, 2) . " $sc" . ($est->note ? " ({$est->note})" : ''), $v, $amt, $sc, $r, $base + ['source_table' => 'pay_estimates', 'source_id' => (int) $est->id, 'keep' => true]);
                    $warn[] = "$shop: ESTIMATE – no VA statement yet; the share is worked from " . ($est->note ?: 'an estimate') . '. The real statement takes its place by itself.';
                }
                elseif (! $st) $warn[] = "$shop: no VA statement for the month yet – the profit share is 0 until it is made and approved.";
                elseif ((int) $st->fk_id_va !== $person) $warn[] = "$shop: the VA statement is for another person – the share is not counted here.";
                else {
                    if ($st->status !== 'APPROVED') $warn[] = "$shop: VA statement version {$st->version_no} waits for the Owner – the share may change.";
                    if ($pct > 0 && abs((float) $st->va_share_pct - $pct) > 0.001) $warn[] = "$shop: the statement used {$st->va_share_pct} % but the contract says $pct %.";
                    [$v, $r] = self::conv((float) $st->va_share_amount, $sc, $j, $pay, $end, $ent); $rowPart += $v;
                    $line('VA_SHARE', "VA share $shop · " . rtrim(rtrim(number_format((float) $st->va_share_pct, 2, '.', ''), '0'), '.') . ' % of ' . number_format((float) $st->after_fee_profit, 2) . " $sc", $v, (float) $st->va_share_amount, $sc, $r, $base + ['source_table' => 'va_statements', 'source_id' => (int) $st->id, 'keep' => true]);
                }
            }
            if ($model === 'COMMISSION') {
                if (! $st) $warn[] = "$shop: no VA statement – the commission needs the month's sales.";
                else { $c = round((float) $st->sale_total * $pct / 100, 2); [$v, $r] = self::conv($c, $sc, $j, $pay, $end, $ent); $rowPart += $v; $line('COMMISSION', "Commission $shop · $pct % of sales " . number_format((float) $st->sale_total, 2) . " $sc", $v, $c, $sc, $r, $base + ['source_table' => 'va_statements', 'source_id' => (int) $st->id]); }
            }
            [$part, $days] = self::part($j, $ym);      // started or ended inside the month: only the days worked
            if (in_array($model, ['SALARY', 'SALARY_SHARE'], true) && (float) $j->salary > 0) {
                $sal = round((float) $j->salary * $part, 2); [$v, $r] = self::conv($sal, Fx::code((int) $j->fk_id_currency ?: null, $ent), $j, $pay, $end, $ent);
                $line('SALARY', 'Salary' . ($j->fk_id_branch ? " · $shop" : '') . $days, $v, $sal, Fx::code((int) $j->fk_id_currency ?: null, $ent), $r, $base + ['source_table' => 't_account_job_history', 'source_id' => (int) $j->id]);
            }
            if ($model === 'LUMP_SUM' && (float) $j->fixed_amount > 0) $line('SALARY', 'Fixed amount' . ($j->fk_id_branch ? " · $shop" : '') . $days, round((float) $j->fixed_amount * $part, 2), null, null, null, $base + ['source_table' => 't_account_job_history', 'source_id' => (int) $j->id]);
            if (in_array($model, ['RENT_THEIRS', 'RENT_OURS'], true) && (float) $j->fixed_amount > 0) { $rowPart -= (float) $j->fixed_amount; $line('RENT', "Rent $shop", -(float) $j->fixed_amount, null, null, null, $base + ['source_table' => 't_account_job_history', 'source_id' => (int) $j->id]); }
            // shop costs of this shop
            if ($j->fk_id_branch) foreach ($standing->where('fk_id_branch', (int) $j->fk_id_branch) as $s) {
                $cur = $s->currency_code ?: ($s->default_currency === 'SHOP' ? $sc : ($s->default_currency ?: $pay)); [$v, $r] = self::conv((float) $s->amount, $cur, $j, $pay, $end, $ent);
                $bearer = $s->bearer ?: self::bearerOf($j); $kindSign = $s->kind === 'EARNING' ? 1 : -1;
                if (! (int) $s->f_shop_cost && $s->kind === 'EARNING') { $rowPart += $v; $line($s->code, "{$s->name} $shop", $v, (float) $s->amount, $cur, $r, $base + ['source_table' => 'pay_standing', 'source_id' => (int) $s->id]); continue; }
                $part = $bearer === 'STORE' ? 0.0 : ($bearer === 'SHARE' ? round($v * $pct / 100, 2) : $v); $storeBears += round($v - $part, 2);
                $rowPart += $kindSign * $part;
                $line($s->code, "{$s->name} $shop" . ($bearer === 'SHARE' ? " · $pct % of " . number_format((float) $s->amount, 2) . " $cur" : ''), $kindSign * $part, (float) $s->amount, $cur, $r, $base + ['bearer' => $bearer, 'source_table' => 'pay_standing', 'source_id' => (int) $s->id, 'keep' => $bearer === 'STORE']);
            }
            // owner 17-12 14:02: a minus of the shop is taken from the same shop's next months first, before the share is paid
            $carryShop = $j->fk_id_branch ? self::shopCarryIn($ent, $person, (int) $j->fk_id_branch, $ym) : 0.0;
            if ($carryShop > 0) { $rowPart -= $carryShop; $line('MINUS_RECOVERY', "Minus of $shop from earlier months", -$carryShop, null, null, null, $base + ['keep' => true]); }
            if ($rowPart < 0) {
                $rule = self::lossOf($j);
                if ($rule === 'STORE') { $storeBears += -$rowPart; $line('ADJUSTMENT_PLUS', "Minus of $shop borne by the store", -$rowPart, null, null, null, $base + ['bearer' => 'STORE']); }
                else {
                    $keep = $rule === 'SHARE' && $pct < 100 ? round(-$rowPart * $pct / 100, 2) : round(-$rowPart, 2); $back = round(-$rowPart - $keep, 2);
                    if ($back > 0) { $storeBears += $back; $line('ADJUSTMENT_PLUS', "Minus of $shop: store bears " . (100 - $pct) . ' %', $back, null, null, null, $base + ['bearer' => 'SHARE']); }
                    $line('ADJUSTMENT_PLUS', "Minus of $shop carried to next month", $keep, null, null, null, $base);
                    $line('CARRY_OUT', "Minus of $shop to take from next month", 0.0, $keep, $pay, null, $base + ['keep' => true]);
                    $warn[] = "$shop: the month is minus " . number_format($keep, 2) . " $pay – taken from this shop's next months.";
                }
            }
        }
        // person lines every month (allowance, fixed deduction …)
        $mainJob = $jobs->first();
        foreach ($standing->where('fk_id_account', $person)->whereNull('fk_id_branch') as $s) {
            $cur = $s->currency_code ?: ($s->default_currency === 'SHOP' ? self::shopCur($mainJob, $ent) : ($s->default_currency ?: $pay)); [$v, $r] = self::conv((float) $s->amount, $cur, $mainJob, $pay, $end, $ent);
            $line($s->code, $s->name . ($s->note ? ' · ' . $s->note : ''), $s->kind === 'EARNING' ? $v : -$v, (float) $s->amount, $cur, $r, ['source_table' => 'pay_standing', 'source_id' => (int) $s->id]);
        }
        foreach (DB::table('pay_entries as e')->join('pay_items as i', 'i.id', '=', 'e.fk_id_pay_item')->where('e.fk_id_ent', $ent)->where('e.fk_id_account', $person)->where('e.period_month', $first)->where('e.f_active', 1)->get(['e.*', 'i.code', 'i.name', 'i.kind', 'i.default_currency']) as $e) {
            $job = $e->fk_id_branch ? ($jobs->firstWhere('fk_id_branch', (int) $e->fk_id_branch) ?? $mainJob) : $mainJob;
            $cur = $e->currency_code ?: ($e->default_currency === 'SHOP' ? self::shopCur($job, $ent) : ($e->default_currency ?: $pay)); [$v, $r] = self::conv((float) $e->amount, $cur, $job, $pay, $end, $ent);
            $line($e->code, $e->name . ($e->note ? ' · ' . $e->note : ''), $e->kind === 'EARNING' ? $v : -$v, (float) $e->amount, $cur, $r, ['fk_id_branch' => $e->fk_id_branch ?: null, 'source_table' => 'pay_entries', 'source_id' => (int) $e->id]);
        }
        // owner 17-12 19:35: never pay twice – a VA-statement share or salary payable of the same person and month already paid from the bank comes off
        foreach (DB::table('fin_cash_commitments')->where('fk_id_enterprise', $ent)->where('fk_id_payee', $person)->where('status', 'PAID')->whereIn('category_code', ['VA_SHARE_PAYOUT', 'SALARY_VA'])
            ->where(fn ($w) => $w->where('dedupe_key', 'like', "VA_SHARE:$person:%:$ym")->orWhere('dedupe_key', 'like', "SALARY:$person:%:$ym"))->get() as $c) {
            try { $v = round((float) $c->amount_gbp / Fx::rate($pay, $end, $ent), 2); } catch (\RuntimeException) { $v = (float) $c->amount; }
            $line('ALREADY_PAID', 'Already paid from the bank · ' . ($c->what ?: $c->dedupe_key), -$v, (float) $c->amount_gbp, Fx::base($ent), null, ['source_table' => 'fin_cash_commitments', 'source_id' => (int) $c->id]);
        }
        $earn = round(array_sum(array_map(fn ($l) => max(0, $l['amount']), $lines)), 2); $ded = round(-array_sum(array_map(fn ($l) => min(0, $l['amount']), $lines)), 2);
        $pre = round($earn - $ded, 2);
        // recoveries: minus carried in, then loans / advances – together never more than the cap of this month's pay
        $carryIn = self::carryIn($ent, $person, $ym); $cap = self::capPct($ent, $jobs); $room = round(max(0.0, $pre) * $cap / 100, 2); $rec = 0.0; $carryLeft = $carryIn;
        if ($carryIn > 0) { $take = min($carryIn, $room); $room -= $take; $rec += $take; $carryLeft = round($carryIn - $take, 2); $line('MINUS_RECOVERY', 'Minus carried from earlier months' . ($take < $carryIn ? ' (part; ' . number_format($carryIn - $take, 2) . " $pay stays)" : ''), -$take, null, null, null, ['keep' => true]); }
        foreach (DB::table('fin_loans')->where('company_id', $ent)->where(fn ($w) => $w->where('fk_id_account', $person)->orWhere(fn ($x) => $x->whereNull('fk_id_account')->where('counterparty', (string) $person)))->where('f_payroll', 1)->where('is_active', 1)->where('balance', '>', 0)->orderBy('start_date')->orderBy('id')->get() as $l) {
            if ($l->start_date && $l->start_date > $end) continue;
            $lc = self::loanCur($l, $pay, $ent); $inst = (float) ($l->instalment ?: 0); if ($inst > 0 && $lc !== strtoupper((string) ($l->currency ?: $lc))) $inst = round($inst * Fx::rate($l->currency, $end, $ent) / Fx::rate($lc, $end, $ent), 2);
            $want = min((float) $l->balance, $inst > 0 ? $inst : (float) $l->balance); [$wv] = self::conv($want, $lc, $mainJob, $pay, $end, $ent); $take = round(min($wv, max(0.0, $room)), 2);
            if ($take < $wv) $warn[] = 'Loan / advance ' . ($l->note ?: '#' . $l->id) . ': only ' . number_format($take, 2) . " of " . number_format($wv, 2) . " $pay taken – the $cap % cap.";
            $cut = $wv > 0 ? round($take * $want / $wv, 2) : 0.0;      // what the loan itself goes down by, in the loan's own money (audit 24-12: a pound loan was wiped by a rupee instalment)
            if ($take > 0 && ! $l->journal_id) $warn[] = 'Loan / advance ' . ($l->note ?: '#' . $l->id) . ' is not in the books (it was not made on Money › Loans) – its part of the pay does not become a cost.';
            if ($take > 0) { $room -= $take; $rec += $take; $line(str_contains(strtoupper((string) $l->note), 'ADVANCE') ? 'ADVANCE_RECOVERY' : 'LOAN_INSTALMENT', 'Instalment · ' . ($l->note ?: 'loan #' . $l->id) . ' · balance after ' . number_format(max(0, (float) $l->balance - $cut), 2) . ' ' . $lc, -$take, $cut, $lc, $cut > 0 ? round($take / $cut, 6) : null, ['source_table' => 'fin_loans', 'source_id' => (int) $l->id]); }
        }
        $net = round($pre - $rec, 2); $carryOut = $carryLeft;
        if ($net < 0) { $carryOut = round($carryOut - $net, 2); $warn[] = 'The month is minus ' . number_format(-$net, 2) . " $pay – carried to the next months."; $net = 0.0; }
        $carryOut = round($carryOut + array_sum(array_map(fn ($l) => $l['item_code'] === 'CARRY_OUT' ? (float) $l['src_amount'] : 0.0, $lines)), 2);      // all the minus still owed: person part + shop parts
        foreach (self::checks($ent, $person, $ym, $net, $pay, $lines) as $w) $warn[] = $w;      // the tool looks before the owner approves
        $acc = DB::table('t_account')->where('id', $person)->first();
        try { $gbp = $pay === Fx::base($ent) ? $net : round($net * Fx::rate($pay, $end, $ent), 2); } catch (\RuntimeException) { $gbp = null; $warn[] = "No FX rate for $pay – the base amount is left empty."; }
        return ['person' => $person, 'name' => $acc ? trim(($acc->account_code ? $acc->account_code . ' - ' : '') . trim($acc->first_name . ' ' . $acc->sur_name)) : "#$person", 'month' => $ym, 'pay_currency' => $pay,
            'earnings' => $earn, 'deductions' => $ded, 'recoveries' => round($rec, 2), 'store_bears' => round($storeBears, 2), 'carry_in' => $carryIn, 'carry_out' => $carryOut, 'net_pay' => $net, 'net_pay_gbp' => $gbp, 'cap_pct' => $cap,
            'shops' => $jobs->map(fn ($j) => ['job' => (int) $j->id, 'shop' => $j->shop_no ? trim($j->shop_no . ' ' . $j->shop_name) : null, 'model' => self::model($j), 'bearer' => self::bearerOf($j), 'loss' => self::lossOf($j), 'pct' => (float) $j->share_percentage])->all(),
            'lines' => $lines, 'warnings' => array_values(array_unique($warn))];
    }

    /** Work out the month for everyone and save it as a new version that waits for the Owner. */
    public static function run(string $ym, ?object $u): array
    {
        Perm::need($u, 'money.payroll'); $ym = self::month($ym); $ent = (int) Context::ent(); $first = $ym . '-01';
        return DB::transaction(function () use ($ym, $first, $ent, $u) {
            $locked = DB::table('pay_runs')->where('fk_id_ent', $ent)->where('period_month', $first)->where('status', 'APPROVED')->lockForUpdate()->first();
            if ($locked) throw new \InvalidArgumentException(date('F Y', strtotime($first)) . ' is approved and locked. A change goes into the next month as an adjustment, or the Owner reopens it.');
            $v = (int) DB::table('pay_runs')->where('fk_id_ent', $ent)->where('period_month', $first)->max('version_no') + 1;
            $old = DB::table('pay_runs')->where('fk_id_ent', $ent)->where('period_month', $first)->whereIn('status', ['DRAFT', 'WAITING'])->pluck('id');
            DB::table('pay_runs')->whereIn('id', $old)->update(['status' => 'REPLACED', 'updated_at' => now()]); DB::table('pay_slips')->whereIn('fk_id_run', $old)->update(['status' => 'REPLACED', 'updated_at' => now()]);
            $run = (int) DB::table('pay_runs')->insertGetId(['fk_id_ent' => $ent, 'period_month' => $first, 'status' => 'WAITING', 'version_no' => $v, 'created_by' => $u->id ?? null, 'created_at' => now(), 'updated_at' => now()]);
            [$n, $w] = self::fill($run, $ent, $ym, []);

            foreach (DB::table('t_users')->where('fk_id_ent', $ent)->where('role_code', 'OWNER')->where('f_active', 1)->pluck('id') as $o) Notify::push((int) $o, 'APPROVAL', 'Team pay ' . date('F Y', strtotime($first)) . " to approve: $n people" . ($w ? " · $w things to look at" : ''), '#/payroll?month=' . $ym);
            try { TaskEngine::open('PAY_APPROVE', [$ym], 'Approve the team pay of ' . date('F Y', strtotime($first)) . " – $n people", ['ent' => $ent, 'module' => 'pay_runs', 'record_id' => $run, 'fix_url' => '#/payroll?month=' . $ym]); } catch (\Throwable $e) {}
            Audit::log('pay_runs', $run, 'INSERT', ['month' => $ym, 'version' => $v, 'people' => $n], null, $ent);
            return ['message' => "Team pay $ym version $v worked out for $n people. It waits for the Owner." . ($w ? " $w things to look at are marked." : ''), 'run' => $run, 'version' => $v, 'people' => $n];
        });
    }

    /** Slips of a run from the inputs of now; a hold / dispute of a person stays. Returns [people, warnings]. */
    private static function fill(int $run, int $ent, string $ym, array $marks): array
    {
        $first = $ym . '-01'; $n = 0; $tot = 0.0; $w = 0;
        foreach (self::people($ent, $ym) as $p) {
            $s = self::slip($ent, $p, $ym); if (! $s['lines'] && ! $s['carry_in']) continue; $m = $marks[$p] ?? null;
            $id = (int) DB::table('pay_slips')->insertGetId(['fk_id_run' => $run, 'fk_id_ent' => $ent, 'fk_id_account' => $p, 'period_month' => $first, 'pay_currency' => $s['pay_currency'], 'earnings' => $s['earnings'], 'deductions' => $s['deductions'], 'recoveries' => $s['recoveries'],
                'store_bears' => $s['store_bears'], 'carry_in' => $s['carry_in'], 'carry_out' => $s['carry_out'], 'net_pay' => $s['net_pay'], 'net_pay_gbp' => $s['net_pay_gbp'], 'status' => $m->status ?? 'WAITING', 'reason' => $m->reason ?? null,
                'warnings' => $s['warnings'] ? json_encode($s['warnings']) : null, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($s['lines'] as $l) DB::table('pay_slip_lines')->insert(['fk_id_slip' => $id] + array_intersect_key($l, array_flip(['fk_id_job', 'fk_id_branch', 'fk_id_pay_item', 'item_code', 'label', 'amount', 'src_amount', 'src_currency', 'rate', 'bearer', 'source_table', 'source_id', 'note'])));
            $n++; $tot += (float) $s['net_pay_gbp']; $w += count($s['warnings']);
        }
        DB::table('pay_runs')->where('id', $run)->update(['people' => $n, 'net_total' => round($tot, 2), 'updated_at' => now()]);
        return [$n, $w];
    }

    /**
     * Owner 17-12 14:02: switch a thing Off / On, change a contract, add an entry → the month that is not approved yet works itself out again at once,
     * from that point; approved months never move (a change goes into the next month). Holds and disputes stay.
     */
    public static function refresh(?int $ent = null, ?string $fromYm = null): int
    {
        $ent ??= (int) Context::ent(); if (! $ent || ! \Illuminate\Support\Facades\Schema::hasTable('pay_runs')) return 0; $done = 0;
        foreach (DB::table('pay_runs')->where('fk_id_ent', $ent)->where('status', 'WAITING')->when($fromYm, fn ($q) => $q->where('period_month', '>=', $fromYm . '-01'))->orderBy('period_month')->get() as $r) {
            DB::transaction(function () use ($r, $ent) {
                $ids = DB::table('pay_slips')->where('fk_id_run', $r->id)->pluck('id'); $marks = DB::table('pay_slips')->where('fk_id_run', $r->id)->whereIn('status', ['HELD', 'DISPUTED'])->get(['fk_id_account', 'status', 'reason'])->keyBy('fk_id_account')->all();
                DB::table('pay_slip_lines')->whereIn('fk_id_slip', $ids)->delete(); DB::table('pay_slips')->whereIn('id', $ids)->delete();
                self::fill((int) $r->id, $ent, substr((string) $r->period_month, 0, 7), $marks);
            });
            $done++;
        }
        return $done;
    }

    /** A save in one of the inputs of the pay: work the open months out again (never fails the save). */
    public static function inputChanged(string $table, ?int $ent = null): void
    {
        if (! in_array($table, ['pay_entries', 'pay_standing', 'pay_items', 't_account_job_history', 'fin_loans', 'va_statements'], true)) return;
        try { self::refresh($ent); } catch (\Throwable $e) { \Illuminate\Support\Facades\Log::info('Payroll refresh: ' . $e->getMessage()); }
    }

    /** Currencies for pay: Pakistani rupee and British pound first, then Indian rupee and Bangladeshi taka, then the rest (owner 17-12 14:35). */
    public static function currencies(): array
    {
        return DB::table('cat_currency')->where(fn ($w) => $w->whereNull('f_active')->orWhere('f_active', 1))->orderByRaw("FIELD(currency_code, 'BDT', 'INR', 'GBP', 'PKR') DESC")->orderBy('currency_code')
            ->get(['id', 'currency_code', 'currency_name'])->map(fn ($c) => ['id' => (int) $c->id, 'code' => $c->currency_code, 'name' => trim($c->currency_code . ' · ' . $c->currency_name, ' ·'), 'top' => in_array($c->currency_code, ['PKR', 'GBP'], true)])->all();
    }

    private static function opts(string $list): array
    {
        return DB::table('sys_field_options')->where('list_code', $list)->where('f_active', 1)->orderBy('sort')->get(['value', 'label'])->map(fn ($o) => ['value' => $o->value, 'label' => $o->label])->all();
    }

    /** Every contract (job-history row) of the company with what the pay needs; what is missing is said per row. */
    public static function contracts(?object $u, bool $all = false): array
    {
        $ent = (int) Context::ent(); $today = date('Y-m-d');
        $rows = DB::table('t_account_job_history as j')->join('t_account as a', 'a.id', '=', 'j.fk_id_account')->leftJoin('t_branches as b', 'b.id', '=', 'j.fk_id_branch')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'j.fk_id_marketplace')
            ->where(fn ($w) => $w->where('a.fk_id_ent', $ent)->orWhere('b.fk_id_ent', $ent))->when(! $all, fn ($q) => $q->where(fn ($w) => $w->whereNull('j.d_end_date')->orWhere('j.d_end_date', '>=', $today)))
            ->orderByRaw('COALESCE(j.f_active, 1) DESC')->orderBy('a.first_name')->orderBy('b.shop_no')
            ->get(['j.*', 'a.account_code', DB::raw("TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)) as person"), 'b.shop_no', 'b.shop_name', 'b.fk_id_payout_currency', 'm.marketplace_short']);
        $out = $rows->map(function ($j) use ($ent) {
            $model = self::model($j); $miss = [];
            if (! $model) $miss[] = 'pay model'; if (! $j->fk_id_currency) $miss[] = 'pay currency';
            if (in_array($model, ['PROFIT_SHARE', 'SALARY_SHARE', 'COMMISSION'], true) && ! (float) $j->share_percentage) $miss[] = 'share %';
            if (in_array($model, ['SALARY', 'SALARY_SHARE'], true) && ! (float) $j->salary) $miss[] = 'salary';
            if (in_array($model, ['LUMP_SUM', 'RENT_THEIRS', 'RENT_OURS'], true) && ! (float) $j->fixed_amount) $miss[] = 'fixed amount';
            $shopCur = $j->fk_id_payout_currency ? Fx::code((int) $j->fk_id_payout_currency, $ent) : null; $payCur = $j->fk_id_currency ? Fx::code((int) $j->fk_id_currency, $ent) : null;
            if (in_array($model, ['PROFIT_SHARE', 'SALARY_SHARE', 'COMMISSION'], true) && $shopCur && $payCur && $shopCur !== $payCur && ! (float) $j->payout_rate) $miss[] = "pay rate ($shopCur → $payCur) – else the FX rate of the month";
            return ['id' => (int) $j->id, 'person' => trim(($j->account_code ? $j->account_code . ' - ' : '') . $j->person), 'person_id' => (int) $j->fk_id_account, 'marketplace' => $j->marketplace_short, 'shop' => $j->shop_no ? trim($j->shop_no . ' ' . $j->shop_name) : null,
                'on' => $j->f_active === null || (int) $j->f_active === 1, 'start' => $j->d_job_start_date, 'end' => $j->d_end_date, 'pay_model' => $j->pay_model, 'model_now' => $model, 'cost_bearer' => $j->cost_bearer, 'bearer_now' => self::bearerOf($j), 'loss_rule' => $j->loss_rule, 'loss_now' => self::lossOf($j), 'carries' => self::carries((int) $j->fk_id_account),
                'share' => $j->share_percentage !== null ? (float) $j->share_percentage : null, 'salary' => (float) $j->salary, 'fixed_amount' => $j->fixed_amount !== null ? (float) $j->fixed_amount : null, 'currency' => $j->fk_id_currency ? (int) $j->fk_id_currency : null, 'currency_code' => $payCur,
                'payout_rate' => $j->payout_rate !== null ? (float) $j->payout_rate : null, 'shop_currency' => $shopCur, 'cap' => $j->deduct_cap_pct !== null ? (float) $j->deduct_cap_pct : null, 'missing' => $miss];
        })->all();
        $miss = count(array_filter($out, fn ($r) => $r['on'] && $r['missing']));
        try { if ($miss) TaskEngine::open('PAY_SETUP', ['contracts'], "Team pay: $miss running contracts have something missing (pay currency, model, rate …)", ['ent' => $ent, 'fix_url' => '#/payroll?tab=contracts']); else TaskEngine::close('PAY_SETUP', ['contracts'], 'Every running contract complete'); } catch (\Throwable $e) {}
        return ['rows' => $out, 'missing' => count(array_filter($out, fn ($r) => $r['on'] && $r['missing'])), 'models' => self::opts('PAY_MODEL'), 'bearers' => self::opts('PAY_BEARER'), 'losses' => self::opts('PAY_LOSS_RULE'), 'currencies' => self::currencies(),
            'cap_default' => (float) (Settings::get('PAY_DEDUCT_CAP_PCT', $ent, '30') ?: 30), 'carry_from' => self::carryFrom(), 'expense_at' => self::expenseAt($ent), 'expense_opts' => self::opts('PAY_EXPENSE_AT'), 'can_rules' => $u && Perm::has($u, 'money.payrollApprove'), 'can_edit' => $u && Perm::has($u, 'money.payroll')];
    }

    /** One box of a contract changed from the team pay screen: saved through the form (checks, history), then the open months work themselves out again. */
    public static function saveContract(int $id, string $field, mixed $value, ?object $u): array
    {
        Perm::need($u, 'money.payroll');
        $ok = ['pay_model', 'cost_bearer', 'loss_rule', 'share_percentage', 'salary', 'fixed_amount', 'fk_id_currency', 'payout_rate', 'deduct_cap_pct', 'f_active', 'd_end_date'];
        if (! in_array($field, $ok, true)) throw new \InvalidArgumentException('This box cannot be changed here.');
        $j = DB::table('t_account_job_history as j')->join('t_account as a', 'a.id', '=', 'j.fk_id_account')->where('j.id', $id)->where('a.fk_id_ent', Context::ent())->first(['j.*']) ?? throw new \InvalidArgumentException('Contract not found.');
        $v = $value === '' ? null : $value;
        if ($field === 'f_active') $v = $v ? 1 : 0;
        if ($field === 'fk_id_currency' && $v === null && self::model($j)) throw new \InvalidArgumentException('The pay currency is a must for a contract that is paid through team pay.');
        if (in_array($field, ['share_percentage', 'deduct_cap_pct'], true) && $v !== null && ((float) $v < 0 || (float) $v > 100)) throw new \InvalidArgumentException('Use 0 to 100.');
        if (in_array($field, ['salary', 'fixed_amount', 'payout_rate'], true) && $v !== null && (float) $v < 0) throw new \InvalidArgumentException('Use a number of 0 or more.');
        if ($field === 'f_active') { DB::table('t_account_job_history')->where('id', $id)->update(['f_active' => $v]); Audit::log('t_account_job_history', $id, 'UPDATE', ['f_active' => ['from' => $j->f_active, 'to' => $v]], null, (int) Context::ent()); self::refresh((int) Context::ent()); }      // the On / Off switch is not a form box
        else RecordService::save('t_account_job_history', [$field => $v], $id);
        return ['message' => $field === 'f_active' ? ($v ? 'On – counts in the pay from now.' : 'Off – no longer counts; months already approved keep it.') : 'Saved. The months not approved yet are worked out again.'];
    }

    /** The two rules of the whole team pay (Owner): the most a recovery takes from one pay, and the day from which the minus-carried rule runs. The open months work themselves out again. */
    public static function saveRules(array $in, ?object $u): array
    {
        Perm::need($u, 'money.payrollApprove'); $ent = (int) Context::ent(); $ch = [];
        if (array_key_exists('cap', $in) && $in['cap'] !== null && $in['cap'] !== '') { $c = (float) $in['cap']; if ($c < 0 || $c > 100) throw new \InvalidArgumentException('The cap is 0 to 100 %.'); Settings::set('PAY_DEDUCT_CAP_PCT', rtrim(rtrim(number_format($c, 2, '.', ''), '0'), '.'), $ent, $u->id ?? null); $ch['cap'] = $c; }
        if (! empty($in['carry_from'])) { $d = (string) $in['carry_from']; if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || ! strtotime($d)) throw new \InvalidArgumentException('Give the day as a date.'); Settings::set('PAY_CARRY_FROM', $d, $ent, $u->id ?? null); $ch['carry_from'] = $d; }
        if (! empty($in['expense_at'])) { $e = strtoupper((string) $in['expense_at']); if (! in_array($e, array_column(self::opts('PAY_EXPENSE_AT'), 'value'), true)) throw new \InvalidArgumentException('Choose when the pay becomes a cost from the list.'); if ($e !== self::expenseAt($ent)) { Settings::set('PAY_EXPENSE_AT', $e, $ent, $u->id ?? null); $ch['expense_at'] = $e; } }
        if (! $ch) throw new \InvalidArgumentException('Nothing to save.');
        Settings::flush(); Audit::log('sys_settings', 0, 'UPDATE', ['team_pay_rules' => $ch], null, $ent); self::refresh($ent);
        return ['message' => 'Rules saved. The months not approved yet are worked out again.'];
    }

    /** Owner approves the month: locked; one payable per person; the statement payables of the same people and month give way; loan instalments booked. */
    public static function approve(int $runId, ?object $u, bool $withEstimates = false): array
    {
        Perm::need($u, 'money.payrollApprove');
        if (! $withEstimates && ($e = self::estimated($runId))) throw new \InvalidArgumentException("$e pay slip(s) rest on an ESTIMATE, not on the real VA statement. Make the statements first – or approve knowingly, then the estimate is paid as it stands.");
        $res = self::approveRun($runId, $u); $p = PaySlips::afterApprove($runId);
        if (! empty($res['journal'])) $res['message'] .= ' The cost is in the books of the month.';      // paper + message to every person – after the lock, a failed message never undoes the approval
        $res['message'] .= ' ' . $p['pdf'] . ' pay slips made as PDF' . ($p['sent'] ? ', ' . $p['sent'] . ' sent to the person' : '') . '.'; return $res + ['papers' => $p];
    }

    private static function approveRun(int $runId, ?object $u): array
    {
        return DB::transaction(function () use ($runId, $u) {
            $r = DB::table('pay_runs')->where('id', $runId)->where('fk_id_ent', Context::ent())->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Pay run not found.');
            if ($r->status !== 'WAITING') throw new \InvalidArgumentException('Only the newest pay run that waits can be approved. This one is ' . strtolower($r->status) . '.');
            $ent = (int) $r->fk_id_ent; $ym = substr((string) $r->period_month, 0, 7); $end = date('Y-m-t', strtotime((string) $r->period_month)); $n = 0;
            DB::table('pay_runs')->where('id', $runId)->update(['status' => 'APPROVED', 'approved_by' => $u->id, 'approved_at' => now(), 'updated_at' => now()]);
            foreach (DB::table('pay_slips')->where('fk_id_run', $runId)->whereIn('status', ['WAITING', 'HELD', 'DISPUTED'])->get() as $s) {
                $held = in_array($s->status, ['HELD', 'DISPUTED'], true); DB::table('pay_slips')->where('id', $s->id)->update((! $held ? ['status' => 'APPROVED'] : []) + ['cost_waits' => $held && self::expenseAt($ent) === 'APPROVAL' ? 1 : 0, 'updated_at' => now()]);
                DB::table('fin_cash_commitments')->where('fk_id_enterprise', $ent)->where('fk_id_payee', $s->fk_id_account)->where('status', 'COMMITTED')->whereIn('category_code', ['VA_SHARE_PAYOUT', 'SALARY_VA'])
                    ->where(fn ($w) => $w->where('dedupe_key', 'like', "VA_SHARE:{$s->fk_id_account}:%:$ym")->orWhere('dedupe_key', 'like', "SALARY:{$s->fk_id_account}:%:$ym"))->update(['status' => 'CANCELLED', 'updated_at' => now()]);
                if ((float) $s->net_pay > 0 && ! $held) {
                    $key = "PAY:{$s->fk_id_account}:$ym"; $d = ['source_table' => 'pay_slips', 'source_id' => $s->id, 'what' => mb_substr('Team pay ' . date('M Y', strtotime((string) $s->period_month)), 0, 120), 'due_on' => $end, 'amount' => (float) $s->net_pay,
                        'amount_gbp' => (float) ($s->net_pay_gbp ?? $s->net_pay), 'fk_id_payee' => $s->fk_id_account, 'category_code' => 'SALARY_VA', 'fk_id_currency' => DB::table('cat_currency')->where('currency_code', $s->pay_currency)->value('id')];
                    $have = DB::table('fin_cash_commitments')->where('dedupe_key', $key)->first();
                    if ($have) { if ($have->status !== 'PAID') DB::table('fin_cash_commitments')->where('id', $have->id)->update($d + ['status' => 'COMMITTED', 'updated_at' => now()]); }
                    else DB::table('fin_cash_commitments')->insert($d + ['fk_id_enterprise' => $ent, 'dedupe_key' => $key, 'status' => 'COMMITTED', 'updated_at' => now()]);
                }
                foreach (DB::table('pay_slip_lines')->where('fk_id_slip', $s->id)->where('source_table', 'fin_loans')->get() as $l) {
                    $loan = DB::table('fin_loans')->where('id', $l->source_id)->lockForUpdate()->first(); if (! $loan) continue;
                    $lc = self::loanCur($loan, (string) $s->pay_currency, $ent); $amt = $l->src_currency === $lc && $l->src_amount !== null ? round((float) $l->src_amount, 2) : round(-(float) $l->amount * Fx::rate((string) $s->pay_currency, $end, $ent) / Fx::rate($lc, $end, $ent), 2);
                    $amt = min($amt, round((float) $loan->balance, 2)); if ($amt <= 0) continue;
                    $pid = (int) DB::table('fin_loan_payments')->insertGetId(RecordService::fillNotNull('fin_loan_payments', ['fk_id_loan' => $loan->id, 'pay_date' => $end, 'principal' => $amt, 'interest' => 0, 'note' => mb_substr("Taken from team pay $ym (slip {$s->id})", 0, 255), 'created_by' => $u->id ?? null, 'created_at' => now()]));
                    $bal = round(max(0, (float) $loan->balance - $amt), 2); DB::table('fin_loans')->where('id', $loan->id)->update(['balance' => $bal, 'is_active' => $bal > 0 ? 1 : 0]);
                    // this part of the pay was earned too: a cost against the loan (1150) – no bank payment will ever carry it
                    if ($loan->journal_id && $loan->direction === 'GIVEN') DB::table('fin_loan_payments')->where('id', $pid)->update(['journal_id' => Ledger::post($ent, Ledger::periodLocked($ent, $ym) ? Ledger::openDate($ent) : $end, 'PAY_LOAN', $pid,
                        [['account' => '6100', 'debit' => $amt], ['account' => '1150', 'credit' => $amt, 'ref_id' => (int) ($loan->fk_id_account ?: $loan->id), 'memo' => "Pay slip {$s->id}"]], ['memo' => "Team pay $ym – loan instalment kept back"])]);
                }
                $n++;
            }
            try { TaskEngine::close('PAY_APPROVE', [$ym], 'Approved'); $due = (float) DB::table('pay_slips')->where('fk_id_run', $runId)->where('status', 'APPROVED')->where('net_pay', '>', 0)->sum('net_pay_gbp');
                if ($due > 0) TaskEngine::open('PAY_TO_PAY', [$ym], 'Pay the team pay of ' . date('F Y', strtotime((string) $r->period_month)) . ' – ' . number_format($due, 2) . ' ' . Fx::base($ent), ['ent' => $ent, 'module' => 'pay_runs', 'record_id' => $runId, 'amount' => $due, 'fix_url' => '#/payroll?month=' . $ym]); } catch (\Throwable $e) {}
            $jid = self::expenseAt($ent) === 'APPROVAL' ? self::postCost($ent, $runId, $ym, $end) : null;
            Audit::log('pay_runs', $runId, 'APPROVE', ['month' => $ym, 'slips' => $n], null, $ent);
            EventBus::fire('PAY_RUN_APPROVED', 'pay_runs', $runId, ['month' => $ym, 'slips' => $n], $ent);
            return ['message' => "Team pay $ym approved and locked. $n pay slips; the money to pay is now in Payables for Finance.", 'slips' => $n, 'journal' => $jid];
        });
    }

    /**
     * Fill a month with estimates (owner 17-12 22:24): the profit of each person × shop from the newest earlier month of the old salary sheet, only where the month has
     * no VA statement and no estimate yet. Nothing is counted: the month still waits for approval, every line says ESTIMATE, the real statement replaces it by itself.
     */
    public static function estimate(string $ym, ?object $u, bool $clear = false): array
    {
        Perm::need($u, 'money.payroll'); $ym = self::month($ym); $ent = (int) Context::ent(); $first = $ym . '-01';
        if (DB::table('pay_runs')->where('fk_id_ent', $ent)->where('period_month', $first)->where('status', 'APPROVED')->exists()) throw new \InvalidArgumentException(date('F Y', strtotime($first)) . ' is approved and locked.');
        if ($clear) { $n = DB::table('pay_estimates')->where('fk_id_ent', $ent)->where('period_month', $first)->delete(); Audit::log('pay_estimates', 0, 'UPDATE', ['month' => $ym, 'removed' => $n], null, $ent); self::refresh($ent); return ['message' => "$n estimates removed. The month is worked out again without them.", 'rows' => $n]; }
        $src = DB::table('pay_import_rows')->where('fk_id_ent', $ent)->where('f_copy', 0)->where('period_month', '<', $first)->whereNotNull('fk_id_account')->whereNotNull('fk_id_branch')->max('period_month');
        if (! $src) throw new \InvalidArgumentException('The old salary sheet has no earlier month with matched names to estimate from.');
        $note = 'from ' . date('M Y', strtotime((string) $src)) . ' of the old sheet'; $n = 0;
        foreach (DB::table('pay_import_rows')->where('fk_id_ent', $ent)->where('f_copy', 0)->where('period_month', $src)->whereNotNull('fk_id_account')->whereNotNull('fk_id_branch')->groupBy('fk_id_account', 'fk_id_branch')->get(['fk_id_account', 'fk_id_branch', DB::raw('SUM(profit) as profit')]) as $r) {
            if (DB::table('va_statements')->where('fk_id_ent', $ent)->where('fk_id_branch', $r->fk_id_branch)->where('period_month', $first)->whereIn('status', ['APPROVED', 'WAITING'])->exists()) continue;
            if (DB::table('pay_estimates')->where('fk_id_ent', $ent)->where('fk_id_account', $r->fk_id_account)->where('fk_id_branch', $r->fk_id_branch)->where('period_month', $first)->exists()) continue;
            DB::table('pay_estimates')->insert(['fk_id_ent' => $ent, 'fk_id_account' => $r->fk_id_account, 'fk_id_branch' => $r->fk_id_branch, 'period_month' => $first, 'profit' => round((float) $r->profit, 2), 'note' => $note, 'f_active' => 1, 'created_by' => $u->id ?? null, 'created_at' => now(), 'updated_at' => now()]); $n++;
        }
        Audit::log('pay_estimates', 0, 'INSERT', ['month' => $ym, 'rows' => $n, 'source' => substr((string) $src, 0, 7)], null, $ent);
        $run = $n ? self::run($ym, $u) : null;
        return ['message' => $n ? "$n shops filled with an estimate $note. The month is worked out and waits – nothing is counted until it is approved." : 'Nothing to fill: every shop has its statement or an estimate already.', 'rows' => $n, 'run' => $run['run'] ?? null];
    }

    /** How many slips of a run rest on an estimate. */
    public static function estimated(int $runId): int
    {
        return (int) DB::table('pay_slip_lines as l')->join('pay_slips as s', 's.id', '=', 'l.fk_id_slip')->where('s.fk_id_run', $runId)->where('l.source_table', 'pay_estimates')->distinct()->count('s.id');
    }

    /** When the team pay becomes a cost in the books: APPROVAL (the month it was earned – recommended) or PAYMENT (when the bank pays – as before). Setting PAY_EXPENSE_AT. */
    public static function expenseAt(int $ent): string
    {
        return strtoupper((string) Settings::get('PAY_EXPENSE_AT', $ent ?: null, 'APPROVAL')) === 'PAYMENT' ? 'PAYMENT' : 'APPROVAL';
    }

    /**
     * Cost at approval: one journal for the month – Salaries and VA cost (6100) against Salaries and VA payable (2300) per person, in the base money at the slip's own rate.
     * What the month close of a shop already put there as VA share (WATERFALL_VA) is not counted a second time.
     */
    private static function postCost(int $ent, int $runId, string $ym, string $end): ?int
    {
        $done = (float) DB::table('gl_lines as l')->join('gl_journals as j', 'j.id', '=', 'l.journal_id')->join('gl_accounts as a', 'a.id', '=', 'l.account_id')->where('j.fk_id_ent', $ent)->where('j.source_type', 'WATERFALL_VA')
            ->where('j.period', $ym)->whereNull('j.reversed_by_id')->whereNull('j.reverses_id')->where('a.code', '6100')->sum('l.debit');
        $lines = []; $tot = 0.0;
        foreach (DB::table('pay_slips')->where('fk_id_run', $runId)->where('status', 'APPROVED')->where('net_pay_gbp', '>', 0)->orderBy('id')->get() as $s) {
            $v = round((float) $s->net_pay_gbp, 2); $skip = min($v, $done); $done = round($done - $skip, 2); $v = round($v - $skip, 2); if ($v <= 0) continue;
            $lines[] = ['account' => '2300', 'credit' => $v, 'ref_id' => (int) $s->fk_id_account, 'memo' => "Pay slip {$s->id}", 'amount_cur' => (float) $s->net_pay]; $tot += $v;
        }
        if ($tot <= 0) return null;
        array_unshift($lines, ['account' => '6100', 'debit' => round($tot, 2)]);
        $jid = Ledger::post($ent, Ledger::periodLocked($ent, $ym) ? Ledger::openDate($ent) : $end, 'PAY_RUN', $runId, $lines, ['memo' => "Team pay $ym – cost at approval"]);
        DB::table('pay_runs')->where('id', $runId)->update(['journal_id' => $jid]);
        return $jid;
    }

    /** Was this person's pay already put in the books at approval, and is it still to pay? Then the bank line pays the payable (2300) – it is not a cost a second time. */
    public static function accrued(int $ent, int $person): bool
    {
        return DB::table('pay_slips as s')->join('pay_runs as r', 'r.id', '=', 's.fk_id_run')->where('s.fk_id_ent', $ent)->where('s.fk_id_account', $person)->where(fn ($w) => $w->where(fn ($x) => $x->whereNotNull('r.journal_id')->where('s.cost_waits', 0))->orWhereNotNull('s.cost_journal_id'))->where('r.status', 'APPROVED')->whereIn('s.status', ['APPROVED', 'PARTLY_PAID'])->exists();
    }

    /**
     * Owner reopens an approved month (owner 17-12 19:35): only while nothing of it is paid; the payables of the month are taken back, the loan instalments
     * booked by it are undone, and the month works itself out again from the inputs of now. The reason is kept.
     */
    public static function reopen(int $runId, ?string $reason, ?object $u): array
    {
        Perm::need($u, 'money.payrollApprove');
        if (mb_strlen(trim((string) $reason)) < 3) throw new \InvalidArgumentException('Write why the month is opened again.');
        return DB::transaction(function () use ($runId, $reason, $u) {
            $r = DB::table('pay_runs')->where('id', $runId)->where('fk_id_ent', Context::ent())->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Pay run not found.');
            if ($r->status !== 'APPROVED' || $r->source !== 'CALC') throw new \InvalidArgumentException('Only an approved month worked out in the tool can be opened again.');
            $ym = substr((string) $r->period_month, 0, 7); $slips = DB::table('pay_slips')->where('fk_id_run', $runId)->get();
            $paid = DB::table('fin_cash_commitments')->whereIn('dedupe_key', $slips->map(fn ($s) => "PAY:{$s->fk_id_account}:$ym")->all())->where('status', 'PAID')->count();
            if ($paid || $slips->where('status', 'PAID')->count()) throw new \InvalidArgumentException("$paid pay slip(s) of $ym are already paid from the bank – the month stays closed. A correction goes into the next month as an adjustment.");
            if (DB::table('pay_runs')->where('fk_id_ent', $r->fk_id_ent)->where('period_month', '>', $r->period_month)->where('status', 'APPROVED')->where('source', 'CALC')->exists()) throw new \InvalidArgumentException('A later month is approved already – open that one first.');
            DB::table('fin_cash_commitments')->whereIn('dedupe_key', $slips->map(fn ($s) => "PAY:{$s->fk_id_account}:$ym")->all())->whereIn('status', ['COMMITTED', 'PLANNED'])->update(['status' => 'CANCELLED', 'updated_at' => now()]);
            foreach (DB::table('pay_slip_lines')->whereIn('fk_id_slip', $slips->pluck('id'))->where('source_table', 'fin_loans')->get() as $l) {
                $pay = DB::table('fin_loan_payments')->where('fk_id_loan', $l->source_id)->where('note', 'like', "%(slip {$l->fk_id_slip})%")->first(); if (! $pay) continue;
                if ($pay->journal_id) Ledger::reverse((int) $pay->journal_id, Ledger::openDate((int) $r->fk_id_ent), "Team pay $ym opened again");
                DB::table('fin_loan_payments')->where('id', $pay->id)->delete(); DB::table('fin_loans')->where('id', $l->source_id)->update(['balance' => DB::raw('balance + ' . (float) $pay->principal), 'is_active' => 1]);
            }
            if (! empty($r->journal_id)) { Ledger::reverse((int) $r->journal_id, Ledger::openDate((int) $r->fk_id_ent), "Team pay $ym opened again"); DB::table('pay_runs')->where('id', $runId)->update(['journal_id' => null]); }
            foreach ($slips as $s) if (! empty($s->cost_journal_id)) Ledger::reverse((int) $s->cost_journal_id, Ledger::openDate((int) $r->fk_id_ent), "Team pay $ym opened again");
            DB::table('pay_slips')->where('fk_id_run', $runId)->update(['cost_waits' => 0, 'cost_journal_id' => null]);
            DB::table('pay_runs')->where('id', $runId)->update(['status' => 'WAITING', 'approved_by' => null, 'approved_at' => null, 'note' => mb_substr('Opened again: ' . trim((string) $reason), 0, 255), 'updated_at' => now()]);
            DB::table('pay_slips')->where('fk_id_run', $runId)->where('status', 'APPROVED')->update(['status' => 'WAITING', 'updated_at' => now()]);
            Audit::log('pay_runs', $runId, 'UNLOCK', ['month' => $ym], $reason, (int) $r->fk_id_ent);
            try { TaskEngine::close('PAY_TO_PAY', [$ym], 'Opened again'); } catch (\Throwable $e) {}
            self::refresh((int) $r->fk_id_ent);
            return ['message' => "$ym is open again and worked out from the inputs of now. Approve it again when it is right."];
        });
    }

    /** Owner forgives the minus a person still owes (from the old sheet or a month here): the newest slip's carried minus goes to 0, with the reason. */
    public static function waive(int $slipId, ?string $reason, ?object $u): array
    {
        Perm::need($u, 'money.payrollApprove');
        if (mb_strlen(trim((string) $reason)) < 3) throw new \InvalidArgumentException('Write why the minus is forgiven.');
        $s = DB::table('pay_slips')->where('id', $slipId)->where('fk_id_ent', Context::ent())->first() ?? throw new \InvalidArgumentException('Pay slip not found.');
        if (DB::table('pay_slips')->where('fk_id_ent', $s->fk_id_ent)->where('fk_id_account', $s->fk_id_account)->where('period_month', '>', $s->period_month)->whereNotIn('status', ['REPLACED', 'DRAFT'])->exists()) throw new \InvalidArgumentException('Forgive it on the newest month of the person.');
        if ((float) $s->carry_out <= 0) throw new \InvalidArgumentException('Nothing is carried on this slip.');
        DB::table('pay_slip_lines')->where('fk_id_slip', $slipId)->where('item_code', 'CARRY_OUT')->update(['src_amount' => 0]);
        DB::table('pay_slips')->where('id', $slipId)->update(['carry_out' => 0, 'reason' => mb_substr('Minus ' . number_format((float) $s->carry_out, 2) . ' forgiven: ' . trim((string) $reason), 0, 255), 'updated_at' => now()]);
        Audit::log('pay_slips', $slipId, 'UPDATE', ['carry_out' => ['from' => (float) $s->carry_out, 'to' => 0]], $reason, (int) $s->fk_id_ent);
        self::refresh((int) $s->fk_id_ent);
        return ['message' => 'Forgiven – no longer taken from the next months.'];
    }

    /** Hold or dispute one slip (with a reason), or release it. */
    public static function mark(int $slipId, string $status, ?string $reason, ?object $u): array
    {
        Perm::need($u, 'money.payrollApprove');
        if (! in_array($status, ['HELD', 'DISPUTED', 'WAITING', 'APPROVED'], true)) throw new \InvalidArgumentException('Choose hold, dispute or release.');
        if (in_array($status, ['HELD', 'DISPUTED'], true) && mb_strlen(trim((string) $reason)) < 3) throw new \InvalidArgumentException('Write the reason.');
        return DB::transaction(function () use ($slipId, $status, $reason) {
        $s = DB::table('pay_slips')->where('id', $slipId)->where('fk_id_ent', Context::ent())->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Pay slip not found.');
        if (in_array($s->status, ['REPLACED', 'PAID'], true)) throw new \InvalidArgumentException('This pay slip is ' . strtolower($s->status) . '.');
        $run = DB::table('pay_runs')->where('id', $s->fk_id_run)->first(); $to = in_array($status, ['WAITING', 'APPROVED'], true) ? ($run->status === 'APPROVED' ? 'APPROVED' : 'WAITING') : $status;
        DB::table('pay_slips')->where('id', $slipId)->update(['status' => $to, 'reason' => in_array($to, ['HELD', 'DISPUTED'], true) ? mb_substr(trim((string) $reason), 0, 255) : null, 'updated_at' => now()]);
        $key = 'PAY:' . $s->fk_id_account . ':' . substr((string) $s->period_month, 0, 7);
        if (in_array($to, ['HELD', 'DISPUTED'], true)) DB::table('fin_cash_commitments')->where('dedupe_key', $key)->where('status', 'COMMITTED')->update(['status' => 'PLANNED', 'updated_at' => now()]);
        elseif ($to === 'APPROVED') {
            $have = DB::table('fin_cash_commitments')->where('dedupe_key', $key)->first();
            if ($have && in_array($have->status, ['PLANNED', 'CANCELLED'], true)) DB::table('fin_cash_commitments')->where('id', $have->id)->update(['status' => 'COMMITTED', 'source_table' => 'pay_slips', 'source_id' => $s->id, 'amount' => (float) $s->net_pay, 'amount_gbp' => (float) ($s->net_pay_gbp ?? $s->net_pay), 'updated_at' => now()]);
            elseif (! $have && (float) $s->net_pay > 0) DB::table('fin_cash_commitments')->insert(['fk_id_enterprise' => $s->fk_id_ent, 'dedupe_key' => $key, 'source_table' => 'pay_slips', 'source_id' => $s->id, 'what' => 'Team pay ' . date('M Y', strtotime((string) $s->period_month)), 'due_on' => date('Y-m-t', strtotime((string) $s->period_month)),
                'amount' => (float) $s->net_pay, 'amount_gbp' => (float) ($s->net_pay_gbp ?? $s->net_pay), 'fk_id_payee' => $s->fk_id_account, 'category_code' => 'SALARY_VA', 'fk_id_currency' => DB::table('cat_currency')->where('currency_code', $s->pay_currency)->value('id'), 'status' => 'COMMITTED', 'updated_at' => now()]);
            if ((int) $s->cost_waits === 1) self::postHeldCost($s);
        }
        Audit::log('pay_slips', $slipId, in_array($to, ['HELD', 'DISPUTED'], true) ? 'LOCK' : 'UNLOCK', ['status' => $to], $reason, (int) $s->fk_id_ent);
        return ['message' => ['HELD' => 'Held – not paid until released.', 'DISPUTED' => 'Marked as disputed.', 'APPROVED' => 'Released – ready to pay.', 'WAITING' => 'Back to waiting.'][$to] ?? 'Saved.'];
        });
    }

    /** A slip that was held when its month was approved had no cost in the books; released, its cost is booked now (once) – the same way as the month's journal. */
    private static function postHeldCost(object $s): void
    {
        $ent = (int) $s->fk_id_ent; $ym = substr((string) $s->period_month, 0, 7); $v = round((float) $s->net_pay_gbp, 2); $jid = null;
        $va = (float) DB::table('gl_lines as l')->join('gl_journals as j', 'j.id', '=', 'l.journal_id')->join('gl_accounts as a', 'a.id', '=', 'l.account_id')->where('j.fk_id_ent', $ent)->where('j.source_type', 'WATERFALL_VA')
            ->where('j.period', $ym)->whereNull('j.reversed_by_id')->whereNull('j.reverses_id')->where('a.code', '6100')->sum('l.debit');      // the month close of a shop may hold a part of it already
        $before = (float) DB::table('pay_slips')->where('fk_id_run', $s->fk_id_run)->where('id', '<>', $s->id)->where('cost_waits', 0)->whereIn('status', ['APPROVED', 'PARTLY_PAID', 'PAID'])->where('net_pay_gbp', '>', 0)->sum('net_pay_gbp');
        $v = round($v - min($v, max(0.0, $va - $before)), 2);
        if ($v > 0) $jid = Ledger::post($ent, Ledger::periodLocked($ent, $ym) ? Ledger::openDate($ent) : date('Y-m-t', strtotime((string) $s->period_month)), 'PAY_SLIP', (int) $s->id,
            [['account' => '6100', 'debit' => $v], ['account' => '2300', 'credit' => $v, 'ref_id' => (int) $s->fk_id_account, 'memo' => "Pay slip {$s->id}", 'amount_cur' => (float) $s->net_pay]], ['memo' => "Team pay $ym – held slip released"]);
        DB::table('pay_slips')->where('id', $s->id)->update(['cost_waits' => 0, 'cost_journal_id' => $jid]);
    }

    /** Paid status of approved slips from their payable (bank match closes the payable). */
    public static function syncPaid(int $ent): void
    {
        foreach (DB::table('pay_slips as s')->join('fin_cash_commitments as c', 'c.dedupe_key', '=', DB::raw("CONCAT('PAY:', s.fk_id_account, ':', DATE_FORMAT(s.period_month, '%Y-%m'))"))->where('s.fk_id_ent', $ent)->where('s.status', 'APPROVED')->where('c.status', 'PAID')->get(['s.id', 's.net_pay']) as $s)
            DB::table('pay_slips')->where('id', $s->id)->update(['status' => 'PAID', 'paid' => $s->net_pay, 'updated_at' => now()]);
        foreach (DB::table('pay_runs')->where('fk_id_ent', $ent)->where('status', 'APPROVED')->where('source', 'CALC')->get(['id', 'period_month']) as $r)
            if (! DB::table('pay_slips')->where('fk_id_run', $r->id)->where('status', 'APPROVED')->where('net_pay', '>', 0)->exists()) { try { TaskEngine::close('PAY_TO_PAY', [substr((string) $r->period_month, 0, 7)], 'Every slip paid'); } catch (\Throwable $e) {} }
    }

    /** The month at a glance: the newest run, each person's slip with its state and why. */
    public static function overview(string $ym, ?object $u): array
    {
        $ym = self::month($ym); $ent = (int) Context::ent(); $first = $ym . '-01'; self::syncPaid($ent);
        $run = DB::table('pay_runs')->where('fk_id_ent', $ent)->where('period_month', $first)->where('status', '<>', 'REPLACED')->orderByDesc('version_no')->first();
        $rows = $run ? DB::table('pay_slips as s')->join('t_account as a', 'a.id', '=', 's.fk_id_account')->where('s.fk_id_run', $run->id)->orderBy('a.first_name')
            ->get(['s.*', 'a.account_code', DB::raw("TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)) as person")])->map(fn ($s) => [
                'id' => (int) $s->id, 'person_id' => (int) $s->fk_id_account, 'name' => trim(($s->account_code ? $s->account_code . ' - ' : '') . $s->person), 'currency' => $s->pay_currency,
                'earnings' => (float) $s->earnings, 'deductions' => (float) $s->deductions, 'recoveries' => (float) $s->recoveries, 'carry_in' => (float) $s->carry_in, 'carry_out' => (float) $s->carry_out, 'net' => (float) $s->net_pay, 'net_gbp' => $s->net_pay_gbp !== null ? (float) $s->net_pay_gbp : null,
                'store_bears' => (float) $s->store_bears, 'status' => $s->status, 'reason' => $s->reason ?: self::why($s), 'warnings' => json_decode((string) $s->warnings, true) ?: [], 'source' => $s->source])->all() : [];
        if ($rows) {      // what the filters need: the shops, marketplaces and pay models of every slip, and whether the person came from the carry day
            $of = []; foreach (DB::table('pay_slip_lines as l')->join('t_branches as b', 'b.id', '=', 'l.fk_id_branch')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->whereIn('l.fk_id_slip', array_column($rows, 'id'))
                ->distinct()->get(['l.fk_id_slip', 'b.shop_no', 'b.shop_name', 'm.marketplace_short']) as $l) { $of[$l->fk_id_slip]['shops'][] = trim($l->shop_no . ' ' . $l->shop_name); if ($l->marketplace_short) $of[$l->fk_id_slip]['mps'][] = $l->marketplace_short; }
            $mod = []; foreach (self::jobs($ent, $ym) as $j) $mod[(int) $j->fk_id_account][] = self::model($j);
            foreach ($rows as &$r) { $r['shops'] = array_values(array_unique($of[$r['id']]['shops'] ?? [])); $r['marketplaces'] = array_values(array_unique($of[$r['id']]['mps'] ?? [])); $r['models'] = array_values(array_unique($mod[$r['person_id']] ?? [])); $r['carries'] = self::carries($r['person_id']); } unset($r);
        }
        $by = fn ($st) => count(array_filter($rows, fn ($r) => $r['status'] === $st));
        return ['month' => $ym, 'run' => $run ? ['id' => (int) $run->id, 'version' => (int) $run->version_no, 'status' => $run->status, 'source' => $run->source] : null, 'rows' => $rows,
            'tiles' => ['people' => count($rows), 'net_gbp' => round(array_sum(array_map(fn ($r) => (float) $r['net_gbp'], $rows)), 2), 'to_pay_gbp' => round(array_sum(array_map(fn ($r) => in_array($r['status'], ['APPROVED', 'PARTLY_PAID'], true) ? (float) $r['net_gbp'] : 0, $rows)), 2),
                'paid' => $by('PAID'), 'waiting' => $by('WAITING'), 'held' => $by('HELD'), 'disputed' => $by('DISPUTED'), 'minus_carried' => round(array_sum(array_map(fn ($r) => $r['carry_out'], $rows)), 2), 'store_bears' => round(array_sum(array_map(fn ($r) => $r['store_bears'], $rows)), 2)],
            'estimates' => $run ? self::estimated((int) $run->id) : 0, 'estimates_kept' => (int) DB::table('pay_estimates')->where('fk_id_ent', $ent)->where('period_month', $first)->count(), 'models' => self::opts('PAY_MODEL'), 'carry_from' => self::carryFrom(), 'base' => Fx::base($ent), 'can_run' => $u && Perm::has($u, 'money.payroll'), 'can_approve' => $u && Perm::has($u, 'money.payrollApprove')];
    }

    private static function why(object $s): ?string
    {
        return match ($s->status) {
            'WAITING' => 'Waits for the Owner to approve the month.', 'APPROVED' => (float) $s->net_pay > 0 ? 'Approved – Finance pays it; the bank line closes it.' : ((float) $s->carry_out > 0 ? 'Nothing to pay – the month is minus and is carried.' : 'Nothing to pay.'),
            'PAID' => 'Paid – the bank line matched.', default => null };
    }

    public static function detail(int $slipId): array
    {
        $s = DB::table('pay_slips')->where('id', $slipId)->where('fk_id_ent', Context::ent())->first() ?? throw new \InvalidArgumentException('Pay slip not found.');
        return ['slip' => $s, 'warnings' => json_decode((string) $s->warnings, true) ?: [], 'lines' => DB::table('pay_slip_lines')->where('fk_id_slip', $slipId)->orderBy('id')->get()->all()];
    }
}
