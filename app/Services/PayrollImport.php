<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 17-12: the old salary workbook (one sheet per month, Aug 2023 → Nov 2026) into the tool, exactly as it is.
 * - Every row of every month sheet is kept with every cell as the sheet shows it (pay_import_rows.raw) – nothing rounded, nothing dropped.
 * - The columns changed over the years (Seller Central fee, Proxy orders, Administration fee, proxy fees, VA % / Owner %): read by their header, not by position.
 * - The row name "Etsy Sheeraz/Maha 261-Rainbowondoor" gives the marketplace, the VA, the account holder and the shop number → matched to the shop and the person; what cannot be matched waits for a choice.
 * - Each month becomes a pay run marked as from the old sheet (source IMPORT, approved, paid as the sheet says): history on the team pay screen, without moving any minus.
 */
class PayrollImport
{
    /** header words → our field */
    public const COLS = [
        'EMPLOYEE NAME' => 'name', 'TOTAL PROFIT' => 'profit', 'TOTAL PROFIT AFTER ALL EXPENSES' => 'profit', 'PERCENTAGE /SHARE' => 'va_pct', 'VA%' => 'va_pct', 'VA PERCENTAGE /SHARE' => 'va_pct', 'OWNER %' => 'owner_pct', 'RATE' => 'rate',
        'SELLER CENTRAL FEE' => 'seller_fee', 'PROXY ORDERS PRICE' => 'proxy_orders', 'AMAZON PRIME' => 'prime', 'IPBURGER' => 'ipburger', 'PERCENTAGE' => 'va_share', 'VA SHARE' => 'va_share', 'OWNER SHARE' => 'owner_share',
        'OTHERS DEDUCTIBLES' => 'other_deductible', 'ADMINISTRATION FEE' => 'admin_fee', 'PROXY FEES' => 'proxy_fee', 'NET PAY' => 'net_pay', 'TOTAL' => 'va_total', 'VA TOTAL' => 'va_total', 'OWNER TOTAL' => 'owner_total',
        'VA OVERTIME' => 'overtime', 'PKR EXPENSE' => 'pkr_expense', 'FINAL' => 'final', 'OWNER' => 'owner_note'];
    public const MONTHS = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'MARCH' => 3, 'APR' => 4, 'APRIL' => 4, 'MAY' => 5, 'JUN' => 6, 'JUNE' => 6, 'JUL' => 7, 'JULY' => 7, 'AUG' => 8, 'SEP' => 9, 'SEPT' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];

    /** "Aug23", "Sept23", "March24", "DEC25", "Active Nov24" → [ym, is a copy] or null (Template). */
    public static function sheetMonth(string $title): ?array
    {
        $t = strtoupper(trim($title)); $copy = str_starts_with($t, 'ACTIVE ');
        if (! preg_match('/([A-Z]+)\s*(\d{2})$/', $t, $m) || ! isset(self::MONTHS[$m[1]])) return null;
        return [sprintf('20%02d-%02d', (int) $m[2], self::MONTHS[$m[1]]), $copy];
    }

    /** "Etsy Sheeraz/Maha 261-Rainbowondoor", "ONBUY-Faraz-Farzana-Vdeals", "Tiktok A Tayyab-Renata" → parts. */
    public static function parseName(string $raw): array
    {
        $s = trim(preg_replace('/\s+/', ' ', $raw)); $mp = null;
        if (preg_match('/^(etsy|ebay|onbuy|tiktok|amazon|temu)\b[\s\-]*/i', $s, $m)) { $mp = ucfirst(strtolower($m[1])); $s = trim(substr($s, strlen($m[0]))); }
        $shopNo = preg_match('/(?<![\d])(\d{3}[A-Z]?)(?![\d])/', $s, $m) ? $m[1] : null;
        $shopName = null; if ($shopNo && preg_match('/' . preg_quote($shopNo, '/') . '\s*-?\s*(.+)$/', $s, $m)) $shopName = trim($m[1]);
        $who = trim(preg_replace('/\s*-?\s*\d{3}[A-Z]?\b.*$/', '', $s), ' -');
        $parts = preg_split('/\s*[\/\-]\s*/', $who) ?: [];
        if (! $shopName && count($parts) > 2) $shopName = array_pop($parts);      // ONBUY-Faraz-Farzana-Vdeals: the last part is the shop
        $parts = array_values(array_filter($parts, fn ($p) => $p !== '' && strtoupper($p) !== 'VAT'));
        return ['marketplace' => $mp, 'va' => $parts[0] ?? null, 'holder' => $parts[1] ?? null, 'shop_no' => $shopNo, 'shop_name' => $shopName];
    }

    private static function num($v): ?float { if ($v === null || $v === '') return null; return is_numeric($v) ? (float) $v : (is_numeric(str_replace(',', '', (string) $v)) ? (float) str_replace(',', '', (string) $v) : null); }

    /** Read the workbook: month sheets only; every row that has a name. */
    public static function read(string $path): array
    {
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path); $out = [];
        foreach ($book->getWorksheetIterator() as $ws) {
            $sm = self::sheetMonth($ws->getTitle()); if (! $sm) continue; [$ym, $copy] = $sm;
            $rows = $ws->toArray(null, true, false, false); if (! $rows) continue;
            $map = []; foreach ($rows[0] as $i => $h) { $k = strtoupper(trim((string) $h)); if (isset(self::COLS[$k])) $map[$i] = self::COLS[$k]; }
            $headers = array_map(fn ($h) => trim((string) $h), $rows[0]);
            foreach ($rows as $n => $r) {
                if ($n < 6) continue; $name = trim((string) ($r[0] ?? '')); if ($name === '' || strtoupper($name) === 'SALARY SHEET') continue;
                $v = []; foreach ($map as $i => $f) $v[$f] = $f === 'name' || $f === 'owner_note' ? (isset($r[$i]) ? trim((string) $r[$i]) : null) : self::num($r[$i] ?? null);
                $raw = []; foreach ($r as $i => $c) if ($c !== null && $c !== '') $raw[$headers[$i] !== '' ? $headers[$i] : 'col' . ($i + 1)] = $c;
                $out[] = ['sheet' => $ws->getTitle(), 'ym' => $ym, 'copy' => $copy, 'row_no' => $n + 1, 'name' => $name, 'v' => $v, 'raw' => $raw];
            }
        }
        return $out;
    }

    private static array $shops = []; private static array $people = [];

    private static function norm(?string $s): string { return preg_replace('/[^a-z0-9]/', '', strtolower((string) $s)); }

    /**
     * Shop and person for a row name (owner 17-12 18:38: match as much as can be matched by itself):
     * shop by its number, else by its name inside the same marketplace (either name inside the other); VA by his name – first name, full name,
     * or one whole word of the name – the VA account first when two people fit. Only a single answer is taken; else it waits for a choice.
     */
    public static function match(int $ent, array $p): array
    {
        $shops = &self::$shops; $people = &self::$people;
        $shops[$ent] ??= DB::table('t_branches as b')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('b.fk_id_ent', $ent)->get(['b.id', 'b.shop_no', 'b.shop_name', 'm.marketplace_short']);
        $people[$ent] ??= DB::table('t_account')->where('fk_id_ent', $ent)->get(['id', 'account_code', 'first_name', 'sur_name']);
        $shop = null; $mp = strtoupper((string) $p['marketplace']);
        if ($p['shop_no']) { $c = $shops[$ent]->filter(fn ($b) => strcasecmp((string) $b->shop_no, $p['shop_no']) === 0); if ($c->count() === 1) $shop = $c->first()->id; }
        if (! $shop && ($n = self::norm($p['shop_name'])) !== '' && strlen($n) >= 4) {
            $c = $shops[$ent]->filter(fn ($b) => (! $mp || strtoupper((string) $b->marketplace_short) === $mp) && ($t = self::norm($b->shop_name)) !== '' && (str_contains($t, $n) || (strlen($t) >= 4 && str_contains($n, $t))));
            if ($c->count() === 1) $shop = $c->first()->id;
        }
        $va = null; $w = self::norm($p['va']);
        if ($w !== '' && strlen($w) >= 3) {
            $fit = $people[$ent]->filter(function ($a) use ($w) {
                if (self::norm($a->first_name) === $w || self::norm($a->first_name . $a->sur_name) === $w) return true;
                foreach (preg_split('/\s+/', trim($a->first_name . ' ' . $a->sur_name)) as $part) if (self::norm($part) === $w) return true;
                return false;
            });
            if ($fit->count() > 1) { $v = $fit->filter(fn ($a) => str_contains(strtoupper((string) $a->account_code), 'VA')); if ($v->count() === 1) $fit = $v; }
            if ($fit->count() === 1) $va = $fit->first()->id;
        }
        return [$shop ? (int) $shop : null, $va ? (int) $va : null];
    }

    /** Match again every row that still waits (an owner's choice is never changed); its months are built again. */
    public static function rematch(?object $u): array
    {
        Perm::need($u, 'money.payrollApprove'); $ent = (int) Context::ent(); $fixed = 0; $months = []; self::$shops = self::$people = [];
        foreach (DB::table('pay_import_rows')->where('fk_id_ent', $ent)->where(fn ($w) => $w->whereNull('fk_id_branch')->orWhereNull('fk_id_account'))->get() as $r) {
            [$shop, $va] = self::match($ent, ['marketplace' => $r->marketplace_word, 'va' => $r->va_name, 'holder' => $r->holder_name, 'shop_no' => $r->shop_no, 'shop_name' => $r->shop_name]);
            $set = []; if (! $r->fk_id_branch && $shop) $set['fk_id_branch'] = $shop; if (! $r->fk_id_account && $va) $set['fk_id_account'] = $va;
            if ($set) { DB::table('pay_import_rows')->where('id', $r->id)->update($set); $fixed++; if (! $r->f_copy) $months[substr((string) $r->period_month, 0, 7)] = true; }
        }
        foreach (array_keys($months) as $ym) self::history($ent, $ym, $u);
        return ['message' => $fixed ? "$fixed rows matched more by themselves; " . count($months) . ' months built again.' : 'Nothing more could be matched by itself – choose below.', 'rows' => $fixed];
    }

    /** The old sheet month by month: rows, matched, the sheet's own total of Final; and one month in full, as the sheet has it, with each row checked against its own formula. */
    public static function months(?string $ym): array
    {
        $ent = (int) Context::ent();
        $list = DB::table('pay_import_rows')->where('fk_id_ent', $ent)->where('f_copy', 0)->groupBy('period_month', 'sheet')->orderByDesc('period_month')
            ->get(['period_month', 'sheet', DB::raw('COUNT(*) as rows_n'), DB::raw('SUM(fk_id_account IS NOT NULL) as people_ok'), DB::raw('SUM(fk_id_branch IS NOT NULL) as shops_ok'), DB::raw('SUM(COALESCE(final, 0)) as final_total'), DB::raw('SUM(COALESCE(va_total, 0)) as va_total'), DB::raw('SUM(COALESCE(profit, 0)) as profit')])
            ->map(fn ($m) => ['month' => substr((string) $m->period_month, 0, 7), 'sheet' => $m->sheet, 'rows' => (int) $m->rows_n, 'people_ok' => (int) $m->people_ok, 'shops_ok' => (int) $m->shops_ok, 'final' => round((float) $m->final_total, 2), 'va_total' => round((float) $m->va_total, 2), 'profit' => round((float) $m->profit, 2)])->all();
        $ym ??= $list[0]['month'] ?? null; $rows = [];
        if ($ym) foreach (DB::table('pay_import_rows as r')->leftJoin('t_account as a', 'a.id', '=', 'r.fk_id_account')->leftJoin('t_branches as b', 'b.id', '=', 'r.fk_id_branch')->where('r.fk_id_ent', $ent)->where('r.f_copy', 0)->where('r.period_month', $ym . '-01')->orderBy('r.row_no')
            ->get(['r.*', DB::raw("TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)) as person"), DB::raw("TRIM(CONCAT_WS(' ', b.shop_no, b.shop_name)) as shop")]) as $r) {
            $costs = array_sum(array_map(fn ($c) => (float) $r->$c, ['prime', 'ipburger', 'admin_fee', 'proxy_fee', 'other_deductible', 'seller_fee', 'proxy_orders']));
            $chk = []; $share = round((float) $r->profit * (float) $r->va_pct / 100, 2);
            if ($r->va_share !== null && abs($share - (float) $r->va_share) > 0.02) $chk[] = 'share ≠ profit × %';
            if ($r->net_pay !== null && $r->va_share !== null && abs(round((float) $r->va_share - $costs, 2) - (float) $r->net_pay) > 0.02) $chk[] = 'net pay ≠ share − costs';
            if ($r->va_total !== null && $r->net_pay !== null && $r->rate !== null && abs(round((float) $r->net_pay * (float) $r->rate, 2) - (float) $r->va_total) > 0.5) $chk[] = 'total ≠ net × rate';
            if ($r->final !== null && $r->va_total !== null && abs(round((float) $r->va_total + (float) $r->overtime - (float) $r->pkr_expense, 2) - (float) $r->final) > 0.5) $chk[] = 'final ≠ total + overtime − expense';
            $rows[] = ['row' => (int) $r->row_no, 'name' => $r->raw_name, 'person' => $r->person ?: null, 'shop' => $r->shop ?: null, 'profit' => $r->profit, 'pct' => $r->va_pct, 'share' => $r->va_share, 'costs' => round($costs, 2), 'net' => $r->net_pay, 'rate' => $r->rate,
                'total' => $r->va_total, 'overtime' => $r->overtime, 'expense' => $r->pkr_expense, 'final' => $r->final, 'check' => $chk];
        }
        return ['months' => $list, 'month' => $ym, 'rows' => $rows];
    }

    /** Load the workbook: rows kept exactly; matched; each month a pay run from the old sheet. A second load of the same file changes nothing. */
    public static function load(string $path, string $fileName, ?object $u): array
    {
        Perm::need($u, 'money.payrollApprove'); $ent = (int) Context::ent(); $rows = self::read($path); self::$shops = self::$people = [];
        if (! $rows) throw new \InvalidArgumentException('No month sheet found (sheet names like Aug23, Sept24, DEC25).');
        $hash = hash_file('sha256', $path);
        if (DB::table('pay_import_rows')->where('fk_id_ent', $ent)->where('file_hash', $hash)->exists()) return ['message' => 'This file is already in the tool – nothing added.', 'rows' => 0];
        $made = 0; $match = 0; $own = 0; $months = [];
        DB::transaction(function () use ($rows, $ent, $hash, $fileName, $u, &$made, &$match, &$own, &$months) {
            foreach ($rows as $r) {
                $p = self::parseName($r['name']); [$shop, $va] = self::match($ent, $p); $v = $r['v'];
                DB::table('pay_import_rows')->insert(['fk_id_ent' => $ent, 'file_name' => mb_substr($fileName, 0, 160), 'file_hash' => $hash, 'sheet' => $r['sheet'], 'period_month' => $r['ym'] . '-01', 'f_copy' => $r['copy'] ? 1 : 0, 'row_no' => $r['row_no'], 'raw_name' => mb_substr($r['name'], 0, 160),
                    'marketplace_word' => $p['marketplace'], 'va_name' => $p['va'], 'holder_name' => $p['holder'], 'shop_no' => $p['shop_no'], 'shop_name' => $p['shop_name'] ? mb_substr($p['shop_name'], 0, 120) : null, 'fk_id_branch' => $shop, 'fk_id_account' => $va,
                    'profit' => $v['profit'] ?? null, 'va_pct' => $v['va_pct'] ?? null, 'owner_pct' => $v['owner_pct'] ?? null, 'rate' => $v['rate'] ?? null, 'prime' => $v['prime'] ?? null, 'ipburger' => $v['ipburger'] ?? null, 'admin_fee' => $v['admin_fee'] ?? null, 'proxy_fee' => $v['proxy_fee'] ?? null,
                    'seller_fee' => $v['seller_fee'] ?? null, 'proxy_orders' => $v['proxy_orders'] ?? null, 'other_deductible' => $v['other_deductible'] ?? null, 'va_share' => $v['va_share'] ?? null, 'owner_share' => $v['owner_share'] ?? null, 'net_pay' => $v['net_pay'] ?? null, 'va_total' => $v['va_total'] ?? null,
                    'owner_total' => $v['owner_total'] ?? null, 'overtime' => $v['overtime'] ?? null, 'pkr_expense' => $v['pkr_expense'] ?? null, 'final' => $v['final'] ?? null, 'raw' => json_encode($r['raw'], JSON_UNESCAPED_UNICODE), 'created_by' => $u->id ?? null, 'created_at' => now()]);
                $made++; if (! $r['copy']) { $months[$r['ym']] = true; $own++; if ($shop && $va) $match++; }
            }
        });
        foreach (array_keys($months) as $ym) self::history($ent, $ym, $u);
        Audit::log('pay_import_rows', 0, 'INSERT', ['file' => $fileName, 'rows' => $made, 'matched' => $match, 'months' => count($months)], null, $ent);
        return ['message' => "Old salary sheet loaded: $made rows of " . count($months) . " months, kept exactly (" . ($made - $own) . " rows of copy sheets kept too). $match rows matched to a shop and a person; " . ($own - $match) . ' wait for a choice.', 'rows' => $made, 'matched' => $match, 'months' => count($months)];
    }

    /** One month of the old sheet as a pay run (source IMPORT): one slip per matched person, his rows as lines, net = the sheet's Final. Built again after a match is chosen. */
    public static function history(int $ent, string $ym, ?object $u): void
    {
        $first = $ym . '-01';
        DB::transaction(function () use ($ent, $ym, $first, $u) {
            if (DB::table('pay_runs')->where('fk_id_ent', $ent)->where('period_month', $first)->where('source', 'CALC')->where('status', '<>', 'REPLACED')->exists()) return;      // a month worked out in the tool wins
            $old = DB::table('pay_runs')->where('fk_id_ent', $ent)->where('period_month', $first)->where('source', 'IMPORT')->pluck('id');
            DB::table('pay_slip_lines')->whereIn('fk_id_slip', DB::table('pay_slips')->whereIn('fk_id_run', $old)->pluck('id'))->delete(); DB::table('pay_slips')->whereIn('fk_id_run', $old)->delete(); DB::table('pay_runs')->whereIn('id', $old)->delete();
            $rows = DB::table('pay_import_rows')->where('fk_id_ent', $ent)->where('period_month', $first)->where('f_copy', 0)->whereNotNull('fk_id_account')->orderBy('row_no')->get(); if ($rows->isEmpty()) return;
            $pkr = DB::table('cat_currency')->where('currency_code', 'PKR')->exists() ? 'PKR' : Fx::base($ent);
            $run = (int) DB::table('pay_runs')->insertGetId(['fk_id_ent' => $ent, 'period_month' => $first, 'status' => 'APPROVED', 'version_no' => 1, 'source' => 'IMPORT', 'note' => 'From the old salary sheet', 'created_by' => $u->id ?? null, 'approved_by' => $u->id ?? null, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $n = 0; $tot = 0.0;
            foreach ($rows->groupBy('fk_id_account') as $person => $g) {
                $lines = []; $earn = 0.0; $ded = 0.0; $final = 0.0; $sheetFinal = 0.0; $carries = Payroll::carries((int) $person);      // the minus carried comes only from the sheet's own Final cells, never from a row whose Final is empty
                foreach ($g as $r) {
                    $label = $r->raw_name; $costs = array_sum(array_map(fn ($c) => (float) $r->$c, ['prime', 'ipburger', 'admin_fee', 'proxy_fee', 'other_deductible', 'seller_fee', 'proxy_orders']));
                    $share = (float) ($r->va_share ?? 0); $tot_pk = (float) ($r->va_total ?? 0);
                    $lines[] = ['fk_id_branch' => $r->fk_id_branch, 'item_code' => 'VA_SHARE', 'label' => mb_substr("$label · profit " . (float) $r->profit . ' × ' . (float) $r->va_pct . ' % = ' . round($share, 2) . ' − costs ' . round($costs, 2) . ' = ' . round((float) $r->net_pay, 2) . ' × ' . (float) $r->rate, 0, 160),
                        'amount' => round($tot_pk, 2), 'src_amount' => $r->net_pay !== null ? round((float) $r->net_pay, 2) : null, 'src_currency' => 'USD', 'rate' => $r->rate, 'source_table' => 'pay_import_rows', 'source_id' => $r->id];
                    if ((float) $r->overtime) $lines[] = ['fk_id_branch' => $r->fk_id_branch, 'item_code' => 'OVERTIME', 'label' => 'Overtime · ' . $label, 'amount' => round((float) $r->overtime, 2), 'source_table' => 'pay_import_rows', 'source_id' => $r->id];
                    if ((float) $r->pkr_expense) $lines[] = ['fk_id_branch' => $r->fk_id_branch, 'item_code' => 'PKR_EXPENSE', 'label' => 'Local expense · ' . $label, 'amount' => -round((float) $r->pkr_expense, 2), 'source_table' => 'pay_import_rows', 'source_id' => $r->id];
                    $final += (float) ($r->final ?? ($tot_pk + (float) $r->overtime - (float) $r->pkr_expense)); $sheetFinal += (float) ($r->final ?? 0);
                }
                foreach ($lines as $l) { if ($l['amount'] >= 0) $earn += $l['amount']; else $ded -= $l['amount']; }
                $warn = abs(round($earn - $ded, 2) - round($final, 2)) > 0.01 ? [json_encode(['The sheet\'s Final ' . round($final, 2) . ' differs from its own lines ' . round($earn - $ded, 2) . ' – the sheet\'s Final is kept.'])] : [];
                try { $gbp = $pkr === Fx::base($ent) ? $final : round($final * Fx::rate($pkr, date('Y-m-t', strtotime($first)), $ent), 2); } catch (\RuntimeException) { $gbp = null; }
                $id = (int) DB::table('pay_slips')->insertGetId(['fk_id_run' => $run, 'fk_id_ent' => $ent, 'fk_id_account' => (int) $person, 'period_month' => $first, 'pay_currency' => $pkr, 'earnings' => round($earn, 2), 'deductions' => round($ded, 2), 'net_pay' => max(0, round($final, 2)), 'net_pay_gbp' => $final > 0 ? $gbp : 0,
                    'carry_out' => $sheetFinal < 0 && $carries ? round(-$sheetFinal, 2) : 0, 'paid' => max(0, round($final, 2)), 'status' => 'PAID', 'source' => 'IMPORT',
                    'reason' => $sheetFinal < 0 ? 'Old sheet: minus ' . number_format(-$sheetFinal, 2) . ($carries ? ' owed by the person – taken from the next months unless forgiven' : ' – not carried: this person stopped before ' . date('Y', strtotime(Payroll::carryFrom())) . ', his account runs its own way') : 'From the old salary sheet', 'warnings' => $warn ? '[' . implode(',', $warn) . ']' : null, 'created_at' => now(), 'updated_at' => now()]);
                foreach ($lines as $l) DB::table('pay_slip_lines')->insert(['fk_id_slip' => $id] + $l);
                $n++; $tot += (float) $gbp;
            }
            DB::table('pay_runs')->where('id', $run)->update(['people' => $n, 'net_total' => round($tot, 2)]);
        });
    }

    /** Rows of the old sheet that wait for a shop or a person, grouped by their name (one choice fixes every month of that name). */
    public static function unmatched(): array
    {
        $ent = (int) Context::ent();
        return DB::table('pay_import_rows')->where('fk_id_ent', $ent)->where('f_copy', 0)->where('f_skip', 0)->where(fn ($w) => $w->whereNull('fk_id_branch')->orWhereNull('fk_id_account'))
            ->groupBy('raw_name', 'marketplace_word', 'va_name', 'holder_name', 'shop_no', 'shop_name')->orderBy('raw_name')
            ->get(['raw_name', 'marketplace_word', 'va_name', 'holder_name', 'shop_no', 'shop_name', DB::raw('COUNT(*) as months'), DB::raw('MAX(fk_id_branch) as shop'), DB::raw('MAX(fk_id_account) as person'), DB::raw('MIN(period_month) as first'), DB::raw('MAX(period_month) as last')])
            ->map(fn ($r) => (array) $r)->all();
    }

    /** The owner's choice for one name: shop and / or person for all its months; those months are built again. */
    public static function choose(string $rawName, ?int $shop, ?int $person, ?object $u): array
    {
        Perm::need($u, 'money.payrollApprove'); $ent = (int) Context::ent();
        $q = DB::table('pay_import_rows')->where('fk_id_ent', $ent)->where('raw_name', $rawName); if (! (clone $q)->exists()) throw new \InvalidArgumentException('Name not found in the old sheet.');
        $set = []; if ($shop) $set['fk_id_branch'] = $shop; if ($person) $set['fk_id_account'] = $person; if (! $set) throw new \InvalidArgumentException('Choose the shop or the person.');
        $months = (clone $q)->distinct()->pluck('period_month')->all(); (clone $q)->update($set);
        foreach ($months as $m) self::history($ent, substr((string) $m, 0, 7), $u);
        return ['message' => 'Saved for ' . count($months) . ' months of "' . $rawName . '".'];
    }

    /** A name in the old sheet that is not ours (closed shop of somebody else, a test row): it stops showing as a name to match; it can be brought back. */
    public static function skip(string $rawName, bool $skip, ?object $u): array
    {
        Perm::need($u, 'money.payrollApprove'); $ent = (int) Context::ent();
        $n = DB::table('pay_import_rows')->where('fk_id_ent', $ent)->where('raw_name', $rawName)->update(['f_skip' => $skip ? 1 : 0]);
        if (! $n) throw new \InvalidArgumentException('Name not found in the old sheet.');
        Audit::log('pay_import_rows', 0, 'UPDATE', ['raw_name' => $rawName, 'f_skip' => $skip ? 1 : 0], null, $ent);
        return ['message' => ($skip ? 'Set aside: "' : 'Brought back: "') . $rawName . '" (' . $n . ' rows).'];
    }

    /** Names set aside as not ours. */
    public static function skipped(): array
    {
        return DB::table('pay_import_rows')->where('fk_id_ent', (int) Context::ent())->where('f_skip', 1)->groupBy('raw_name')->orderBy('raw_name')->pluck('raw_name')->all();
    }

    /** A proposal for each waiting name (owner 22:49: "make the proposals, I OK them"): the shop by its number in the name, the person by the VA / holder name – only when exactly one fits. */
    public static function suggest(array $rows, array $shops, array $people): array
    {
        $norm = fn (string $s) => trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z ]+/', ' ', mb_strtolower($s))));
        foreach ($rows as &$r) { $r['sug_shop'] = null; $r['sug_person'] = null; $r['sug_why'] = [];
            if (! $r['shop'] && ($no = trim((string) $r['shop_no'])) !== '') { $hit = array_values(array_filter($shops, fn ($s) => preg_match('/^' . preg_quote($no, '/') . '\b/i', $s['name']) && (! $r['marketplace_word'] || stripos($s['name'], (string) $r['marketplace_word']) !== false || true)));
                if (count($hit) > 1 && $r['marketplace_word']) $hit = array_values(array_filter($hit, fn ($s) => stripos($s['name'], (string) $r['marketplace_word']) !== false)) ?: $hit;
                if (count($hit) === 1) { $r['sug_shop'] = $hit[0]['id']; $r['sug_why'][] = 'shop number ' . $no; } }
            if (! $r['shop'] && ! $r['sug_shop']) {      /* owner 19-12: shop names now carry the store, its number, the VA and the lead ("Store-119-VA-LEAD") – the pay name "Ebay Lead/VA" or "Etsy Lead/VA 202A-Store" finds the one shop whose name holds the most of its words */
                $mw = mb_strtolower((string) ($r['marketplace_word'] ?? '')); $words = array_values(array_unique(array_filter(explode(' ', $norm((string) ($r['raw_name'] ?? ''))), fn ($t) => mb_strlen($t) >= 3 && $t !== $mw && ! in_array($t, ['office', 'team', 'the', 'and', 'store', 'shop', 'ltd'], true))));
                $best = []; $top = 0;
                foreach ($shops as $s) { $label = ' ' . $norm($s['name']) . ' '; if ($mw !== '' && stripos($s['name'], $mw) === false) continue;
                    $hits = array_values(array_filter($words, fn ($t) => str_contains($label, ' ' . $t . ' ') || (mb_strlen($t) >= 5 && str_contains($label, $t)))); $n = count($hits);
                    if ($n > $top) { $top = $n; $best = [[$s, $hits]]; } elseif ($n === $top && $n) $best[] = [$s, $hits]; }
                if ($top >= 2 && count($best) === 1) { $r['sug_shop'] = $best[0][0]['id']; $r['sug_why'][] = 'shop name holds ' . implode(' + ', $best[0][1]); } }
            foreach (['va_name' => 'VA', 'holder_name' => 'holder'] as $k => $w) { if ($r['person'] || $r['sug_person'] || trim((string) $r[$k]) === '') continue; $want = $norm((string) $r[$k]); if (mb_strlen($want) < 3) continue;
                $hit = array_values(array_filter($people, function ($p) use ($want, $norm) { $n = $norm(preg_replace('/^.*? - /', '', $p['name'])); if ($n === '') return false; $first = explode(' ', $n)[0]; return $n === $want || $first === $want || str_starts_with($n, $want . ' '); }));
                if (count($hit) === 1) { $r['sug_person'] = $hit[0]['id']; $r['sug_why'][] = $w . ' name ' . $r[$k]; } }
            $r['sug_why'] = implode(', ', $r['sug_why']); } unset($r);
        return $rows;
    }
}
