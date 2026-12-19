<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 3.3 (owner 04-12-2026): alarms – what must not slip through, each in the Today of the person who fixes it, with its reason and Fix.
 * New detectors (read-only; run every night and on "Look now"):
 *   NEG_MARGIN  a sale line that lost money (profit below 0, product and cost known)
 *   PRICE_JUMP  a selling price changed by more than ALARM_PRICE_PCT % in one step (a typing error costs every sale)
 *   DUP_ORDER   the same order + SKU in two shops of one marketplace (a file loaded into the wrong shop, or twice)
 *   DUP_PAYMENT two payments to one supplier of the same amount within ALARM_DUP_DAYS days (paid twice?)
 * Already watched elsewhere and only shown here (never a second alarm): a payout that does not match its bank deposit (task FIN_PAYOUT_DIFF),
 * a supplier bank change (held for approval, SUP_BANK – with the phone check), negative stock (Control room), a dropship line with a
 * negative margin (task SAL_DS_MARG).
 * Each alarm is kept once (code + what); it clears by itself when the problem is gone; "Not a problem" closes it for good.
 */
class Alarms
{
    /** code → [title, who fixes it, fix link] */
    public const CODES = [
        'NEG_MARGIN' => ['Sales that lost money', ['OWNER', 'MANAGER'], '#/alarms?code=NEG_MARGIN'],
        'PRICE_JUMP' => ['Big price changes', ['OWNER', 'MANAGER'], '#/alarms?code=PRICE_JUMP'],
        'BUY_PRICE_JUMP' => ['Bought much dearer than before', ['OWNER', 'MANAGER'], '#/alarms?code=BUY_PRICE_JUMP'],      // owner 19-12: a product bought for 5, later shown bought for 15 – the profit looks fine, the money is lost
        'SHOP_PROFIT_DROP' => ['A shop earned much less than before', ['OWNER', 'MANAGER', 'FINANCE'], '#/alarms?code=SHOP_PROFIT_DROP'],      // Audit Desk "Trends": profit of a shop fell by 30 % or turned to a loss
        'SUSPICIOUS_MAIL' => ['Suspicious email', ['OWNER', 'MANAGER', 'FINANCE'], '#/alarms?code=SUSPICIOUS_MAIL'],      // owner 19-12: a sender check failed or a look-alike sender
        'DUP_ORDER' => ['The same order in two shops', ['OWNER', 'MANAGER', 'FINANCE'], '#/alarms?code=DUP_ORDER'],
        'DUP_PAYMENT' => ['Paid twice?', ['OWNER', 'FINANCE', 'ACCOUNTANT'], '#/alarms?code=DUP_PAYMENT'],
    ];
    private const PRICE_KEYS = ['sale_price', 'list_price', 'price', 'listing_price', 'sale_rate', 'selling_price'];

    private static function back(int $ent): string { return date('Y-m-d', strtotime('-' . ((int) (Choices::get('ALARM_LOOKBACK', $ent) ?: 30)) . ' days')); }

    /** Look again (read-only on the records; only the alarm list is written). */
    public static function scan(int $ent): array
    {
        $found = [];
        foreach (array_keys(self::CODES) as $code) {
            try { $items = self::{'find' . str_replace('_', '', ucwords(strtolower($code), '_'))}($ent); } catch (\Throwable $e) { report($e); continue; }
            $keys = [];
            foreach ($items as $it) {
                $keys[] = $it['key']; $w = ['fk_id_ent' => $ent, 'code' => $code, 'ref_key' => mb_substr($it['key'], 0, 190)];
                $was = DB::table('sys_alarms')->where($w)->first();
                $row = ['title' => mb_substr($it['title'], 0, 255), 'detail' => mb_substr((string) ($it['detail'] ?? ''), 0, 255), 'amount' => $it['amount'] ?? null, 'link' => $it['link'] ?? null, 'last_seen' => now()];
                if (! $was) DB::table('sys_alarms')->insert($w + $row + ['status' => 'OPEN', 'first_seen' => now()]);
                elseif ($was->status !== 'DISMISSED') DB::table('sys_alarms')->where('id', $was->id)->update($row + ['status' => 'OPEN', 'closed_at' => null]);      // "Not a problem" stays closed for good
            }
            $q = DB::table('sys_alarms')->where('fk_id_ent', $ent)->where('code', $code)->where('status', 'OPEN'); if ($keys) $q->whereNotIn('ref_key', $keys);
            $q->update(['status' => 'CLEARED', 'closed_at' => now()]);      // the problem is gone
            $found[$code] = count($items);
        }
        \Illuminate\Support\Facades\Cache::forever('alarms_last_' . $ent, now()->toDateTimeString());
        return $found;
    }

    private static function findNegMargin(int $ent): array
    {
        return DB::table('t_sales')->where('fk_id_ent', $ent)->where('d_order', '>=', self::back($ent))->where('fk_product_id', '>', 0)->where('sale_source', '<>', 'unmatched')
            ->where('profit', '<', -0.005)->where(fn ($w) => $w->whereNull('line_status')->orWhere('line_status', '<>', 'CANCELLED'))->orderBy('profit')->limit(500)
            ->get(['id', 'order_no', 'sku', 'profit', 'total_amount', 'cost_gbp', 'd_order'])
            ->map(fn ($s) => ['key' => 'sale:' . $s->id, 'amount' => round((float) $s->profit, 2), 'title' => "Order {$s->order_no} lost " . number_format(abs((float) $s->profit), 2),
                'detail' => "{$s->sku} sold for " . number_format((float) $s->total_amount, 2) . ' – cost ' . number_format((float) $s->cost_gbp, 2) . ' (' . substr((string) $s->d_order, 0, 10) . ')',
                'link' => '#/rec/' . (RecordService::formOfTable('t_sales') ?: 'sale_line') . '/' . $s->id])->all();
    }

    private static function findPriceJump(int $ent): array
    {
        $pct = (float) (Choices::get('ALARM_PRICE_PCT', $ent) ?: 30); $out = [];
        foreach (DB::table('sys_audit_log')->where('fk_id_ent', $ent)->where('action', 'UPDATE')->whereIn('table_name', ['t_product_marketplace_prices', 't_variation_marketplace_prices', 't_product_listings', 't_product_vendors'])
            ->where('created_at', '>=', self::back($ent))->where('changes_json', 'like', '%price%')->orderByDesc('id')->limit(2000)->get(['id', 'table_name', 'record_id', 'changes_json', 'created_at']) as $a) {
            foreach (json_decode((string) $a->changes_json, true) ?: [] as $k => $v) {
                if (! in_array($k, self::PRICE_KEYS, true) || ! is_array($v)) continue;
                $old = (float) ($v[0] ?? 0); $new = (float) ($v[1] ?? 0); if ($old <= 0) continue;
                $ch = ($new - $old) / $old * 100; if (abs($ch) < $pct) continue;
                $what = RecordService::refText($a->table_name, (int) $a->record_id) ?? $a->table_name;
                $out[] = ['key' => 'audit:' . $a->id . ':' . $k, 'amount' => round($new - $old, 2), 'title' => "Price of $what: " . number_format($old, 2) . ' → ' . number_format($new, 2) . ' (' . ($ch > 0 ? '+' : '') . round($ch) . ' %)',
                    'detail' => str_replace('_', ' ', $k) . ' changed on ' . substr((string) $a->created_at, 0, 16) . ' – check it is not a typing error', 'link' => ($f = RecordService::formOfTable($a->table_name)) ? "#/rec/$f/{$a->record_id}" : null];
            }
        }
        return $out;
    }

    /**
     * Owner 19-12: every buy is put next to the earlier buys of the same product. When the price paid is far above what it used to cost
     * (the middle of the earlier buys), it is shown – with the earlier price, the new one, what it sold for, the shop and the order – even when that sale still shows a profit.
     */
    private static function findBuyPriceJump(int $ent): array
    {
        $pct = (float) (Choices::get('ALARM_BUY_PCT', $ent) ?: 40); $out = []; $hist = [];
        $recent = DB::table('t_sales as s')->leftJoin('t_branches as b', 'b.id', '=', 's.fk_id_branch')->where('s.fk_id_ent', $ent)->where('s.bought_rate', '>', 0)->where('s.fk_product_id', '>', 0)
            ->where('s.bought_date', '>=', self::back($ent))->orderByDesc('s.bought_date')->limit(3000)->get(['s.id', 's.fk_product_id', 's.sku', 's.order_no', 's.bought_rate', 's.bought_date', 's.sale_rate', 's.total_amount_gbp', 's.qty', 'b.shop_no']);
        foreach ($recent as $s) {
            $before = DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_product_id', $s->fk_product_id)->where('bought_rate', '>', 0)->where('bought_date', '<', $s->bought_date)->orderByDesc('bought_date')->limit(12)->pluck('bought_rate')->map(fn ($x) => (float) $x)->all();
            $lots = DB::table('fin_lots')->where('company_id', $ent)->where('fk_id_product', $s->fk_product_id)->where('unit_cost_gbp', '>', 0)->where('received_date', '<', $s->bought_date)->whereNull('voided_at')->orderByDesc('received_date')->limit(6)->pluck('unit_cost_gbp')->map(fn ($x) => (float) $x)->all();
            $all = array_merge($before, $lots); if (count($all) < 2) continue; sort($all); $mid = $all[intdiv(count($all), 2)]; if ($mid <= 0) continue;
            $now = (float) $s->bought_rate; $ch = ($now - $mid) / $mid * 100; if ($ch < $pct) continue;
            $sold = (float) ($s->sale_rate ?: ((float) $s->total_amount_gbp / max(1, (int) $s->qty)));
            $out[] = ['key' => 'buy:' . $s->id, 'amount' => round(($now - $mid) * max(1, (int) $s->qty), 2),
                'title' => ($s->sku ?: 'Product #' . $s->fk_product_id) . ': bought for ' . number_format($now, 2) . ', it used to cost ' . number_format($mid, 2) . ' (+' . round($ch) . ' %)',
                'detail' => 'Order ' . $s->order_no . ($s->shop_no ? ' · shop ' . $s->shop_no : '') . ' · bought ' . substr((string) $s->bought_date, 0, 10) . ' · sold for ' . number_format($sold, 2) . ' · middle of ' . count($all) . ' earlier buys – check the buy is real (a price raised in between hides a loss behind a "profit")',
                'link' => '#/rec/' . (RecordService::formOfTable('t_sales') ?: 'sale_line') . '/' . $s->id];
        }
        return $out;
    }

    /** Audit Desk "Trends" (owner 01:34 – bring what is useful): last month's trading profit of each shop (confirmed sales − cost of the lots used − the shop's marketplace costs by statement date)
     *  against the middle of the three months before it. Raised when it turned to a loss, or fell by ALARM_PROFIT_DROP_PCT (default 30 %) or more. Read-only. */
    public static function shopMonthProfit(int $ent, int $shop, string $month): ?float
    {
        $from = $month . '-01'; $to = date('Y-m-t', strtotime($from));
        $s = DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_id_branch', $shop)->where('sale_source', 'active')->where('status', 'Confirmed')->whereBetween('d_order', [$from, $to]);
        $ids = (clone $s)->pluck('id'); if ($ids->isEmpty()) return null;
        $sales = (float) (clone $s)->sum('total_amount_gbp'); $cost = (float) DB::table('fin_lot_consumption')->whereIn('fk_id_sale', $ids)->selectRaw('COALESCE(SUM(qty * unit_cost_gbp), 0) c')->value('c');
        $mp = (float) DB::table('fin_settlement_lines as l')->join('mo_settlements as m', fn ($j) => $j->on('m.fk_id_branch', '=', 'l.branch_id')->on('m.statement_id', '=', 'l.settlement_id'))->where('l.company_id', $ent)->where('l.branch_id', $shop)
            ->whereIn('m.status', ['POSTED', 'PAID'])->where('l.amount_type', '<>', 'NET_SALES')->whereBetween('m.statement_date', [$from, $to])->sum('l.amount');
        $refund = (float) DB::table('t_sale_charges')->whereIn('fk_id_sale', $ids)->where('kind', 'REFUND_ADJ')->sum('amount_gbp');
        return round($sales - $cost + $mp + $refund, 2);
    }

    private static function findShopProfitDrop(int $ent): array
    {
        $pct = (float) (Choices::get('ALARM_PROFIT_DROP_PCT', $ent) ?: 30); $m = date('Y-m', strtotime('first day of last month')); $out = [];
        foreach (DB::table('t_branches')->where('fk_id_ent', $ent)->where('f_active', 1)->get(['id', 'shop_name', 'shop_no']) as $b) {
            $now = self::shopMonthProfit($ent, (int) $b->id, $m); if ($now === null) continue;
            $before = []; for ($i = 1; $i <= 3; $i++) { $v = self::shopMonthProfit($ent, (int) $b->id, date('Y-m', strtotime("$m-01 -$i month"))); if ($v !== null) $before[] = $v; }
            if (! $before) continue; sort($before); $mid = $before[intdiv(count($before), 2)]; if ($mid <= 0) continue;
            $fall = ($mid - $now) / $mid * 100; $loss = $now < 0;
            if (! $loss && $fall < $pct) continue;
            $name = $b->shop_name ?: ('Shop ' . $b->shop_no);
            $out[] = ['key' => 'shop:' . $b->id . ':' . $m, 'amount' => round($mid - $now, 2),
                'title' => $name . ': ' . date('M Y', strtotime("$m-01")) . ($loss ? ' made a LOSS of ' . number_format(-$now, 2) : ' earned ' . number_format($now, 2) . ' (−' . round($fall) . ' %)') . ', it used to earn ' . number_format($mid, 2),
                'detail' => 'Trading profit = confirmed sales − cost of the lots used − the shop\'s marketplace costs and refunds; compared with the middle of the ' . count($before) . ' month(s) before. Look at refunds, fees, a price change or a buy price jump.',
                'link' => '#/profit?by=month&shop=' . $b->id . '&from=' . date('Y-m-01', strtotime("$m-01 -3 month")) . '&to=' . date('Y-m-t', strtotime("$m-01"))];
        }
        return $out;
    }

    private static function findSuspiciousMail(int $ent): array { return MailIntake::suspicious($ent); }

    private static function findDupOrder(int $ent): array
    {
        return DB::table('t_sales')->where('fk_id_ent', $ent)->where('d_order', '>=', self::back($ent))->where('order_no', '<>', '')
            ->groupBy('fk_id_marketplace', DB::raw('LOWER(order_no)'), DB::raw('LOWER(sku)'))->havingRaw('COUNT(DISTINCT fk_id_branch) > 1')
            ->selectRaw('fk_id_marketplace mp, MIN(order_no) o, MIN(sku) s, COUNT(DISTINCT fk_id_branch) n, GROUP_CONCAT(DISTINCT fk_id_branch) shops, SUM(total_amount) t')->limit(300)->get()
            ->map(fn ($r) => ['key' => 'order:' . $r->mp . ':' . mb_strtolower($r->o) . ':' . mb_strtolower((string) $r->s), 'amount' => round((float) $r->t, 2), 'title' => "Order {$r->o} ({$r->s}) is in {$r->n} shops",
                'detail' => 'shops ' . implode(', ', array_map(fn ($b) => RecordService::refText('t_branches', (int) $b) ?? $b, explode(',', (string) $r->shops))) . ' – a file loaded into the wrong shop, or twice?', 'link' => '#/sales?q=' . rawurlencode((string) $r->o)])->all();
    }

    private static function findDupPayment(int $ent): array
    {
        $days = (int) (Choices::get('ALARM_DUP_DAYS', $ent) ?: 7);
        return DB::table('t_src_payments as a')->join('t_src_payments as b', fn ($j) => $j->on('b.fk_id_supplier', '=', 'a.fk_id_supplier')->on('b.id', '>', 'a.id'))
            ->where('a.fk_id_ent', $ent)->where('b.fk_id_ent', $ent)->where('a.f_active', 1)->where('b.f_active', 1)->whereNotNull('a.fk_id_supplier')->where('a.fk_id_supplier', '>', 0)
            ->where('a.payment_date', '>=', self::back($ent))->whereRaw('ABS(a.base_amount - b.base_amount) < 0.01')->where('a.base_amount', '>', 0)->whereRaw('ABS(DATEDIFF(a.payment_date, b.payment_date)) <= ?', [$days])
            ->where(fn ($w) => $w->whereNull('a.status')->orWhereNotIn('a.status', ['CANCELLED', 'VOID']))->where(fn ($w) => $w->whereNull('b.status')->orWhereNotIn('b.status', ['CANCELLED', 'VOID']))
            ->limit(200)->get(['a.id as a', 'b.id as b', 'a.payment_code as ca', 'b.payment_code as cb', 'a.base_amount as amt', 'a.payment_date as da', 'b.payment_date as db', 'a.fk_id_supplier as sup'])
            ->map(fn ($r) => ['key' => 'pay:' . $r->a . '-' . $r->b, 'amount' => round((float) $r->amt, 2), 'title' => 'Paid twice? ' . ($r->ca ?: '#' . $r->a) . ' and ' . ($r->cb ?: '#' . $r->b) . ' – ' . number_format((float) $r->amt, 2) . ' each',
                'detail' => (RecordService::refText('t_src_suppliers', (int) $r->sup) ?? 'one supplier') . ', ' . $r->da . ' and ' . $r->db, 'link' => '#/rec/t_src_payments/' . $r->b])->all();
    }

    /** What other parts already watch – shown on the page, never a second alarm. */
    public static function watched(int $ent): array
    {
        $task = fn (string $rule) => DB::table('tasks')->where('rule_code', $rule)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->where(fn ($w) => $w->where('fk_id_ent', $ent)->orWhere('fk_id_ent', 0))->count();
        $neg = null; try { $neg = collect(ControlRoom::page($ent)['rows'])->firstWhere('key', 'negative_stock'); } catch (\Throwable $e) {}
        return [
            ['title' => 'A payout that does not match its bank deposit', 'n' => $task('FIN_PAYOUT_DIFF'), 'where' => 'a task on the Today of finance', 'link' => '#/tasks?scope=all&chip=open&source=RULE&rule=FIN_PAYOUT_DIFF'],
            ['title' => 'A supplier bank change', 'n' => DB::table('sys_approvals')->where('fk_id_ent', $ent)->where('action_code', 'SUP_BANK')->where('status', 'PENDING')->count(), 'where' => 'held until the Owner approves it, after a phone check', 'link' => '#/approvals'],
            ['title' => 'Negative stock', 'n' => $neg && $neg['status'] === 'red' ? 1 : 0, 'where' => 'Control room, every night', 'link' => '#/control'],
            ['title' => 'A dropship line with a negative margin', 'n' => $task('SAL_DS_MARG'), 'where' => 'a task on the Today of the person of the shop', 'link' => '#/tasks?scope=all&chip=open&source=RULE&rule=SAL_DS_MARG'],
        ];
    }

    public static function page(int $ent, ?string $code = null): array
    {
        $q = DB::table('sys_alarms')->where('fk_id_ent', $ent)->where('status', 'OPEN')->orderByDesc('last_seen'); if ($code) $q->where('code', $code);
        $counts = DB::table('sys_alarms')->where('fk_id_ent', $ent)->where('status', 'OPEN')->groupBy('code')->selectRaw('code, COUNT(*) n, SUM(amount) a')->get()->keyBy('code');
        return ['rows' => $q->limit(400)->get(['id', 'code', 'title', 'detail', 'amount', 'link', 'first_seen'])->all(), 'codes' => collect(self::CODES)->map(fn ($c, $k) => ['code' => $k, 'title' => $c[0], 'n' => (int) ($counts[$k]->n ?? 0)])->values(),
            'watched' => self::watched($ent), 'last' => \Illuminate\Support\Facades\Cache::get('alarms_last_' . $ent),
            'settings' => ['price_pct' => (int) (Choices::get('ALARM_PRICE_PCT', $ent) ?: 30), 'dup_days' => (int) (Choices::get('ALARM_DUP_DAYS', $ent) ?: 7), 'lookback' => (int) (Choices::get('ALARM_LOOKBACK', $ent) ?: 30)]];
    }

    /** Today: one line per kind of alarm, to the people who fix it. */
    public static function todayLines(object $u, int $ent): array
    {
        $out = [];
        foreach (DB::table('sys_alarms')->where('fk_id_ent', $ent)->where('status', 'OPEN')->groupBy('code')->selectRaw('code, COUNT(*) n, MIN(title) t')->get() as $g) {
            [$title, $roles, $link] = self::CODES[$g->code] ?? [null, [], null]; if (! $title || ! in_array((string) ($u->role_code ?? ''), $roles, true)) continue;
            $out[] = Today::line('alarm', 'check', 'Alarm: ' . ((int) $g->n === 1 ? $g->t : $g->n . ' × ' . strtolower($title)), (int) $g->n === 1 ? 'Look at it and fix it – or say "Not a problem".' : 'For example: ' . $g->t, $link, 'Fix', null, 85, ['more' => '#/alarms']);
        }
        return $out;
    }

    public static function dismiss(object $u, int $ent, int $id): array
    {
        $a = DB::table('sys_alarms')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.');
        if (! in_array((string) $u->role_code, self::CODES[$a->code][1] ?? [], true)) throw new \InvalidArgumentException('Only the people who fix this kind of alarm can close it.');
        DB::table('sys_alarms')->where('id', $id)->update(['status' => 'DISMISSED', 'closed_at' => now(), 'closed_by' => $u->id]);
        Audit::log('sys_alarms', $id, 'UPDATE', ['status' => [$a->status, 'DISMISSED']], 'Not a problem: ' . mb_substr($a->title, 0, 120), $ent);
        return ['message' => 'Closed – it will not come again.'];
    }
}
