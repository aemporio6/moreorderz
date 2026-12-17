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

    /** Shop and person for a row name: shop by its number (or name), VA by first name – the newest unique match. */
    public static function match(int $ent, array $p): array
    {
        $shop = null;
        if ($p['shop_no']) $shop = DB::table('t_branches')->where('fk_id_ent', $ent)->where('shop_no', $p['shop_no'])->value('id');
        if (! $shop && $p['shop_name']) { $c = DB::table('t_branches')->where('fk_id_ent', $ent)->where('shop_name', 'like', '%' . $p['shop_name'] . '%')->pluck('id'); if ($c->count() === 1) $shop = $c->first(); }
        $va = null;
        if ($p['va']) { $c = DB::table('t_account')->where('fk_id_ent', $ent)->where(fn ($w) => $w->where('first_name', $p['va'])->orWhere(DB::raw("TRIM(CONCAT_WS(' ', first_name, sur_name))"), $p['va']))->pluck('id'); if ($c->count() === 1) $va = $c->first(); }
        return [$shop ? (int) $shop : null, $va ? (int) $va : null];
    }

    /** Load the workbook: rows kept exactly; matched; each month a pay run from the old sheet. A second load of the same file changes nothing. */
    public static function load(string $path, string $fileName, ?object $u): array
    {
        Perm::need($u, 'money.payrollApprove'); $ent = (int) Context::ent(); $rows = self::read($path);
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
                $lines = []; $earn = 0.0; $ded = 0.0; $final = 0.0;
                foreach ($g as $r) {
                    $label = $r->raw_name; $costs = array_sum(array_map(fn ($c) => (float) $r->$c, ['prime', 'ipburger', 'admin_fee', 'proxy_fee', 'other_deductible', 'seller_fee', 'proxy_orders']));
                    $share = (float) ($r->va_share ?? 0); $tot_pk = (float) ($r->va_total ?? 0);
                    $lines[] = ['fk_id_branch' => $r->fk_id_branch, 'item_code' => 'VA_SHARE', 'label' => mb_substr("$label · profit " . (float) $r->profit . ' × ' . (float) $r->va_pct . ' % = ' . round($share, 2) . ' − costs ' . round($costs, 2) . ' = ' . round((float) $r->net_pay, 2) . ' × ' . (float) $r->rate, 0, 160),
                        'amount' => round($tot_pk, 2), 'src_amount' => $r->net_pay !== null ? round((float) $r->net_pay, 2) : null, 'src_currency' => 'USD', 'rate' => $r->rate, 'source_table' => 'pay_import_rows', 'source_id' => $r->id];
                    if ((float) $r->overtime) $lines[] = ['fk_id_branch' => $r->fk_id_branch, 'item_code' => 'OVERTIME', 'label' => 'Overtime · ' . $label, 'amount' => round((float) $r->overtime, 2), 'source_table' => 'pay_import_rows', 'source_id' => $r->id];
                    if ((float) $r->pkr_expense) $lines[] = ['fk_id_branch' => $r->fk_id_branch, 'item_code' => 'PKR_EXPENSE', 'label' => 'Local expense · ' . $label, 'amount' => -round((float) $r->pkr_expense, 2), 'source_table' => 'pay_import_rows', 'source_id' => $r->id];
                    $final += (float) ($r->final ?? ($tot_pk + (float) $r->overtime - (float) $r->pkr_expense));
                }
                foreach ($lines as $l) { if ($l['amount'] >= 0) $earn += $l['amount']; else $ded -= $l['amount']; }
                $warn = abs(round($earn - $ded, 2) - round($final, 2)) > 0.01 ? [json_encode(['The sheet\'s Final ' . round($final, 2) . ' differs from its own lines ' . round($earn - $ded, 2) . ' – the sheet\'s Final is kept.'])] : [];
                try { $gbp = $pkr === Fx::base($ent) ? $final : round($final * Fx::rate($pkr, date('Y-m-t', strtotime($first)), $ent), 2); } catch (\RuntimeException) { $gbp = null; }
                $id = (int) DB::table('pay_slips')->insertGetId(['fk_id_run' => $run, 'fk_id_ent' => $ent, 'fk_id_account' => (int) $person, 'period_month' => $first, 'pay_currency' => $pkr, 'earnings' => round($earn, 2), 'deductions' => round($ded, 2), 'net_pay' => round($final, 2), 'net_pay_gbp' => $gbp,
                    'paid' => max(0, round($final, 2)), 'status' => 'PAID', 'source' => 'IMPORT', 'reason' => 'From the old salary sheet', 'warnings' => $warn ? '[' . implode(',', $warn) . ']' : null, 'created_at' => now(), 'updated_at' => now()]);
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
        return DB::table('pay_import_rows')->where('fk_id_ent', $ent)->where('f_copy', 0)->where(fn ($w) => $w->whereNull('fk_id_branch')->orWhereNull('fk_id_account'))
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
}
