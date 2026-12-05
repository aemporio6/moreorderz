<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 1.5 (owner 04-12-2026): the Control room – the machine checks itself, the way a bank does every night,
 * so that nothing slips through: every check green / amber / red with its figure, what it means and the Fix button.
 * A check only READS (it never changes a record). It runs every night (MoNightly) and on "Check now"; each run is kept (sys_control_runs).
 * A red or amber check goes to the Today of the people who fix it (Today::source('control')).
 */
class ControlRoom
{
    /** key => [title, what it means, roles who fix it, fix link] */
    public const CHECKS = [
        'stock_ledger' => ['Stock: products = lots = ledger', 'For every product the stock on the product, the units in its lots and the stock ledger are the same number.', ['OWNER', 'MANAGER', 'WAREHOUSE'], '#/stock/ledger'],
        'negative_stock' => ['No negative stock', 'No lot holds fewer than 0 units in a place.', ['OWNER', 'MANAGER', 'WAREHOUSE'], '#/stock/lots'],
        'stock_value' => ['Stock value = the books', 'The value of the lots on the shelf equals account 1200 (stock) in the ledger.', ['OWNER', 'FINANCE', 'ACCOUNTANT'], '#/ledger'],
        'trial_balance' => ['Books balance (debit = credit)', 'Every journal adds up: all debits equal all credits.', ['OWNER', 'FINANCE', 'ACCOUNTANT'], '#/ledger'],
        'bank' => ['Bank file = books', 'For every bank account the balance of the bank file and the balance in the books differ only by lines already explained.', ['OWNER', 'FINANCE'], '#/bank'],
        'statements' => ['Marketplace money booked', 'Every marketplace money file that was loaded is booked.', ['OWNER', 'FINANCE'], '#/settlements'],
        'receivable' => ['Payouts = confirmed sales', 'What the marketplaces owe us (sales confirmed, not settled) is not below zero – below zero means money came for sales not confirmed in the tool.', ['OWNER', 'FINANCE'], '#/settlements'],
        'orders_product' => ['Every order has its product', 'Each sale line is matched to a product (otherwise its cost and stock are not counted).', ['OWNER', 'MANAGER', 'VA'], '#/sales'],
        'lot_cost' => ['Every lot has its final cost', 'Lots with units left that still carry a provisional cost after 30 days.', ['OWNER', 'FINANCE', 'SOURCING'], '#/stock/lots'],
        'po_received' => ['Purchase orders received in full', 'POs marked received whose lines came in short and have no claim.', ['OWNER', 'SOURCING', 'MANAGER'], '#/list/t_src_po'],
        'fba_linked' => ['Every FBA SKU linked', 'Every SKU of Amazon\'s last inventory report is linked to a product.', ['OWNER', 'MANAGER'], '#/fba-check'],
        'fx' => ['Exchange rate of every day', 'The day\'s rates came in (the last working day is present) – every money record locks the rate of its own day.', ['OWNER', 'FINANCE'], '#/list/fin_fx_rate'],
        'backups' => ['Backups made, proven and kept', 'Phase 10.6: the newest backup set is less than a day old, every backup step went through, it was read back, it went to Google Drive (once connected), the server has room for more, the sets are encrypted.', ['OWNER'], '#/backups'],
        'events' => ['Every automatic step went through', 'No automatic step (event) failed and waits for a retry.', ['OWNER'], '#/health'],
    ];

    /** Run every check (read-only) and keep the run. */
    public static function run(int $ent, ?int $by = null): array
    {
        $res = []; $t = microtime(true);
        foreach (array_keys(self::CHECKS) as $k) {
            try { $res[$k] = self::$k($ent); }
            catch (\Throwable $e) { report($e); $res[$k] = ['status' => 'warn', 'value' => '?', 'detail' => 'The check could not run – the developer finds the reason in the error log.']; }
        }
        $reds = count(array_filter($res, fn ($r) => $r['status'] === 'red')); $warns = count(array_filter($res, fn ($r) => $r['status'] === 'warn'));
        DB::table('sys_control_runs')->insert(['fk_id_ent' => $ent, 'run_at' => now(), 'by_user' => $by, 'results_json' => json_encode($res), 'reds' => $reds, 'warns' => $warns, 'ms' => (int) round((microtime(true) - $t) * 1000)]);
        DB::table('sys_control_runs')->where('fk_id_ent', $ent)->where('run_at', '<', now()->subDays(120))->delete();      // history of four months
        return self::page($ent);
    }

    /** What the screen shows: the last run (a GET never runs the checks), and the trend of the last 30 runs. */
    public static function page(int $ent): array
    {
        $last = DB::table('sys_control_runs')->where('fk_id_ent', $ent)->orderByDesc('id')->first();
        $res = $last ? (json_decode((string) $last->results_json, true) ?: []) : [];
        $rows = []; foreach (self::CHECKS as $k => [$title, $means, $roles, $fix]) $rows[] = ['key' => $k, 'title' => $title, 'means' => $means, 'fix' => $res[$k]['fix'] ?? $fix] + ($res[$k] ?? ['status' => 'none', 'value' => '–', 'detail' => 'Not checked yet']);
        $hist = DB::table('sys_control_runs')->where('fk_id_ent', $ent)->orderByDesc('id')->limit(30)->get(['run_at', 'reds', 'warns'])->reverse()->values();
        return ['run_at' => $last->run_at ?? null, 'rows' => $rows, 'reds' => (int) ($last->reds ?? 0), 'warns' => (int) ($last->warns ?? 0), 'green' => count(array_filter($rows, fn ($r) => $r['status'] === 'ok')), 'history' => $hist];
    }

    /** Lines for Today: the red / amber checks of the last run, to the people who fix them. */
    public static function todayLines(object $u, int $ent): array
    {
        $out = [];
        if (! BackupHealth::$quiet && SecretLock::realOwner($u)) { $b = BackupHealth::check();      // Phase 10.6: the backup alarm – at the moment it is shown, so it clears by itself
            if ($b['status'] !== 'ok') $out[] = Today::line('control', 'check', ($b['status'] === 'red' ? 'Backups: ' : 'Backups – look at: ') . $b['value'], $b['detail'], '#/backups', 'Fix', null, $b['status'] === 'red' ? 95 : 40, ['more' => '#/backups']); }
        $last = DB::table('sys_control_runs')->where('fk_id_ent', $ent)->orderByDesc('id')->first(); if (! $last) return $out;
        foreach (json_decode((string) $last->results_json, true) ?: [] as $k => $r) {
            if (! isset(self::CHECKS[$k]) || ! in_array($r['status'], ['red', 'warn'], true)) continue;
            [$title, , $roles, $fix] = self::CHECKS[$k]; if (! in_array((string) ($u->role_code ?? ''), $roles, true)) continue;
            if ($k === 'backups') continue;      // Phase 10.6: worked out live below, for the real Owner only
            $out[] = Today::line('control', 'check', ($r['status'] === 'red' ? 'Check failed: ' : 'Check: ') . $title . ' – ' . $r['value'], (string) $r['detail'], (string) ($r['fix'] ?? $fix), 'Fix', null, $r['status'] === 'red' ? 92 : 45, ['more' => '#/control']);
        }
        return $out;
    }

    private static function backups(int $ent): array { $b = BackupHealth::check(); return ['status' => $b['status'], 'value' => $b['value'], 'detail' => $b['detail'], 'fix' => '#/backups']; }

    private static function ok(string $value, string $detail, ?string $fix = null): array { return ['status' => 'ok', 'value' => $value, 'detail' => $detail] + ($fix ? ['fix' => $fix] : []); }
    private static function bad(string $status, string $value, string $detail, ?string $fix = null): array { return ['status' => $status, 'value' => $value, 'detail' => $detail] + ($fix ? ['fix' => $fix] : []); }

    // ---------------- the checks (each only reads) ----------------

    private static function stock_ledger(int $ent): array
    {
        $bad = DB::table('t_product_vendors as p')->where('p.fk_id_ent', $ent)
            ->selectRaw('p.id, p.SKU_VENDOR sku, COALESCE(p.stock,0) cached, (SELECT COALESCE(SUM(b.qty),0) FROM fin_lot_balances b JOIN fin_lots l ON l.id=b.fk_id_lot WHERE l.fk_id_product=p.id) units, (SELECT COALESCE(SUM(m.qty_change),0) FROM t_stock_movements m WHERE m.fk_id_product=p.id) ledger')
            ->havingRaw('cached <> units OR units <> ledger')->limit(500)->get();
        if (! $bad->count()) return self::ok('all match', 'Every product: product stock = lots = ledger.');
        return self::bad('red', $bad->count() . ' product' . ($bad->count() === 1 ? '' : 's') . ' differ', 'For example ' . $bad->take(3)->map(fn ($b) => "{$b->sku}: product " . (float) $b->cached . ', lots ' . (float) $b->units . ', ledger ' . (float) $b->ledger)->implode('; '));
    }

    private static function negative_stock(int $ent): array
    {
        $n = DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->where('l.company_id', $ent)->where('b.qty', '<', 0)->count();
        return $n ? self::bad('red', "$n place" . ($n === 1 ? '' : 's') . ' below zero', 'A lot holds fewer than 0 units in a place – something left that never came in.') : self::ok('none', 'No place holds fewer than 0 units.');
    }

    private static function stock_value(int $ent): array
    {
        $v = StockService::value($ent); $gl = Ledger::balance($ent, '1200'); $d = round($v - $gl, 2);
        return abs($d) < 0.01 ? self::ok(number_format($v, 2), 'The shelf and the books agree.') : self::bad(abs($d) > 1 ? 'red' : 'warn', 'differs by ' . number_format($d, 2), 'Lots on the shelf ' . number_format($v, 2) . ', stock in the books ' . number_format($gl, 2) . '.');
    }

    private static function trial_balance(int $ent): array
    {
        $tb = Ledger::trialBalance($ent);
        return $tb['balanced'] ? self::ok(number_format($tb['debit'], 2) . ' = ' . number_format($tb['credit'], 2), 'All debits equal all credits.') : self::bad('red', 'differs by ' . number_format($tb['debit'] - $tb['credit'], 2), 'Debits ' . number_format($tb['debit'], 2) . ', credits ' . number_format($tb['credit'], 2) . '.');
    }

    private static function bank(int $ent): array
    {
        $banks = MoneyService::banks($ent); if (! $banks) return self::ok('no bank yet', 'No company bank account is set up yet.', '#/money');
        $bad = array_values(array_filter($banks, fn ($b) => empty($b['explained'])));
        if (! $bad) return self::ok(count($banks) . ' account' . (count($banks) === 1 ? '' : 's') . ' agree', 'Every difference between the bank file and the books is explained.');
        return self::bad('red', count($bad) . ' account' . (count($bad) === 1 ? '' : 's') . ' differ', implode('; ', array_map(fn ($b) => ($b['label'] ?: ($b['bank_name'] ?? 'Account')) . ': ' . number_format((float) ($b['unexplained'] ?? 0), 2) . ' not explained', array_slice($bad, 0, 3))));
    }

    private static function statements(int $ent): array
    {
        $n = DB::table('mo_settlements')->where('fk_id_ent', $ent)->where('status', 'LOADED')->count();
        $old = DB::table('mo_settlements')->where('fk_id_ent', $ent)->where('status', 'LOADED')->where('statement_date', '<', now()->subDays(14)->toDateString())->count();
        return ! $n ? self::ok('all booked', 'Every loaded marketplace money file is booked.') : self::bad($old ? 'red' : 'warn', "$n to book", $old ? "$old of them older than 14 days." : 'Loaded, not booked yet.');
    }

    private static function receivable(int $ent): array
    {
        $r = Ledger::balance($ent, '1100');
        return $r >= -0.01 ? self::ok(number_format($r, 2), 'The marketplaces owe us ' . number_format($r, 2) . ' for confirmed sales.') : self::bad('warn', number_format($r, 2), 'The marketplaces settled more than the confirmed sales – a month not confirmed yet, or orders not in the tool.', '#/confirm');
    }

    private static function orders_product(int $ent): array
    {
        $n = DB::table('t_sales')->where('fk_id_ent', $ent)->whereNull('fk_product_id')->whereNotIn('status', ['Cancelled'])->where('d_order', '>=', now()->subDays(90)->toDateString())->count();
        return ! $n ? self::ok('all matched', 'Every sale line of the last 90 days has its product.') : self::bad($n > 20 ? 'red' : 'warn', "$n without a product", 'Sale lines of the last 90 days not matched to a product – their cost and stock are not counted.', '#/sales');
    }

    private static function lot_cost(int $ent): array
    {
        $n = DB::table('fin_lots')->where('company_id', $ent)->where('qty_left', '>', 0)->where('landed_status', 'PROVISIONAL')->where('received_date', '<', now()->subDays(30)->toDateString())->count();
        return ! $n ? self::ok('all final', 'No lot with units left keeps a provisional cost for more than 30 days.') : self::bad('warn', "$n provisional", 'Lots older than 30 days with units left still carry a provisional cost – set the landed cost.');
    }

    private static function po_received(int $ent): array
    {
        $rows = DB::table('t_src_po as p')->join('t_src_po_lines as l', 'l.fk_id_po', '=', 'p.id')->where('p.fk_id_ent', $ent)->where('p.status', 'RECEIVED')->where('l.f_active', 1)
            ->groupBy('p.id', 'p.po_code')->selectRaw('p.id, p.po_code, SUM(l.qty_ordered) o, (SELECT COALESCE(SUM(g.received_qty + COALESCE(g.claim_qty,0)),0) FROM t_src_grn_lines g JOIN t_src_po_lines pl ON pl.id = g.fk_id_po_line WHERE pl.fk_id_po = p.id) r')->havingRaw('r < o')->limit(200)->get();
        if (! $rows->count()) return self::ok('all in full', 'Every PO marked received came in in full (or has a claim).');
        return self::bad('warn', $rows->count() . ' short', 'Received POs with fewer units than ordered: ' . $rows->take(3)->map(fn ($x) => ($x->po_code ?: 'PO ' . $x->id) . ' (' . (float) $x->r . ' of ' . (float) $x->o . ')')->implode(', '));
    }

    private static function fba_linked(int $ent): array
    {
        $snap = DB::table('fin_fba_stock_snapshots as s')->join('t_branches as b', 'b.id', '=', 's.branch_id')->where('b.fk_id_ent', $ent);
        $day = (clone $snap)->max('s.snapshot_date'); if (! $day) return self::ok('no report yet', 'No Amazon inventory report loaded yet.');
        $n = (clone $snap)->where('s.snapshot_date', $day)->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('t_product_listings as pl')->whereColumn('pl.fk_id_branch', 's.branch_id')->where(fn ($w) => $w->whereRaw('pl.marketplace_sku COLLATE utf8mb4_unicode_ci = s.sku COLLATE utf8mb4_unicode_ci')->orWhereRaw('pl.fnsku COLLATE utf8mb4_unicode_ci = s.sku COLLATE utf8mb4_unicode_ci'))->whereNotNull('pl.fk_id_product'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('t_product_vendors as p')->whereRaw('p.SKU_VENDOR COLLATE utf8mb4_unicode_ci = s.sku COLLATE utf8mb4_unicode_ci')->where('p.fk_id_ent', $ent))->distinct()->count('s.sku');
        return ! $n ? self::ok('all linked', "Every SKU of the report of $day is linked to a product.") : self::bad('warn', "$n not linked", "SKUs of Amazon's report of $day without their product – link each once on FBA check.");
    }

    private static function fx(int $ent): array
    {
        $last = DB::table('fin_fx_rates')->max('rate_date'); if (! $last) return self::bad('red', 'no rate', 'No exchange rate has come in yet.');
        $d = new \DateTime(); do { $d->modify('-1 day'); } while (in_array($d->format('N'), ['6', '7'], true));      // the last working day
        $want = $d->modify('-2 days')->format('Y-m-d');      // a bank holiday or two may be missing
        return $last >= $want ? self::ok('up to ' . $last, 'The rates of every working day came in.') : self::bad('red', 'last ' . $last, 'No rate since ' . $last . ' – money records of the days after it have no rate of their own day.');
    }

    private static function events(int $ent): array
    {
        $n = DB::table('sys_events')->where('status', 'FAILED')->count();
        return ! $n ? self::ok('none failed', 'Every automatic step went through.') : self::bad('red', "$n failed", 'Automatic steps that failed and wait for a retry.');
    }
}
