<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 5.2 (owner 04-12-2026): forecasts – reads only.
 *   Demand per product: every product sold in the last 90 days (or with stock and an order-board line) worked out by the order board's own
 *     rules WITHOUT saving (Icc::run(…, save: false)): sales per month × season, trend, stock + what is ordered / in production / on the way,
 *     the whole cycle (order → production → freight → clearance) → the day it runs out, the day to order by and how much; the demand of the
 *     next 13 weeks.
 *   Cash for 13 weeks: the cash forecast (bank now + money due in − money due out, week by week) AND the same with the POs the demand says
 *     to place inside the 13 weeks (deposit on the order day, balance after production, freight + duty on arrival) – the lowest point and the
 *     week money runs short, both ways.
 * On Today (cash short → money roles; products to order soon → buying roles), in the decisions (ORDER_NOW for products the order board has
 * not run on yet; CAPITAL_CALL reads the 13 weeks with the planned orders), in Ask and on the Forecasts page.
 */
class Forecasts
{
    public const WEEKS = 13;
    public const BUY_ROLES = ['OWNER', 'MANAGER', 'PARTNER', 'SOURCING'];
    public const MONEY_ROLES = ['OWNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT', 'PARTNER'];

    /** Products to forecast: sold in the last 90 days, or worked out by the order board before. */
    private static function products(int $ent): array
    {
        $sold = DB::table('t_sales')->where('fk_id_ent', $ent)->whereNotNull('fk_product_id')->where('d_order', '>=', date('Y-m-d', strtotime('-90 days')))->distinct()->pluck('fk_product_id')->map(fn ($x) => (int) $x)->all();
        $icc = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->whereNotNull('icc_run_at')->pluck('id')->map(fn ($x) => (int) $x)->all();
        $ids = array_values(array_unique(array_merge($sold, $icc)));
        return DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->whereIn('id', $ids ?: [0])->limit(400)->pluck('id')->map(fn ($x) => (int) $x)->all();
    }

    /** Demand per product (kept 15 minutes – the order board itself runs every night). */
    public static function demand(int $ent, bool $fresh = false): array
    {
        $key = "mo_fc_demand_$ent";
        if ($fresh) Cache::forget($key);
        return Cache::remember($key, 900, function () use ($ent) {
            $rows = []; $wk = self::WEEKS * 7; $today = date('Y-m-d'); $skipped = 0;
            foreach (self::products($ent) as $pid) {
                try { $x = Icc::run($pid, [], false); } catch (\Throwable $e) { report($e); $skipped++; continue; }
                [$in, $r] = [$x['inputs'], $x['result']]; if ((float) $r['daily'] <= 0) continue;
                $fc = $in['forecast'] ?? null;
                $rows[] = ['id' => $pid, 'sku' => $in['sku'], 'name' => $in['name'], 'monthly' => (int) $in['monthly'], 'daily' => (float) $r['daily'], 'season' => (float) ($in['season'] ?? 1), 'growth' => (float) ($in['growth'] ?? 0),
                    'basis' => is_array($fc) ? ($fc['basis'] ?? null) : null, 'demand_13w' => (int) ceil((float) $r['daily'] * $wk * (1 + (float) ($in['growth'] ?? 0) / 100 * 1.5)),
                    'available' => (int) $r['avail'], 'coming' => (int) $r['ordered'] + (int) $r['production'] + (int) $r['transit'], 'cover_days' => $r['cover_days'], 'stock_out' => $r['stock_out'],
                    'order_by' => $r['order_by'], 'order_qty' => (int) $r['order_qty'], 'status' => $r['status'], 'cycle_days' => (int) $r['cycle_days'], 'goods' => (float) $r['goods'], 'lost_profit' => (float) $r['lost_profit'],
                    'late_days' => (int) $r['late_days'], 'mode' => $r['best_mode'], 'cash' => $r['cash'], 'assumed' => $r['assumed'], 'board' => DB::table('t_product_vendors')->where('id', $pid)->whereNotNull('icc_run_at')->exists()];
            }
            usort($rows, fn ($a, $b) => [$a['order_by'] ?? '9999', -$a['lost_profit']] <=> [$b['order_by'] ?? '9999', -$b['lost_profit']]);
            $soon = date('Y-m-d', strtotime('+' . self::WEEKS . ' weeks'));
            return ['rows' => $rows, 'today' => $today, 'skipped' => $skipped, 'base' => Fx::base($ent),
                'counts' => ['late' => count(array_filter($rows, fn ($r) => $r['status'] === 'RED')), 'week' => count(array_filter($rows, fn ($r) => $r['status'] === 'YELLOW')),
                    'in_13w' => count(array_filter($rows, fn ($r) => $r['order_by'] && $r['order_by'] <= $soon)), 'all' => count($rows)]];
        });
    }

    /** The orders the demand says to place inside the 13 weeks, as cash out on their own days (an order already late is placed today). */
    public static function plannedCash(array $demand): array
    {
        $today = date('Y-m-d'); $end = date('Y-m-d', strtotime('+' . self::WEEKS . ' weeks')); $out = [];
        foreach ($demand['rows'] as $r) {
            if (! $r['order_by'] || $r['order_by'] > $end || $r['order_qty'] <= 0) continue;
            $shift = max(0, (int) round((strtotime($r['order_by']) - strtotime($today)) / 86400));
            foreach ($r['cash'] as $c) if ((float) $c['amount'] > 0) $out[] = ['date' => date('Y-m-d', strtotime($c['when'] . " +$shift days")), 'amount' => (float) $c['amount'], 'what' => 'Planned order ' . $r['order_qty'] . ' × ' . $r['sku'] . ' – ' . mb_strtolower($c['what']), 'product' => $r['id']];
        }
        return $out;
    }

    /** Cash for 13 weeks: as it stands, and with the planned orders. */
    public static function cash(int $ent, ?array $demand = null): array
    {
        $f = CashForecast::build($ent, self::WEEKS); $demand ??= self::demand($ent); $planned = self::plannedCash($demand);
        $mon = date('Y-m-d', strtotime('monday this week')); $slot = fn (string $d) => $d < date('Y-m-d') ? 0 : min(self::WEEKS, max(0, (int) floor((strtotime($d) - strtotime($mon)) / 604800)));
        $per = array_fill(0, self::WEEKS + 1, 0.0); foreach ($planned as $p) $per[$slot($p['date'])] += $p['amount'];
        $run = 0.0; $limit = (float) ($f['alert_limit'] ?? 0);
        foreach ($f['rows'] as $i => &$row) { $run += $per[$i] ?? 0; $row['planned'] = round($per[$i] ?? 0, 2); $row['with_orders'] = round($row['balance'] - $run, 2); } unset($row);
        $in13 = collect($f['rows'])->filter(fn ($r) => $r['week'] < self::WEEKS);      // the last row is "Later" – outside the 13 weeks
        $low = fn (string $col) => $in13->sortBy($col)->first();
        $under = fn (string $col, float $lvl) => $in13->first(fn ($r) => $r[$col] < $lvl);
        $a = $low('balance'); $b = $low('with_orders');
        $pick = fn ($r, string $col) => $r ? ['label' => $r['label'], 'balance' => $r[$col]] : null;
        $noBank = ! DB::table('fin_bank_accounts')->where('company_id', $ent)->exists();      // 8.1a: the starting cash is unknown – the weeks show only what moves, never an alarm
        return $f + ['no_bank' => $noBank, 'weeks' => self::WEEKS, 'planned' => $planned, 'planned_total' => round(array_sum(array_column($planned, 'amount')), 2), 'limit' => $limit,
            'lowest' => ['balance' => $a['balance'] ?? (float) $f['bank_now'], 'label' => $a['label'] ?? null], 'lowest_with_orders' => ['balance' => $b['with_orders'] ?? (float) $f['bank_now'], 'label' => $b['label'] ?? null],
            'short' => $pick($under('balance', 0.0), 'balance'), 'short_with_orders' => $pick($under('with_orders', 0.0), 'with_orders'),      // money runs out (below 0)
            'below_limit' => $limit > 0 ? $pick($under('with_orders', $limit), 'with_orders') : null];      // below the level the company keeps (Finance settings)
    }

    public static function page(object $u, int $ent, bool $fresh = false): array
    {
        $d = self::demand($ent, $fresh); $money = Mask::money($u) || Perm::has($u, 'money.forecast');
        $rows = array_map(fn ($r) => $money ? $r : array_diff_key($r, ['goods' => 1, 'lost_profit' => 1, 'cash' => 1]), $d['rows']);
        return ['demand' => ['rows' => $rows] + $d, 'cash' => $money ? self::cash($ent, $d) : null, 'money' => $money];
    }

    /** Today: cash short within 13 weeks (money roles), products to order within 14 days (buying roles). */
    public static function todayLines(object $u, int $ent): array
    {
        $role = (string) ($u->role_code ?? ''); $out = [];
        if (! in_array($role, array_merge(self::BUY_ROLES, self::MONEY_ROLES), true)) return [];
        $d = self::demand($ent);
        if (in_array($role, self::BUY_ROLES, true)) {
            $soon = array_values(array_filter($d['rows'], fn ($r) => $r['order_by'] && $r['order_by'] <= date('Y-m-d', strtotime('+14 days')) && ! $r['board']));      // the ones on the order board come as its own tasks
            if ($soon) $out[] = Today::line('forecast', 'decide', count($soon) . ' product' . (count($soon) === 1 ? '' : 's') . ' to order in the next 14 days (forecast)', implode(' · ', array_map(fn ($r) => $r['order_qty'] . ' × ' . $r['sku'] . ($r['order_by'] < date('Y-m-d') ? ' now (was due ' . $r['order_by'] . ')' : ' by ' . $r['order_by']), array_slice($soon, 0, 3))),
                '#/forecasts?tab=demand', 'See the demand', $soon[0]['order_by'], 58, ['n' => count($soon)]);
        }
        if (in_array($role, self::MONEY_ROLES, true) && (Mask::money($u) || Perm::has($u, 'money.forecast'))) {
            $c = self::cash($ent, $d); $s = $c['no_bank'] ? null : ($c['short'] ?? $c['short_with_orders']); $lim = $c['no_bank'] ? null : $c['below_limit'];      // 8.1a: no company bank account → no "runs out" alarm
            if ($s) $out[] = Today::line('forecast', 'check', 'Cash runs out – ' . (string) $s['label'] . ': ' . number_format((float) $s['balance'], 2) . ' ' . $c['base'],
                ($c['short'] ? 'With the money already due.' : 'Only with the orders the demand says to place (' . number_format((float) $c['planned_total'], 2) . ').') . ' Lowest in 13 weeks ' . number_format((float) $c['lowest_with_orders']['balance'], 2) . ' (' . (string) $c['lowest_with_orders']['label'] . ').',
                '#/forecasts', 'See the 13 weeks', null, 72);
            elseif ($lim) $out[] = Today::line('forecast', 'check', 'Cash goes below the level you keep (' . number_format((float) $c['limit'], 2) . ') – ' . (string) $lim['label'] . ': ' . number_format((float) $lim['balance'], 2) . ' ' . $c['base'],
                'With the money due and the orders the demand says to place. Lowest in 13 weeks ' . number_format((float) $c['lowest_with_orders']['balance'], 2) . '.', '#/forecasts', 'See the 13 weeks', null, 60);
        }
        return $out;
    }
}
