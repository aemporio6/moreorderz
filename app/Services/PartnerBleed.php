<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 23-12 23:00: "this month so much bleeding, so much profit, so many expenses" – by month, account, product, product group, kind and stock.
 *  - The PROFIT is always the account's own figure (pc_account_months), never typed again here. Expenses and bleeding stand beside it:
 *    COUNTED = inside that figure already (so it is not taken off twice) · ADD = an expense that comes off after it · NOTE = only shown, in no figure yet.
 *  - earned before = figure + what is inside it (expenses, bleeding); left = figure − what comes off after it.
 *  - A line of a whole period (from – to) counts only when the chosen months hold all of it; else it is named as left out.
 *  - Nothing here touches a partner's capital.
 */
class PartnerBleed
{
    public const LOSS = ['Refunds & returns' => 0, 'Lost or damaged stock' => 1, 'Thrown away or removed' => 1, 'Short received' => 1, 'Written off' => 1, 'Long storage' => 1, 'Taken back by the marketplace' => 0, 'Disputes & penalties' => 0, 'Money got back' => 0, 'Other loss' => 0];      // 1 = a loss of stock
    public const EXPENSE = ['Ads', 'Marketplace fees', 'Storage', 'Freight to the marketplace', 'Affiliates', 'Delivery', 'Other'];
    public const STATES = ['COUNTED' => 'Already inside the profit', 'NOTE' => 'Not in the profit yet – only shown'];
    public const BY = ['month' => 'month', 'account' => 'account', 'month_account' => 'month and account', 'product' => 'product', 'group' => 'product group', 'kind' => 'kind of loss or expense', 'stock' => 'stock lost'];
    private const NOA = '(no account)', NOP = '(no product)';

    private static function p($x): int { return (int) round(((float) $x) * 100); }
    private static function m($x, string $what = 'the month'): string { $x = substr(trim((string) $x), 0, 7); if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $x)) throw new \InvalidArgumentException("Choose $what."); return $x; }
    private static function live(string $t, int $ent) { return DB::table($t)->where('fk_id_ent', $ent)->whereNull('out_at')->orderBy('month')->orderBy('id')->get(); }
    private static function list($x): ?array { $x = is_array($x) ? $x : (trim((string) $x) === '' ? [] : explode('|', (string) $x)); return $x ? array_values(array_map('strval', $x)) : null; }

    public static function show(object $u, int $ent, array $f = []): array
    {
        PartnerCapital::canEdit($u);
        $from = ($f['from'] ?? '') ? self::m($f['from']) : ''; $to = ($f['to'] ?? '') ? self::m($f['to']) : ''; if ($from && $to && $from > $to) [$from, $to] = [$to, $from];
        $acc = self::list($f['accounts'] ?? null); $grp = self::list($f['groups'] ?? null); $by = isset(self::BY[$f['by'] ?? '']) ? $f['by'] : 'month'; $q = mb_strtolower(trim((string) ($f['q'] ?? '')));
        $in = fn (string $a, string $b) => (! $from || $a >= $from) && (! $to || $b <= $to); $inA = fn (?string $a) => ! $acc || in_array($a ?: self::NOA, $acc, true);
        $figs = DB::table('pc_account_months')->where('fk_id_ent', $ent)->orderBy('month')->get(); $items = self::live('pc_item_months', $ent); $losses = self::live('pc_losses', $ent); $pay = PartnerPay::lines($ent);
        $months = $figs->pluck('month')->merge($losses->pluck('month'))->merge($items->pluck('month'))->merge(array_column($pay, 'month'))->unique()->sort()->values();
        $accounts = $figs->pluck('account')->merge($losses->pluck('account'))->merge($items->pluck('account'))->merge(collect($pay)->flatMap(fn ($l) => $l['accounts']))->filter()->unique()->sort()->values()->push(self::NOA);
        $groups = $items->pluck('grp')->merge($losses->pluck('grp'))->filter()->unique()->sort()->values(); $out = 0;

        // one list of lines, each with its months, its account and what it does to the profit
        // a pay line that is inside the profit is a part of the account's written expenses of that month (e.g. "Team salary"), so it is not counted beside them
        $L = []; $has = []; foreach ($pay as $l) if ($l['of'] === 'COST' && $l['state'] === 'COUNTED') $has[($l['accounts'][0] ?? '') . '|' . $l['month']] = 1;
        foreach ($pay as $l) if (! ($l['of'] !== 'COST' && $l['state'] === 'COUNTED' && isset($has[($l['accounts'][0] ?? '') . '|' . $l['month']])) && ($inA($l['accounts'][0] ?? null) && $in($l['month'], $l['month']))) $L[] = ['side' => 'EXPENSE', 'kind' => $l['type'], 'month' => $l['month'], 'from' => $l['month'], 'account' => $l['accounts'][0] ?? null, 'grp' => null, 'product' => null, 'units' => null, 'amount' => $l['amount'], 'state' => $l['state'], 'what' => trim(($l['person'] ? $l['person'] . ' – ' : '') . $l['item']), 'id' => null, 'source' => null];
        foreach ($losses as $l) { if (! $inA($l->account)) continue; if (! $in($l->from_month, $l->month)) { if (! ($to && $l->from_month > $to) && ! ($from && $l->month < $from)) $out++; continue; }
            $L[] = ['side' => $l->side, 'kind' => $l->kind, 'month' => $l->month, 'from' => $l->from_month, 'account' => $l->account, 'grp' => $l->grp, 'product' => $l->product, 'units' => $l->units === null ? null : (int) $l->units, 'amount' => (int) $l->amount_p, 'state' => $l->state, 'what' => (string) $l->note, 'id' => (int) $l->id, 'source' => $l->source]; }
        $F = $figs->filter(fn ($x) => $inA($x->account) && $in($x->month, $x->month)); $I = [];
        foreach ($items as $x) { if (! $inA($x->account)) continue; if (! $in($x->from_month, $x->month)) { if (! ($to && $x->from_month > $to) && ! ($from && $x->month < $from)) $out++; continue; } $I[] = $x; }

        // the money by month / account / both
        $blank = ['figure' => 0, 'exp_in' => 0, 'loss_in' => 0, 'back' => 0, 'after' => 0, 'note' => 0];
        $late = fn ($a, $b) => [str_contains((string) $a, ' – ') ? 1 : 0, (string) $a] <=> [str_contains((string) $b, ' – ') ? 1 : 0, (string) $b];      // a line of many months stands after the months
        $sumUp = function (callable $kF, callable $kL) use ($F, $L, $blank, $late) {
            $r = []; foreach ($F as $x) { $k = $kF($x->month, $x->account); $r[$k] ??= $blank; $r[$k]['figure'] += (int) $x->profit_p; }
            foreach ($L as $l) { $k = $kL($l); $r[$k] ??= $blank; $c = $l['state'] === 'COUNTED' ? ($l['side'] === 'LOSS' ? 'loss_in' : 'exp_in') : ($l['state'] === 'ADD' ? 'after' : 'note'); $r[$k][$c] += $l['amount']; if ($c === 'loss_in' && $l['amount'] < 0) $r[$k]['back'] -= $l['amount']; }
            foreach ($r as $k => $x) $r[$k] += ['key' => (string) $k, 'before' => $x['figure'] + $x['exp_in'] + $x['loss_in'], 'left' => $x['figure'] - $x['after']];
            uksort($r, $late); return array_values($r);
        };
        $span = fn ($l) => $l['from'] === $l['month'] ? $l['month'] : $l['from'] . ' – ' . $l['month'];
        $total = $sumUp(fn () => 'all', fn () => 'all')[0] ?? $blank + ['key' => 'all', 'before' => 0, 'left' => 0];
        $rows = match ($by) {
            'account' => $sumUp(fn ($m, $a) => $a, fn ($l) => $l['account'] ?: self::NOA),
            'month_account' => $sumUp(fn ($m, $a) => $m . ' · ' . $a, fn ($l) => $span($l) . ' · ' . ($l['account'] ?: self::NOA)),
            default => $sumUp(fn ($m) => $m, $span),
        };

        // the products: what each one earned, and what of the accounts' profit no report splits by product
        $hit = fn ($g, $p) => (! $grp || in_array((string) $g, $grp, true)) && ($q === '' || str_contains(mb_strtolower($g . ' ' . $p), $q)); $P = [];
        foreach ($I as $x) { if (! $hit($x->grp, $x->product)) continue; $k = $by === 'group' ? ($x->grp ?: self::NOP) : $x->account . '|' . $x->product;
            $P[$k] ??= ['key' => $k, 'product' => $by === 'group' ? ($x->grp ?: self::NOP) : $x->product, 'group' => $x->grp, 'accounts' => [], 'units' => 0, 'sales' => 0, 'fees' => 0, 'goods' => 0, 'ads' => 0, 'post' => 0, 'lost' => 0, 'profit' => 0, 'ids' => [], 'note' => $x->note];
            $P[$k]['accounts'][$x->account] = 1; $P[$k]['units'] += (int) $x->units; $P[$k]['ids'][] = (int) $x->id; foreach (['sales', 'fees', 'goods', 'ads', 'post', 'lost', 'profit'] as $c) $P[$k][$c] += (int) $x->{$c . '_p'}; }
        $P = array_values(array_map(fn ($x) => ['accounts' => array_keys($x['accounts'])] + $x, $P)); usort($P, fn ($a, $b) => [$a['profit'], $a['key']] <=> [$b['profit'], $b['key']]);
        $pt = ['units' => 0, 'sales' => 0, 'fees' => 0, 'goods' => 0, 'ads' => 0, 'post' => 0, 'lost' => 0, 'profit' => 0]; foreach ($P as $x) foreach ($pt as $c => $_) $pt[$c] += $x[$c];
        $pt['losing'] = array_sum(array_map(fn ($x) => min(0, $x['profit']), $P)); $pt['losing_n'] = count(array_filter($P, fn ($x) => $x['profit'] < 0));

        // every kind of loss and expense, month by month; and the stock that was lost
        $kinds = []; $stock = []; $cols = [];
        foreach ($L as $l) {
            if (! $hit($l['grp'], $l['product'] ?? '') && ($grp || $q !== '')) continue; $c = $span($l); $cols[$c] = 1; $k = $l['side'] . '|' . $l['kind'] . '|' . $l['state'];
            $kinds[$k] ??= ['side' => $l['side'], 'kind' => $l['kind'], 'state' => $l['state'], 'months' => [], 'total' => 0]; $kinds[$k]['months'][$c] = ($kinds[$k]['months'][$c] ?? 0) + $l['amount']; $kinds[$k]['total'] += $l['amount'];
            if ($l['side'] === 'LOSS' && (self::LOSS[$l['kind']] ?? 0)) { $k = ($l['product'] ?: self::NOP) . '|' . $l['kind'] . '|' . $l['account'] . '|' . $l['state']; $stock[$k] ??= ['product' => $l['product'] ?: self::NOP, 'group' => $l['grp'], 'kind' => $l['kind'], 'account' => $l['account'], 'state' => $l['state'], 'units' => 0, 'amount' => 0, 'novalue' => 0]; $stock[$k]['units'] += (int) $l['units']; $stock[$k]['amount'] += $l['amount']; if ($l['units'] && ! $l['amount']) $stock[$k]['novalue'] += $l['units']; }
        }
        uksort($cols, $late); $kinds = array_values($kinds); usort($kinds, fn ($a, $b) => [$a['side'] === 'LOSS' ? 0 : 1, -abs($a['total'])] <=> [$b['side'] === 'LOSS' ? 0 : 1, -abs($b['total'])]); $stock = array_values($stock); usort($stock, fn ($a, $b) => [-$a['amount'], -$a['units'], $a['product']] <=> [-$b['amount'], -$b['units'], $b['product']]);
        $goods = (int) DB::table('pc_holdings')->where('fk_id_ent', $ent)->where('kind', 'GOODS')->whereNull('reverses_id')->whereNotIn('id', DB::table('pc_holdings')->where('fk_id_ent', $ent)->whereNotNull('reverses_id')->pluck('reverses_id')->all() ?: [0])->where('as_of', PartnerHoldings::dates($ent)[0] ?? '1970-01-01')->sum('amount_p');
        return ['by' => $by, 'rows' => $rows, 'months' => $by === 'month' ? $rows : $sumUp(fn ($m) => $m, $span), 'total' => $total, 'products' => $P, 'product_total' => $pt, 'not_split' => $grp || $q !== '' || ! $I ? null : $total['left'] - $pt['profit'],
            'kinds' => $kinds, 'cols' => array_keys($cols), 'stock' => $stock, 'goods' => $goods, 'left_out' => $out, 'all_months' => $months, 'accounts' => $accounts, 'groups' => $groups, 'closed' => PartnerPeriods::closed($ent),
            'loss_kinds' => array_keys(self::LOSS), 'expense_kinds' => self::EXPENSE, 'states' => self::STATES, 'bys' => self::BY, 'lines' => array_values(array_map(fn ($l) => $l, array_filter($L, fn ($l) => $l['id'] && $hit($l['grp'], $l['product'] ?? ''))))];
    }

    private static function lossRow(int $ent, array $d): array
    {
        $side = ($d['side'] ?? 'LOSS') === 'EXPENSE' ? 'EXPENSE' : 'LOSS'; $kind = mb_substr(trim((string) ($d['kind'] ?? '')), 0, 60); if ($kind === '') throw new \InvalidArgumentException('What kind is it?');
        $m = self::m($d['month'] ?? null); $a = self::m($d['from'] ?? $m ?: $m); if ($a > $m) [$a, $m] = [$m, $a]; PartnerPeriods::guard($ent, $a);
        $units = is_numeric($d['units'] ?? null) ? (int) $d['units'] : null; $amt = self::p($d['amount'] ?? 0); if (! $amt && ! $units) throw new \InvalidArgumentException('Type the amount or the units.');
        return ['fk_id_ent' => $ent, 'account' => mb_substr(trim((string) ($d['account'] ?? '')), 0, 80) ?: null, 'from_month' => $a, 'month' => $m, 'side' => $side, 'kind' => $kind, 'grp' => mb_substr(trim((string) ($d['group'] ?? '')), 0, 80) ?: null, 'product' => mb_substr(trim((string) ($d['product'] ?? '')), 0, 160) ?: null,
            'units' => $units, 'amount_p' => $amt, 'state' => isset(self::STATES[$d['state'] ?? '']) ? $d['state'] : 'NOTE', 'source' => isset(PartnerCapital::SOURCES[$d['source'] ?? '']) ? $d['source'] : 'MANUAL', 'ref' => mb_substr((string) ($d['ref'] ?? ''), 0, 120) ?: null, 'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null];
    }

    private static function itemRow(int $ent, array $d): array
    {
        $acc = mb_substr(trim((string) ($d['account'] ?? '')), 0, 80); $pr = mb_substr(trim((string) ($d['product'] ?? '')), 0, 160); if ($acc === '') throw new \InvalidArgumentException('Which account?'); if ($pr === '') throw new \InvalidArgumentException('Which product?');
        $m = self::m($d['month'] ?? null); $a = self::m($d['from'] ?? $m ?: $m); if ($a > $m) [$a, $m] = [$m, $a]; PartnerPeriods::guard($ent, $a);
        $r = ['fk_id_ent' => $ent, 'account' => $acc, 'from_month' => $a, 'month' => $m, 'grp' => mb_substr(trim((string) ($d['group'] ?? '')), 0, 80) ?: null, 'product' => $pr, 'units' => (int) ($d['units'] ?? 0)]; foreach (['sales', 'fees', 'goods', 'ads', 'post', 'lost'] as $c) $r[$c . '_p'] = self::p($d[$c] ?? 0);
        return $r + ['profit_p' => $r['sales_p'] - $r['fees_p'] - $r['goods_p'] - $r['ads_p'] - $r['post_p'] - $r['lost_p'], 'source' => isset(PartnerCapital::SOURCES[$d['source'] ?? '']) ? $d['source'] : 'MANUAL', 'ref' => mb_substr((string) ($d['ref'] ?? ''), 0, 120) ?: null, 'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null];
    }

    /** One or many lines at once. A line with a ref replaces the live line of that ref, so the same report brought twice changes nothing. */
    public static function save(object $u, int $ent, string $what, array $rows): array
    {
        PartnerCapital::canEdit($u); $t = $what === 'item' ? 'pc_item_months' : 'pc_losses'; $new = array_map(fn ($d) => $what === 'item' ? self::itemRow($ent, (array) $d) : self::lossRow($ent, (array) $d), array_values($rows)); if (! $new) throw new \InvalidArgumentException('Nothing to save.');
        return DB::transaction(function () use ($u, $ent, $t, $new) {
            $n = 0; $same = 0; $id = 0;
            foreach ($new as $r) {
                if ($r['ref'] && ($old = DB::table($t)->where('fk_id_ent', $ent)->where('ref', $r['ref'])->whereNull('out_at')->first())) {
                    if (! array_filter($r, fn ($v, $k) => (string) $v !== (string) $old->$k, ARRAY_FILTER_USE_BOTH)) { $same++; $id = (int) $old->id; continue; }
                    DB::table($t)->where('id', $old->id)->update(['out_at' => now(), 'out_why' => 'A newer figure of the same line', 'updated_at' => now()]);
                }
                $id = (int) DB::table($t)->insertGetId($r + ['created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]); $n++;
            }
            Audit::log($t, $id, 'INSERT', ['lines' => $n, 'same' => $same]);
            return ['id' => $id, 'message' => count($new) === 1 ? 'Saved.' : "$n line(s) saved" . ($same ? ", $same were there already" : '') . '.'];
        });
    }

    public static function takeOut(object $u, int $ent, string $what, array $ids, string $why): array
    {
        PartnerCapital::canEdit($u); if (mb_strlen(trim($why)) < 2) throw new \InvalidArgumentException('Say why.'); $t = $what === 'item' ? 'pc_item_months' : 'pc_losses'; $n = 0;
        foreach (DB::table($t)->where('fk_id_ent', $ent)->whereNull('out_at')->whereIn('id', array_map('intval', $ids) ?: [0])->get() as $x) { PartnerPeriods::guard($ent, $x->from_month); DB::table($t)->where('id', $x->id)->update(['out_at' => now(), 'out_why' => mb_substr($why, 0, 255), 'updated_at' => now()]); Audit::log($t, (int) $x->id, 'UPDATE', ['taken_out' => $why]); $n++; }
        if (! $n) throw new \InvalidArgumentException('Line not found.'); return ['message' => "$n line(s) taken out."];
    }

    /** From the tool's own books: each product of each shop, month by month (the same figures as "Profit by SKU"), and the stock taken out by an adjustment. Lines typed or brought from a report stay. */
    public static function pull(object $u, int $ent, string $from, string $to): array
    {
        PartnerCapital::canEdit($u); $from = self::m($from, 'the first month'); $to = self::m($to, 'the last month'); if ($from > $to) [$from, $to] = [$to, $from]; $shut = PartnerPeriods::closed($ent); $items = $loss = [];
        for ($m = $from, $i = 0; $m <= $to && $i < 36; $m = date('Y-m', strtotime($m . '-01 +1 month')), $i++) {
            if ($shut && $m <= $shut) continue; $a = $m . '-01'; $b = date('Y-m-t', strtotime($a));
            foreach (DB::table('t_sales')->where('fk_id_ent', $ent)->where('sale_source', 'active')->where('status', 'Confirmed')->whereBetween('d_order', [$a, $b])->distinct()->pluck('fk_id_branch') as $shop) {
                $s = DB::table('t_branches')->where('id', $shop)->first(['shop_no', 'shop_name']); if (! $s) continue; $name = mb_substr(trim($s->shop_no . ' ' . $s->shop_name), 0, 80);
                foreach (ProfitService::view($ent, 'product', $a, $b, (int) $shop)['rows'] as $r) if (str_starts_with((string) $r['key'], 'P') && ($r['units'] || $r['sales'] || $r['mp_costs']))
                    $items[] = ['account' => $name, 'month' => $m, 'product' => $r['name'], 'units' => $r['units'], 'sales' => $r['sales'], 'fees' => $r['mp_costs'], 'goods' => $r['cost'], 'source' => 'CALC', 'ref' => "tool:$shop:{$r['key']}:$m", 'note' => 'Profit by SKU'];
            }
            foreach (DB::table('t_stock_movements as s')->leftJoin('t_product_vendors as p', 'p.id', '=', 's.fk_id_product')->where('s.fk_id_ent', $ent)->where('s.source_type', 'ADJUST')->where('s.qty_change', '<', 0)->whereBetween('s.created_at', [$a, $b . ' 23:59:59'])->groupBy('s.fk_id_product', 'p.SKU_VENDOR', 'p.product_name_vendor')
                ->selectRaw('s.fk_id_product id, p.SKU_VENDOR sku, p.product_name_vendor name, -SUM(s.qty_change) q, -SUM(s.qty_change * COALESCE(s.unit_cost_gbp, 0)) v')->get() as $x)
                $loss[] = ['side' => 'LOSS', 'kind' => 'Written off', 'month' => $m, 'product' => trim($x->sku . ' · ' . $x->name, ' ·'), 'units' => (int) $x->q, 'amount' => (float) $x->v, 'state' => 'NOTE', 'source' => 'CALC', 'ref' => "tool:stock:$x->id:$m", 'note' => 'Stock adjustments'];
        }
        if (! $items && ! $loss) return ['message' => 'No confirmed sale and no stock adjustment in these months in the tool yet.'];
        if ($items) self::save($u, $ent, 'item', $items); if ($loss) self::save($u, $ent, 'loss', $loss); return ['message' => count($items) . ' product month(s) and ' . count($loss) . ' stock loss(es) brought from the tool.'];
    }
}
