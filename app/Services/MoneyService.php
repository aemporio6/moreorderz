<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Money: bank accounts, bank statement import, matching, expenses.
 * Rule of the ledger: a bank line never posts by itself. What it is matched to posts (supplier payment, expense, payout, transfer…).
 * So for every bank account: ledger balance of 1000 (that account) = opening + all statement lines, once every line is matched.
 */
class MoneyService
{
    /** Category → ledger account. Anything not listed: money out → 6000 operating expenses, money in → 4100 other income. */
    public const ACCOUNTS = [
        'SALES_PAYOUT' => '1100', 'REFUND_RECEIVED' => '5400', 'CAPITAL_IN' => '2150', 'WITHDRAWAL' => '2100', 'STOCK_LOSS' => '5500', 'IMPORT_FREIGHT' => '1210', 'IMPORT_DUTY' => '1210',
        'DUTY_VAT' => '1400', 'VA_SHARE_PAYOUT' => '2300', 'SALARY_VA' => '6100', 'SALARIES_OTHER' => '6100', 'HMRC_VAT' => '2200', 'HMRC_PAYE' => '6100', 'ADS_EXTERNAL' => '5300', 'PPC' => '5300',
        'POSTAGE' => '5200', 'PACKAGING' => '5200', 'FREIGHT' => '5200', 'BANK_FEES' => '6200', 'LOAN_IN' => '2400', 'LOAN_OUT' => '2400', 'OTHER_IN' => '4100', 'SUPPLIER_REFUND' => '1300',
        'PLATFORM_FEE' => '5100', 'INTERCOMPANY_IN' => '1150', 'INTERCOMPANY_OUT' => '1150', 'INVOICE_RECEIPT' => '1150', 'INVOICE_PAYMENT' => '2100',
    ];
    private const NOT_BY_HAND = ['SUPPLIER_PAYMENT' => 'Enter the payment on the purchase order (Buying); the bank line is then matched to it.', 'SPLIT' => 'Split lines come in a later step.',
        'OWN_TRANSFER_IN' => 'Use "Transfer between own accounts".', 'OWN_TRANSFER_OUT' => 'Use "Transfer between own accounts".'];

    public static function accountFor(string $category): string
    {
        if (isset(self::ACCOUNTS[$category])) return self::ACCOUNTS[$category];
        $c = DB::table('fin_categories')->where('code', $category)->where('f_active', 1)->first() ?? throw new \InvalidArgumentException('Choose a category from the list.');
        return $c->direction === 'IN' ? '4100' : '6000';
    }

    private static function bank(int $ent, int $id): object
    {
        $b = DB::table('fin_bank_accounts')->where('id', $id)->where('company_id', $ent)->first() ?? throw new \InvalidArgumentException('Choose a bank account of this company.');
        $mine = Perm::banks(\Illuminate\Support\Facades\Auth::user()); if ($mine !== null && ! in_array($id, $mine, true)) throw new \InvalidArgumentException('This bank account is not on your access.');      // Phase 13.1
        return $b;
    }

    // ───────────── bank accounts ─────────────

    public static function createBank(int $ent, array $d): int
    {
        return DB::transaction(function () use ($ent, $d) {
            $open = round((float) ($d['opening_balance'] ?? 0), 2); $date = $d['opening_date'] ?? date('Y-m-d'); $cur = strtoupper($d['currency'] ?? Fx::base($ent));
            $id = DB::table('fin_bank_accounts')->insertGetId(['company_id' => $ent, 'bank_name' => $d['bank_name'], 'account_label' => $d['account_label'], 'currency' => $cur, 'opening_balance' => $open, 'opening_date' => $date, 'is_active' => 1, 'account_kind' => ($d['account_kind'] ?? 'BANK') === 'PROVIDER' ? 'PROVIDER' : 'BANK']);
            self::postOpening((object) ['id' => $id, 'company_id' => $ent, 'opening_balance' => $open, 'opening_date' => $date, 'currency' => $cur, 'account_label' => $d['account_label']]);
            Audit::log('fin_bank_accounts', $id, 'INSERT', ['label' => $d['account_label'], 'opening' => $open], null, $ent);
            return $id;
        });
    }

    /** The opening balance of an account in the books (nothing for zero). */
    public static function postOpening(object $b): void
    {
        $ent = (int) $b->company_id; $open = round((float) $b->opening_balance, 2); if ($open == 0.0) return; $date = (string) ($b->opening_date ?: date('Y-m-d')); $cur = $b->currency ?: Fx::base($ent);
        $base = round(abs($open) * Fx::rate($cur, $date, $ent), 2); $side = $open > 0 ? ['debit', 'credit'] : ['credit', 'debit'];
        Ledger::post($ent, $date, 'OPENING_BANK', (int) $b->id, [['account' => '1000', $side[0] => $base, 'ref_id' => (int) $b->id, 'amount_cur' => $open], ['account' => '3000', $side[1] => $base]], ['memo' => "Opening balance {$b->account_label}", 'currency' => $cur]);
    }

    /** One row per account: balance by the books, balance by the statement lines, and what is still unmatched. */
    public static function banks(int $ent): array
    {
        $mine = Perm::banks(\Illuminate\Support\Facades\Auth::user());      // Phase 13.1: only his bank accounts
        return DB::table('fin_bank_accounts')->where('company_id', $ent)->when($mine !== null, fn ($q) => $q->whereIn('id', $mine))->orderBy('id')->get()->map(function ($b) use ($ent) {
            // lines set aside are not counted: they are money that is already inside the opening balance
            $t = DB::table('fin_bank_transactions')->where('bank_account_id', $b->id)->where('match_status', '<>', 'IGNORED')->selectRaw("COALESCE(SUM(amount),0) s, COALESCE(SUM(amount_gbp),0) g, COUNT(*) n, COALESCE(SUM(match_status = 'UNMATCHED'),0) u, COALESCE(SUM(IF(match_status = 'UNMATCHED', amount_gbp, 0)),0) ug, MAX(txn_date) last")->first();
            $openBase = round((float) $b->opening_balance * ((float) $b->opening_balance != 0.0 ? Fx::rate($b->currency ?: Fx::base($ent), $b->opening_date ?: date('Y-m-d'), $ent) : 1), 2);
            $books = Ledger::balance($ent, '1000', null, (int) $b->id); $stmt = round($openBase + (float) $t->g, 2);
            // booked in the tool but not seen on a bank line yet: supplier payments and hand-entered expenses without a bank line
            $pending = (float) DB::table('gl_lines as l')->join('gl_journals as j', 'j.id', '=', 'l.journal_id')->join('gl_accounts as a', 'a.id', '=', 'l.account_id')->where('j.fk_id_ent', $ent)->where('a.code', '1000')->where('l.ref_id', $b->id)
                ->where(fn ($w) => $w->where(fn ($x) => $x->where('j.source_type', 'PAYMENT')->whereIn('j.source_id', DB::table('t_src_payments')->where('fk_id_ent', $ent)->whereNull('fk_id_bank_line')->select('id')))
                    ->orWhere(fn ($x) => $x->where('j.source_type', 'EXPENSE')->whereIn('j.source_id', DB::table('fin_expenses')->where('fk_id_ent', $ent)->whereNull('fk_id_bank_line')->select('id'))))
                ->selectRaw('COALESCE(SUM(l.debit - l.credit),0) v')->value('v');
            $diff = round($stmt - $books, 2);
            return ['id' => $b->id, 'kind' => $b->account_kind ?? 'BANK', 'bank_name' => $b->bank_name, 'label' => $b->account_label, 'currency' => $b->currency, 'active' => (int) $b->is_active, 'statement_balance' => round((float) $b->opening_balance + (float) $t->s, 2),
                'statement_base' => $stmt, 'books_base' => $books, 'difference' => $diff, 'unmatched' => (int) $t->u, 'unmatched_base' => round((float) $t->ug, 2), 'not_on_bank_yet' => round($pending, 2), 'lines' => (int) $t->n, 'last_line' => $t->last,
                'unexplained' => round($diff - (float) $t->ug + $pending, 2), 'explained' => abs(round($diff - (float) $t->ug + $pending, 2)) < 0.005];   // bank − books = lines not matched − things booked but not on the bank yet
        })->map(fn ($r) => Perm::opt(\Illuminate\Support\Facades\Auth::user(), 'bank.balance', '1') === '1' ? $r : array_merge($r, array_fill_keys(['statement_balance', 'statement_base', 'books_base', 'difference', 'unmatched_base', 'not_on_bank_yet', 'unexplained'], null), ['balance_hidden' => true]))->all();      // Phase 13.1b: balance not for him
    }

    // ───────────── statement import ─────────────

    /** Read a bank CSV by its profile. Lines already loaded are skipped (bank's own id, or date + amount + text + position among equals). */
    /** A bank file from Excel (.xlsx / .xls): the first sheet becomes the same text as a CSV download, dates as Excel day numbers (read above). */
    public static function excelToCsv(string $path): string
    {
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path)->setReadDataOnly(true)->load($path)->getSheet(0);
        $h = fopen('php://memory', 'r+');
        foreach ($sheet->toArray(null, true, false, false) as $row) if (array_filter($row, fn ($v) => $v !== null && $v !== '')) fputcsv($h, array_map(fn ($v) => is_float($v) ? rtrim(rtrim(sprintf('%.6F', $v), '0'), '.') : (string) $v, $row), ',', '"', '');
        rewind($h); $out = stream_get_contents($h); fclose($h);
        return $out;
    }

    /** Load a bank file with a layout. The rows are read by BankImportCheck (R-FIN-24), the same reading the dry run shows. */
    public static function importStatement(int $ent, int $bankId, int $profileId, string $csv, string $fileName = 'statement.csv'): array
    {
        $bank = self::bank($ent, $bankId);
        $p = DB::table('bank_statement_profiles')->where('id', $profileId)->whereIn('fk_id_ent', [0, $ent])->first() ?? throw new \InvalidArgumentException('Choose the layout of this bank file.');
        [$items, , $hash] = BankImportCheck::classify($ent, $bank, $p, $csv);
        return DB::transaction(function () use ($ent, $bank, $items, $hash, $fileName) {
            $new = 0; $dup = 0; $errors = []; $from = null; $to = null;
            $batch = DB::table('fin_import_batches')->insertGetId(['report_type' => 'BANK_STATEMENT', 'company_id' => $ent, 'bank_account_id' => $bank->id, 'file_name' => mb_substr($fileName, 0, 200), 'file_hash' => $hash, 'imported_by' => Context::userId(), 'imported_at' => now()]);
            foreach ($items as [$line, $status, $msg, $row]) {
                if ($status === 'ERROR') { $errors[] = $msg; continue; }
                if ($status === 'DUPLICATE' || DB::table('fin_bank_transactions')->where('bank_account_id', $bank->id)->where('bank_txn_id', $row['bank_txn_id'])->exists()) { $dup++; continue; }
                DB::table('fin_bank_transactions')->insert($row + ['batch_id' => $batch, 'bank_account_id' => $bank->id, 'company_id' => $ent, 'amount_gbp' => Fx::toBase($row['amount'], $row['currency'], $row['txn_date'], $ent), 'match_status' => 'UNMATCHED']);
                $new++; $from = $from === null || $row['txn_date'] < $from ? $row['txn_date'] : $from; $to = $to === null || $row['txn_date'] > $to ? $row['txn_date'] : $to;
            }
            DB::table('fin_import_batches')->where('id', $batch)->update(['rows_total' => $new + $dup + count($errors), 'rows_new' => $new, 'rows_duplicate' => $dup, 'rows_error' => count($errors), 'period_from' => $from, 'period_to' => $to]);
            $matched = self::autoMatch($ent, (int) $bank->id);
            TaskEngine::close('FIN_BANK_STALE', [$bank->id], 'New bank lines loaded');
            return ['batch' => $batch, 'new' => $new, 'duplicates' => $dup, 'errors' => $errors, 'matched' => $matched, 'from' => $from, 'to' => $to];
        });
    }

    // ───────────── matching ─────────────

    private static function link(object $l, string $type, int $id, string $rule, string $status = 'AUTO'): void
    {
        DB::table('fin_bank_transactions')->where('id', $l->id)->update(['matched_to_type' => $type, 'matched_to_id' => $id, 'match_status' => $status, 'match_rule' => $rule, 'matched_by' => Context::userId(), 'matched_at' => now()]);
        TaskEngine::close('FIN_BANK_UNMATCHED', [$l->id], 'Line matched');
        EventBus::fire('BANK_LINE_MATCHED', 'fin_bank_transactions', $l->id, ['to' => $type, 'id' => $id, 'rule' => $rule], (int) $l->company_id);
        if ($status !== 'AUTO') foreach (['bank', 'payout'] as $ar) Confidence::byHand((int) $l->company_id, $ar, 'line:' . $l->id, Context::userId());      // THE BIG PLAN 3.1: a person matched it
    }

    /** Match what can only mean one thing: same amount, close date, same account, exactly one candidate. Two candidates → left for a person. */
    public static function autoMatch(int $ent, int $bankId): int
    {
        $n = 0; $dSup = FinanceSettings::int($ent, 'match_supplier_days'); $dPay = FinanceSettings::int($ent, 'match_payout_days');      // R-FIN-6 one place for the finance settings
        $near = fn ($q, string $col, string $date, int $days) => $q->whereBetween($col, [date('Y-m-d', strtotime("$date -$days day")), date('Y-m-d', strtotime("$date +$days day"))]);
        foreach (DB::table('fin_bank_transactions')->where('bank_account_id', $bankId)->where('company_id', $ent)->where('match_status', 'UNMATCHED')->orderBy('txn_date')->orderBy('id')->get() as $l) {
            $amt = round((float) $l->amount, 2);
            if ($amt < 0) {
                $pays = $near(DB::table('t_src_payments as p')->join('gl_journals as j', fn ($j) => $j->on('j.source_id', '=', 'p.id')->where('j.source_type', 'PAYMENT')->whereNull('j.reverses_id')->whereNull('j.reversed_by_id'))
                    ->join('gl_lines as gl', 'gl.journal_id', '=', 'j.id')->join('gl_accounts as a', fn ($j) => $j->on('a.id', '=', 'gl.account_id')->where('a.code', '1000'))
                    ->where('p.fk_id_ent', $ent)->where('p.f_active', 1)->whereNull('p.fk_id_bank_line')->where('gl.ref_id', $bankId)->where(fn ($w) => $w->where('gl.amount_cur', $amt)->orWhere('gl.credit', abs((float) $l->amount_gbp))), 'p.payment_date', $l->txn_date, $dSup)->distinct()->pluck('p.id');
                if ($pays->count() === 1) { DB::table('t_src_payments')->where('id', $pays[0])->update(['fk_id_bank_line' => $l->id]); self::link($l, 'PAYMENT', (int) $pays[0], 'M2'); $n++; continue; }
                if ($pays->count() === 0) {      /* R-B_SOURCING-57: a typed BANK payment in another currency is matched on its base amount within match_supplier_pct – the existing payment first, never a new one, never a credit note */
                    $base = abs((float) $l->amount_gbp) ?: abs($amt); $pct = FinanceSettings::num($ent, 'match_supplier_pct');
                    $fx = $near(DB::table('t_src_payments as p')->join('gl_journals as j', fn ($j) => $j->on('j.source_id', '=', 'p.id')->where('j.source_type', 'PAYMENT')->whereNull('j.reverses_id')->whereNull('j.reversed_by_id'))
                        ->join('gl_lines as gl', 'gl.journal_id', '=', 'j.id')->join('gl_accounts as a', fn ($j) => $j->on('a.id', '=', 'gl.account_id')->where('a.code', '1000'))
                        ->where('p.fk_id_ent', $ent)->where('p.f_active', 1)->where('p.status', 'PAID')->where('p.paid_via', 'BANK')->whereNull('p.fk_id_bank_line')->where('gl.ref_id', $bankId)->where('p.base_amount', '>', 0)
                        ->whereRaw('ABS(p.base_amount - ?) <= p.base_amount * ? / 100', [$base, $pct]), 'p.payment_date', $l->txn_date, $dSup)->distinct()->pluck('p.id');
                    if ($pct > 0 && $fx->count() === 1) { DB::table('t_src_payments')->where('id', $fx[0])->update(['fk_id_bank_line' => $l->id]); self::link($l, 'PAYMENT', (int) $fx[0], 'M2%'); $n++; continue; }
                }
                $exp = $near(DB::table('fin_expenses')->where('fk_id_ent', $ent)->where('f_active', 1)->whereNull('fk_id_bank_line')->where('fk_id_paid_from', $bankId)->where('amount', abs($amt)), 'd_expense', $l->txn_date, $dSup)->pluck('id');
                if ($exp->count() === 1) { DB::table('fin_expenses')->where('id', $exp[0])->update(['fk_id_bank_line' => $l->id]); self::link($l, 'EXPENSE', (int) $exp[0], 'M3'); $n++; continue; }
            } else {
                $c = SettlementService::payoutCandidates($ent, $amt, (string) $l->currency, $l->txn_date, $dPay);
                if (count($c) > 1) { $same = array_values(array_filter($c, fn ($x) => $x->pay_date === $l->txn_date)); if (count($same) === 1) $c = $same; }   // several payouts of the same amount: the one dated the same day
                if (count($c) === 1) { $first = SettlementService::paid($ent, (int) $c[0]->fk_id_branch, (string) $c[0]->pay_key, $l); self::link($l, 'PAYOUT', $first, 'M1'); $n++; continue; }
            }
            if ($amt < 0 && BankMatch::withdrawal($ent, $l)) { $n++; continue; }      // R-FIN-27 M3W partner withdrawal
            if ($amt > 0 && BankMatch::capitalCall($ent, $l)) { $n++; continue; }      // R-FIN-27 MC capital call
            if (BankMatch::invoice($ent, $l)) { $n++; continue; }      // R-FIN-70 M6 invoice receipt / payment
            if ($amt < 0 && BankMatch::sum($ent, $l, $dSup)) { $n++; continue; }      // R-FIN-70 sum matching: several open payables of one payee
            if (BankMatch::providerProfile($ent, $l)) { $n++; continue; }      // R-FIN-72 fee buckets and payouts of the provider profile
            if (BankMatch::providerFee($ent, $l)) { $n++; continue; }      // R-FIN-70 payment-provider profile: fee lines
            if (BankMatch::intercompany($ent, $l)) { $n++; continue; }      // R-FIN-27 M4 inter-company, last
        }
        self::noteConfidence($ent, $bankId, $dSup, $dPay);      // THE BIG PLAN 3.1
        return $n;
    }

    /** The rule of each automatic bank match → its confidence (one candidate only = sure; the rules with a tolerance a little less). */
    public const MATCH_SCORE = ['M1' => 95, 'M2' => 95, 'M3' => 95, 'M2%' => 90, 'M3W' => 92, 'MC' => 92, 'M6' => 92, 'SUM' => 90, 'M3S' => 90, 'M4' => 92, 'MPB' => 92, 'MPF' => 92];

    /**
     * THE BIG PLAN 3.1: every line of this bank account after the matching – matched by itself (sure, with its rule), or left:
     * several booked payments / payouts of the same amount → the closest by date is SUGGESTED (one press); nothing of this amount → ASKED.
     */
    public static function noteConfidence(int $ent, int $bankId, int $dSup, int $dPay): void
    {
        try {
            foreach (DB::table('fin_bank_transactions')->where('bank_account_id', $bankId)->where('company_id', $ent)->where('match_status', 'AUTO')->where('matched_at', '>=', now()->subMinutes(10))->get() as $l)
                Confidence::note($ent, (float) $l->amount > 0 ? 'payout' : 'bank', 'line:' . $l->id, self::MATCH_SCORE[$l->match_rule] ?? 90, 'Bank ' . $l->txn_date . ' ' . number_format((float) $l->amount, 2) . ' ' . $l->currency . ' – ' . mb_substr((string) $l->description, 0, 60),
                    'matched by itself (rule ' . $l->match_rule . ': one booked record of this amount and date)', 'fin_bank_transactions', (int) $l->id);
            foreach (DB::table('fin_bank_transactions')->where('bank_account_id', $bankId)->where('company_id', $ent)->where('match_status', 'UNMATCHED')->orderByDesc('txn_date')->limit(300)->get() as $l) {
                $amt = round((float) $l->amount, 2); $title = 'Bank ' . $l->txn_date . ' ' . number_format($amt, 2) . ' ' . $l->currency . ' – ' . mb_substr((string) $l->description, 0, 60);
                $from = fn (int $d) => date('Y-m-d', strtotime($l->txn_date . " -$d day")); $to = fn (int $d) => date('Y-m-d', strtotime($l->txn_date . " +$d day"));
                if ($amt < 0) {
                    $pays = DB::table('t_src_payments')->where('fk_id_ent', $ent)->where('f_active', 1)->whereNull('fk_id_bank_line')->where('paid_via', 'BANK')->whereBetween('payment_date', [$from($dSup), $to($dSup)])
                        ->where(fn ($w) => $w->where('base_amount', abs((float) $l->amount_gbp))->orWhere('payment_amount', abs($amt)))->orderByRaw('ABS(DATEDIFF(payment_date, ?))', [$l->txn_date])->get(['id', 'payment_code', 'payment_date']);
                    if ($pays->count() > 1) { Confidence::note($ent, 'bank', 'line:' . $l->id, 70, $title, $pays->count() . ' booked supplier payments of this amount – the closest by date is ' . ($pays[0]->payment_code ?: '#' . $pays[0]->id) . ' (' . $pays[0]->payment_date . ')', 'fin_bank_transactions', (int) $l->id, ['type' => 'PAYMENT', 'id' => (int) $pays[0]->id]); continue; }
                } else {
                    $c = SettlementService::payoutCandidates($ent, $amt, (string) $l->currency, $l->txn_date, $dPay);
                    if (count($c) > 1) { usort($c, fn ($a, $b) => abs(strtotime($a->pay_date) - strtotime($l->txn_date)) <=> abs(strtotime($b->pay_date) - strtotime($l->txn_date)));
                        Confidence::note($ent, 'payout', 'line:' . $l->id, 70, $title, count($c) . ' marketplace payouts of this amount – the closest by date is ' . $c[0]->pay_key . ' (' . $c[0]->pay_date . ')', 'fin_bank_transactions', (int) $l->id, ['type' => 'PAYOUT', 'branch' => (int) $c[0]->fk_id_branch, 'pay_key' => (string) $c[0]->pay_key]); continue; }
                }
                Confidence::note($ent, $amt > 0 ? 'payout' : 'bank', 'line:' . $l->id, 0, $title, 'no booked record of this amount near this date – say what it is on Bank', 'fin_bank_transactions', (int) $l->id);
            }
        } catch (\Throwable $e) { report($e); }
    }

    /** THE BIG PLAN 3.1: a suggested match accepted – the bank line is linked to the payment / expense already booked (nothing new is booked). */
    public static function linkExisting(int $ent, int $lineId, string $type, int $id): void
    {
        DB::transaction(function () use ($ent, $lineId, $type, $id) {
            $l = DB::table('fin_bank_transactions')->where('id', $lineId)->where('company_id', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Bank line not found.');
            if ($l->match_status !== 'UNMATCHED') throw new \InvalidArgumentException('This line is already matched.');
            $t = $type === 'PAYMENT' ? 't_src_payments' : 'fin_expenses';
            $n = DB::table($t)->where('id', $id)->where('fk_id_ent', $ent)->whereNull('fk_id_bank_line')->update(['fk_id_bank_line' => $l->id]);
            if (! $n) throw new \InvalidArgumentException('That ' . strtolower($type) . ' is already on another bank line.');
            self::link($l, $type, $id, 'SUGGESTED', 'MANUAL');
        });
    }

    /**
     * A person says what an unmatched line is. $d: category, branch (shop, for shop accounts), party, note, vat_amount.
     * Money-out categories that are costs also make an expense record.
     */
    /** R-B_SOURCING-63 an import freight / duty bank line becomes a PAID cost row of its cycle (freight cost or customs duty), so the landed cost moves it from 1210 into stock value. */
    private static function importCost(int $ent, object $l, string $code, array $d, float $base): void
    {
        $cyc = (int) $d['cycle']; $cur = self::currencyId($l->currency, $ent); $amt = abs((float) $l->amount); $rate = $amt > 0 ? round($base / $amt, 6) : 1;
        $common = ['fk_id_ent' => $ent, 'fk_id_cycle' => $cyc, 'fk_id_shipment' => $d['shipment'] ?? null, 'fk_id_currency' => $cur, 'exchange_rate' => $rate, 'base_amount' => $base, 'pay_status' => 'PAID', 'paid_date' => $l->txn_date,
            'fk_id_bank_line' => $l->id, 'paid_base_amount' => $base, 'f_active' => 1, 'created_by' => Context::userId(), 'created_at' => now()];
        if ($code === 'IMPORT_FREIGHT') DB::table('t_src_freight_costs')->insert(RecordService::fillNotNull('t_src_freight_costs', $common + ['freight_code' => Numbering::next('FRT', $ent, (string) $l->txn_date), 'cost_type' => 'Freight', 'amount' => $amt, 'cost_date' => $l->txn_date, 'notes' => mb_substr('Bank line · ' . $l->description, 0, 250)]));
        else DB::table('t_src_customs')->insert(RecordService::fillNotNull('t_src_customs', $common + ['customs_code' => Numbering::next('CUS', $ent, (string) $l->txn_date), 'duty_amount' => $amt, 'import_vat' => 0, 'status' => 'CLEARED', 'clearance_date' => $l->txn_date]));
    }

    public static function categorise(int $ent, int $lineId, array $d): array
    {
        return DB::transaction(function () use ($ent, $lineId, $d) {
            $l = DB::table('fin_bank_transactions')->where('id', $lineId)->where('company_id', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Bank line not found.');
            if ($l->match_status !== 'UNMATCHED') throw new \InvalidArgumentException('This line is already matched. Undo the match first.');
            $cat = DB::table('fin_categories')->where('code', $d['category'] ?? '')->where('f_active', 1)->first() ?? throw new \InvalidArgumentException('Choose a category from the list.');
            if (isset(self::NOT_BY_HAND[$cat->code])) throw new \InvalidArgumentException(self::NOT_BY_HAND[$cat->code]);
            $in = (float) $l->amount > 0;
            if ($cat->direction !== 'BOTH' && ($cat->direction === 'IN') !== $in) throw new \InvalidArgumentException("\"{$cat->name}\" is for money " . ($cat->direction === 'IN' ? 'in' : 'out') . ', this line is money ' . ($in ? 'in' : 'out') . '.');
            if (in_array($cat->code, ['IMPORT_FREIGHT', 'IMPORT_DUTY'], true) && ! DB::table('t_src_cycles')->where('id', (int) ($d['cycle'] ?? 0))->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose the purchase cycle this import cost belongs to – it goes into the landed cost of its products.');
            $acc = self::accountFor($cat->code);
            if ($cat->code === 'SALARY_VA' && ! $in && (int) ($d['party'] ?? 0) && Payroll::accrued($ent, (int) $d['party'])) $acc = '2300';      // the pay was put in the books at approval: the bank pays the payable, not a second cost
            $sub = DB::table('gl_accounts')->where('code', $acc)->value('sub_ledger'); $base = abs((float) $l->amount_gbp); $ref = null; $noRef = false;
            if ($sub === 'SHOP') { $ref = (int) ($d['branch'] ?? 0); if (! $ref || ! DB::table('t_branches')->where('id', $ref)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose the shop this money belongs to.'); }
            elseif ($sub === 'PARTY') { $ref = (int) ($d['party'] ?? 0) ?: null; $noRef = $ref === null; }
            $memo = $cat->name . ' · ' . mb_substr((string) $l->description, 0, 80);
            $isCost = ! $in && in_array($cat->profit_role, ['FIXED', 'VARIABLE', 'COGS'], true); $expId = null;
            if ($isCost) {
                $expId = DB::table('fin_expenses')->insertGetId(['fk_id_ent' => $ent, 'd_expense' => $l->txn_date, 'category_code' => $cat->code, 'fk_id_branch' => $d['branch'] ?? null, 'amount' => abs((float) $l->amount), 'fk_id_currency' => self::currencyId($l->currency, $ent),
                    'exchange_rate' => (float) $l->amount != 0.0 ? round($base / abs((float) $l->amount), 6) : 1, 'amount_gbp' => $base, 'vat_amount' => $d['vat_amount'] ?? null, 'fk_id_paid_from' => $l->bank_account_id, 'fk_id_bank_line' => $l->id,
                    'source' => 'BANK', 'note' => $d['note'] ?? mb_substr((string) $l->description, 0, 200), 'f_active' => 1, 'created_by' => Context::userId(), 'created_at' => now()]);
            }
            $bankLine = ['account' => '1000', $in ? 'debit' : 'credit' => $base, 'ref_id' => (int) $l->bank_account_id, 'amount_cur' => (float) $l->amount];
            $vat = $isCost && VatCompany::cost($ent, (int) ($d['branch'] ?? 0) ?: null, (int) $l->bank_account_id, (string) $l->txn_date) ? round(min((float) ($d['vat_amount'] ?? 0), abs((float) $l->amount)) * ((float) $l->amount != 0.0 ? $base / abs((float) $l->amount) : 1), 2) : 0.0;
            $other = [['account' => $acc, $in ? 'credit' : 'debit' => round($base - $vat, 2), 'ref_id' => $ref]]; if ($vat > 0) $other[] = ['account' => '1400', 'debit' => $vat, 'memo' => 'VAT to claim back'] + VatCompany::tag($ent, (int) ($d['branch'] ?? 0) ?: null, (int) $l->bank_account_id);
            Ledger::post($ent, $l->txn_date, $isCost ? 'EXPENSE' : 'BANK_LINE', $isCost ? $expId : (int) $l->id, [$bankLine, ...$other], ['memo' => $memo, 'currency' => $l->currency, 'allow_no_ref' => $noRef]);
            DB::table('fin_bank_transactions')->where('id', $l->id)->update(['category_code' => $cat->code, 'branch_id' => $d['branch'] ?? null]);
            if (in_array($cat->code, ['IMPORT_FREIGHT', 'IMPORT_DUTY'], true)) self::importCost($ent, $l, (string) $cat->code, $d, $base);      /* R-B_SOURCING-63: into the landed cost of its cycle (1210 → stock) */
            self::link($l, $isCost ? 'EXPENSE' : 'CATEGORY', $isCost ? $expId : (int) $l->id, 'BY_HAND', 'MANUAL');
            $paid = $in ? null : VaStatements::bankPaid($ent, $cat->code, (int) ($d['party'] ?? 0) ?: null, $base, (int) $l->id);      // a VA share / salary payout closes its payable
            BankCategoryHint::learn($ent, $l, (string) $cat->code);      // R-FIN-30: payee → category, offered first next time
            return ['line' => (int) $l->id, 'account' => $acc, 'expense' => $expId, 'payable_closed' => $paid];
        });
    }

    /**
     * One bank line paid for several things (R-B_SOURCING-59, R-FIN-70): the parts must add up to the line, to the penny.
     * Part kinds: CATEGORY (any category; a cost becomes an expense, VAT inside kept apart when VAT-registered), CUSTOMS (duty → goods on the way 1210,
     * import VAT → 1400; the customs row becomes PAID), SUPPLIER (a payment term of a PO in the same currency as the line → supplier advance 1300).
     * One journal; undo takes every part back.
     */
    public static function split(int $ent, int $lineId, array $parts): array
    {
        return DB::transaction(function () use ($ent, $lineId, $parts) {
            $l = DB::table('fin_bank_transactions')->where('id', $lineId)->where('company_id', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Bank line not found.');
            if ($l->match_status !== 'UNMATCHED') throw new \InvalidArgumentException('This line is already matched. Undo the match first.');
            $parts = array_values(array_filter($parts, fn ($p) => round((float) ($p['amount'] ?? 0), 2) != 0.0));
            if (count($parts) < 2) throw new \InvalidArgumentException('A split has at least two parts. For one part use "What is it?".');
            $line = round(abs((float) $l->amount), 2); $sum = round(array_sum(array_map(fn ($p) => abs((float) $p['amount']), $parts)), 2);
            if (abs($sum - $line) >= 0.005) throw new \InvalidArgumentException('The parts add up to ' . number_format($sum, 2) . ', the bank line is ' . number_format($line, 2) . '. They must be equal.');
            $in = (float) $l->amount > 0; $base = abs((float) $l->amount_gbp); $rate = $line > 0 ? $base / $line : 1.0; $left = $base; $lines = [['account' => '1000', $in ? 'debit' : 'credit' => $base, 'ref_id' => (int) $l->bank_account_id, 'amount_cur' => (float) $l->amount]];
            $vatOn = VatCompany::any($ent); $rows = []; $n = count($parts);
            foreach ($parts as $i => $p) {
                $amt = round(abs((float) $p['amount']), 2); $b = $i === $n - 1 ? round($left, 2) : round($amt * $rate, 2); $left -= $b; $kind = strtoupper((string) ($p['kind'] ?? 'CATEGORY'));
                $row = ['fk_id_bank_line' => $l->id, 'split_no' => $i + 1, 'target_type' => $kind, 'amount' => $amt, 'amount_gbp' => $b, 'note' => mb_substr((string) ($p['note'] ?? ''), 0, 255) ?: null, 'created_by' => Context::userId(), 'created_at' => now()];
                if ($kind === 'CATEGORY') {
                    $cat = DB::table('fin_categories')->where('code', $p['category'] ?? '')->where('f_active', 1)->first() ?? throw new \InvalidArgumentException('Part ' . ($i + 1) . ': choose a category.');
                    if (isset(self::NOT_BY_HAND[$cat->code])) throw new \InvalidArgumentException('Part ' . ($i + 1) . ': ' . self::NOT_BY_HAND[$cat->code]);
                    if ($cat->direction !== 'BOTH' && ($cat->direction === 'IN') !== $in) throw new \InvalidArgumentException('Part ' . ($i + 1) . ": \"{$cat->name}\" is for money " . ($cat->direction === 'IN' ? 'in' : 'out') . '.');
                    $acc = self::accountFor($cat->code); $sub = DB::table('gl_accounts')->where('code', $acc)->value('sub_ledger'); $ref = null;
                    if ($sub === 'SHOP') { $ref = (int) ($p['branch'] ?? 0); if (! DB::table('t_branches')->where('id', $ref)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Part ' . ($i + 1) . ': choose the shop.'); }
                    $isCost = ! $in && in_array($cat->profit_role, ['FIXED', 'VARIABLE', 'COGS'], true); $vat = $isCost && $vatOn && VatCompany::cost($ent, (int) ($p['branch'] ?? 0) ?: null, (int) $l->bank_account_id, (string) $l->txn_date) ? round(min((float) ($p['vat_amount'] ?? 0), $amt) * $rate, 2) : 0.0;
                    if ($isCost) $row['fk_id_expense'] = DB::table('fin_expenses')->insertGetId(['fk_id_ent' => $ent, 'd_expense' => $l->txn_date, 'category_code' => $cat->code, 'fk_id_branch' => $p['branch'] ?? null, 'amount' => $amt, 'fk_id_currency' => self::currencyId($l->currency, $ent),
                        'exchange_rate' => round($rate, 6), 'amount_gbp' => $b, 'vat_amount' => $p['vat_amount'] ?? null, 'fk_id_paid_from' => $l->bank_account_id, 'fk_id_bank_line' => $l->id, 'source' => 'BANK_SPLIT', 'note' => $row['note'] ?? mb_substr((string) $l->description, 0, 200), 'f_active' => 1, 'created_by' => Context::userId(), 'created_at' => now()]);
                    $lines[] = ['account' => $acc, $in ? 'credit' : 'debit' => round($b - $vat, 2), 'ref_id' => $ref, 'memo' => $cat->name]; if ($vat > 0) $lines[] = ['account' => '1400', 'debit' => $vat, 'memo' => 'VAT to claim back'] + VatCompany::tag($ent, (int) ($p['branch'] ?? 0) ?: null, (int) $l->bank_account_id);
                    $row['category_code'] = $cat->code;
                } elseif ($kind === 'CUSTOMS') {
                    if ($in) throw new \InvalidArgumentException('Customs is paid with money going out.');
                    $c = DB::table('t_src_customs')->where('id', $p['customs'] ?? 0)->where('fk_id_ent', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Part ' . ($i + 1) . ': choose the customs entry.');
                    if ($c->pay_status === 'PAID') throw new \InvalidArgumentException("Customs entry {$c->customs_code} is already paid.");
                    $vatPart = round(min(abs((float) ($p['import_vat'] ?? 0)), $amt), 2); $vatB = round($vatPart * $rate, 2); $dutyB = round($b - $vatB, 2);
                    if ($dutyB > 0) $lines[] = ['account' => '1210', 'debit' => $dutyB, 'memo' => "Customs duty {$c->customs_code}"]; if ($vatB > 0) $lines[] = ['account' => '1400', 'debit' => $vatB, 'memo' => "Import VAT {$c->customs_code}"];
                    DB::table('t_src_customs')->where('id', $c->id)->update(['pay_status' => 'PAID', 'paid_date' => $l->txn_date, 'fk_id_bank_line' => $l->id, 'paid_base_amount' => $dutyB, 'status' => 'CLEARED', 'clearance_date' => $c->clearance_date ?: $l->txn_date, 'updated_at' => now()]);
                    $row['fk_id_customs'] = $c->id;
                } elseif ($kind === 'SUPPLIER') {
                    if ($in) throw new \InvalidArgumentException('A supplier is paid with money going out.');
                    $t = DB::table('t_src_payment_terms')->where('id', $p['term'] ?? 0)->where('fk_id_ent', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Part ' . ($i + 1) . ': choose the payment term.');
                    $po = DB::table('t_src_po')->where('id', $t->fk_id_po)->first(); $cur = Fx::code($po->fk_id_currency, $ent);
                    if (strtoupper($cur) !== strtoupper((string) $l->currency)) throw new \InvalidArgumentException("Part " . ($i + 1) . ": PO {$po->po_number} is in $cur, the bank line in {$l->currency}. Pay it on its own from the purchase order.");
                    if ($amt > (float) $t->remaining_amount + 0.009) throw new \InvalidArgumentException('Part ' . ($i + 1) . ': more than the ' . number_format((float) $t->remaining_amount, 2) . ' still open on this term.');
                    $pid = DB::table('t_src_payments')->insertGetId(['fk_id_ent' => $ent, 'payment_code' => Numbering::next('PAY', $ent, $l->txn_date), 'fk_id_cycle' => $po->fk_id_cycle, 'fk_id_po' => $po->id, 'fk_id_supplier' => $po->fk_id_supplier, 'fk_id_term' => $t->id, 'payment_type' => $t->milestone, 'payment_method' => 'BANK',
                        'payment_amount' => $amt, 'fk_id_currency' => $po->fk_id_currency, 'exchange_rate' => round($rate, 6), 'base_amount' => $b, 'payment_date' => $l->txn_date, 'status' => 'PAID', 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now(), 'paid_via' => 'BANK', 'fk_id_bank_line' => $l->id, 'notes' => 'Part of a split bank line']);
                    PaymentTerms::sync((int) $t->id);      /* R-B_SOURCING-30 */
                    $lines[] = ['account' => '1300', 'debit' => $b, 'ref_id' => (int) $po->fk_id_supplier, 'memo' => "Supplier payment {$po->po_number}"];
                    $row['note'] = $row['note'] ?? "PAY:$pid";
                } else throw new \InvalidArgumentException('Part ' . ($i + 1) . ': unknown kind.');
                $rows[] = $row;
            }
            $jid = Ledger::post($ent, $l->txn_date, 'BANK_SPLIT', (int) $l->id, $lines, ['memo' => 'Split bank line · ' . mb_substr((string) $l->description, 0, 80), 'currency' => $l->currency, 'allow_no_ref' => true]);
            foreach ($rows as $row) DB::table('fin_bank_line_splits')->insert(RecordService::fillNotNull('fin_bank_line_splits', $row));
            foreach (DB::table('t_src_payment_terms')->whereIn('id', array_filter(array_map(fn ($p) => $p['term'] ?? null, $parts)))->get() as $t) {
                if ($t->status === 'PAID') TaskEngine::close('SRC_PAY_DUE', CycleAlerts::key('SRC_PAY_DUE', (int) $t->id), 'Term paid');
                BuyingService::applyAdvances($ent, (int) DB::table('t_src_po')->where('id', $t->fk_id_po)->value('fk_id_supplier'), $l->txn_date);
            }
            self::link($l, 'SPLIT', (int) $l->id, 'BY_HAND', 'MANUAL');
            Audit::log('fin_bank_transactions', $l->id, 'UPDATE', ['split' => array_map(fn ($r) => [$r['target_type'], $r['amount']], $rows)], null, $ent);
            return ['journal' => $jid, 'parts' => count($rows)];
        });
    }

    /** A person picks which booked marketplace payout this money-in line is (when the tool could not be sure). */
    public static function matchPayout(int $ent, int $lineId, int $branchId, string $payKey): void
    {
        DB::transaction(function () use ($ent, $lineId, $branchId, $payKey) {
            $l = DB::table('fin_bank_transactions')->where('id', $lineId)->where('company_id', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Bank line not found.');
            if ($l->match_status !== 'UNMATCHED') throw new \InvalidArgumentException('This line is already matched.');
            $ok = array_filter(SettlementService::payoutCandidates($ent, (float) $l->amount, (string) $l->currency, $l->txn_date, 3650), fn ($c) => (int) $c->fk_id_branch === $branchId && (string) $c->pay_key === $payKey);
            if (! $ok) throw new \InvalidArgumentException('That payout is not the same amount as this line, or it is not booked yet.');
            self::link($l, 'PAYOUT', SettlementService::paid($ent, $branchId, $payKey, $l), 'BY_HAND', 'MANUAL');
        });
    }

    /** Money moved between two of the company's own accounts. The matching line in the other account is linked when it is there. */
    public static function transfer(int $ent, int $lineId, int $otherBankId): array
    {
        return DB::transaction(function () use ($ent, $lineId, $otherBankId) {
            $l = DB::table('fin_bank_transactions')->where('id', $lineId)->where('company_id', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Bank line not found.');
            if ($l->match_status !== 'UNMATCHED') throw new \InvalidArgumentException('This line is already matched.');
            $other = self::bank($ent, $otherBankId);
            if ($other->id == $l->bank_account_id) throw new \InvalidArgumentException('Choose the other account, not the same one.');
            $base = abs((float) $l->amount_gbp); $in = (float) $l->amount > 0; $days = FinanceSettings::int($ent, 'match_intercompany_days');
            $jid = Ledger::post($ent, $l->txn_date, 'TRANSFER', (int) $l->id, [
                ['account' => '1000', $in ? 'debit' : 'credit' => $base, 'ref_id' => (int) $l->bank_account_id, 'amount_cur' => (float) $l->amount],
                ['account' => '1000', $in ? 'credit' : 'debit' => $base, 'ref_id' => (int) $other->id]], ['memo' => 'Transfer between own accounts', 'currency' => $l->currency]);
            self::link($l, 'TRANSFER', $jid, 'BY_HAND', 'MANUAL');
            $mirror = DB::table('fin_bank_transactions')->where('bank_account_id', $other->id)->where('match_status', 'UNMATCHED')->where('amount_gbp', -1 * (float) $l->amount_gbp)
                ->whereBetween('txn_date', [date('Y-m-d', strtotime("{$l->txn_date} -$days day")), date('Y-m-d', strtotime("{$l->txn_date} +$days day"))])->orderBy('id')->get();
            if ($mirror->count() === 1) self::link($mirror[0], 'TRANSFER', $jid, 'MIRROR_OF_TRANSFER', 'AUTO');
            DB::table('fin_bank_transactions')->where('id', $l->id)->update(['category_code' => $in ? 'OWN_TRANSFER_IN' : 'OWN_TRANSFER_OUT']);
            return ['journal' => $jid, 'mirror' => $mirror->count() === 1 ? (int) $mirror[0]->id : null];
        });
    }

    /** Mark a line as not ours to book (for example a line of the opening balance). Needs a reason. */
    public static function ignore(int $ent, int $lineId, string $reason): void
    {
        $l = DB::table('fin_bank_transactions')->where('id', $lineId)->where('company_id', $ent)->where('match_status', 'UNMATCHED')->first() ?? throw new \InvalidArgumentException('Only an unmatched line can be set aside.');
        if (trim($reason) === '') throw new \InvalidArgumentException('Give the reason.');
        DB::table('fin_bank_transactions')->where('id', $l->id)->update(['match_status' => 'IGNORED', 'match_rule' => 'SET_ASIDE', 'matched_by' => Context::userId(), 'matched_at' => now()]);
        TaskEngine::close('FIN_BANK_UNMATCHED', [$l->id], 'Line set aside');
        Audit::log('fin_bank_transactions', $l->id, 'UPDATE', ['ignored' => true], $reason, $ent);
    }

    /** Undo a match. What was only linked is unlinked; what the match itself booked is reversed. */
    public static function unmatch(int $ent, int $lineId): void
    {
        DB::transaction(function () use ($ent, $lineId) {
            $l = DB::table('fin_bank_transactions')->where('id', $lineId)->where('company_id', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Bank line not found.');
            if ($l->match_status === 'UNMATCHED') throw new \InvalidArgumentException('This line is not matched.');
            $rev = function (string $type, int $id) { foreach (DB::table('gl_journals')->where('source_type', $type)->where('source_id', $id)->whereNull('reverses_id')->whereNull('reversed_by_id')->pluck('id') as $j) Ledger::reverse((int) $j, null, 'Bank match undone'); };
            switch ($l->matched_to_type) {
                case 'PAYMENT': DB::table('t_src_payments')->where('id', $l->matched_to_id)->update(['fk_id_bank_line' => null]); break;
                case 'EXPENSE':
                    foreach (array_filter(array_map('intval', explode(',', (string) $l->matched_to_id))) as $eid) {      /* a sum match links several expenses (R-FIN-70) */
                        $e = DB::table('fin_expenses')->where('id', $eid)->first();
                        if ($e && $e->source === 'BANK') { $rev('EXPENSE', (int) $e->id); DB::table('fin_expenses')->where('id', $e->id)->update(['f_active' => 0, 'fk_id_bank_line' => null]); }
                        else DB::table('fin_expenses')->where('id', $eid)->update(['fk_id_bank_line' => null]);
                    }
                    break;
                case 'INVOICE': BankMatch::undoInvoice((int) $l->id); break;
                case 'LOAN': BankMatch::undoLoan((int) $l->matched_to_id); break;
                case 'WITHDRAWAL': DB::table('fin_withdrawals')->where('id', (int) $l->matched_to_id)->update(['bank_txn_id' => null]); break;
                case 'CAPITAL_CALL': BankMatch::undoCapitalCall((string) $l->matched_to_id); break;
                case 'CLAIM': $rev('CLAIM_REFUND', (int) $l->id); break;
                case 'REFUND': throw new \InvalidArgumentException('This bank line paid a refund that is booked on a confirmed sale line – it cannot be unmatched. Book a correction instead (a manual journal or a new sale charge).');
                case 'CATEGORY': $rev('BANK_LINE', (int) $l->id); DB::table('t_src_freight_costs')->where('fk_id_bank_line', $l->id)->whereNull('source_po_line_id')->update(['f_active' => 0]); DB::table('t_src_customs')->where('fk_id_bank_line', $l->id)->where('import_vat', 0)->where('duty_amount', '>', 0)->where('status', 'CLEARED')->whereNull('declaration_number')->update(['f_active' => 0]); break;
                case 'SPLIT':
                    $rev('BANK_SPLIT', (int) $l->id);
                    foreach (DB::table('fin_bank_line_splits')->where('fk_id_bank_line', $l->id)->get() as $s) {
                        if ($s->fk_id_expense) DB::table('fin_expenses')->where('id', $s->fk_id_expense)->update(['f_active' => 0, 'fk_id_bank_line' => null]);
                        if ($s->fk_id_customs) DB::table('t_src_customs')->where('id', $s->fk_id_customs)->update(['pay_status' => 'UNPAID', 'paid_date' => null, 'fk_id_bank_line' => null, 'paid_base_amount' => null, 'status' => 'DECLARED']);
                        if ($s->target_type === 'SUPPLIER' && preg_match('/PAY:(\d+)/', (string) $s->note, $m) && ($pay = DB::table('t_src_payments')->where('id', $m[1])->first())) {
                            DB::table('t_src_payments')->where('id', $pay->id)->update(['status' => 'CANCELLED', 'f_active' => 0]); PaymentTerms::sync((int) $pay->fk_id_term);      /* R-B_SOURCING-30 re-synced on reversal */
                        }
                    }
                    DB::table('fin_bank_line_splits')->where('fk_id_bank_line', $l->id)->delete();
                    break;
                case 'PAYOUT': SettlementService::unpaid((int) $l->matched_to_id); break;
                case 'TRANSFER':
                    $j = DB::table('gl_journals')->where('id', $l->matched_to_id)->first();
                    if ($j && ! $j->reversed_by_id) Ledger::reverse((int) $j->id, null, 'Transfer match undone');
                    DB::table('fin_bank_transactions')->where('matched_to_type', 'TRANSFER')->where('matched_to_id', $l->matched_to_id)->where('id', '<>', $l->id)
                        ->update(['matched_to_type' => null, 'matched_to_id' => null, 'match_status' => 'UNMATCHED', 'match_rule' => null, 'category_code' => null]);
                    break;
            }
            DB::table('fin_bank_transactions')->where('id', $l->id)->update(['matched_to_type' => null, 'matched_to_id' => null, 'match_status' => 'UNMATCHED', 'match_rule' => null, 'category_code' => null, 'matched_by' => null, 'matched_at' => null]);
            EventBus::fire('BANK_LINE_UNMATCHED', 'fin_bank_transactions', $l->id, [], $ent);
            Audit::log('fin_bank_transactions', $l->id, 'UPDATE', ['unmatched_from' => $l->matched_to_type], null, $ent);
        });
    }

    // ───────────── expenses ─────────────

    /**
     * An expense entered by hand (before the bank line arrives). Over the limit (setting APPROVAL_LIMIT_EXPENSE, base currency) and not entered by the Owner:
     * it waits for a second person and books nothing until approved.
     */
    public static function addExpense(int $ent, array $d): array
    {
        return DB::transaction(function () use ($ent, $d) {
            $bank = self::bank($ent, (int) $d['bank']); $amt = round((float) $d['amount'], 2);
            if ($amt <= 0) throw new \InvalidArgumentException('The amount must be more than zero.');
            if ((float) ($d['vat_amount'] ?? 0) < 0 || (float) ($d['vat_amount'] ?? 0) >= $amt) throw new \InvalidArgumentException('The VAT inside the amount must be less than the amount.');
            $cat = DB::table('fin_categories')->where('code', $d['category'])->where('f_active', 1)->whereIn('direction', ['OUT', 'BOTH'])->first() ?? throw new \InvalidArgumentException('Choose a money-out category.');
            if (isset(self::NOT_BY_HAND[$cat->code])) throw new \InvalidArgumentException(self::NOT_BY_HAND[$cat->code]);
            $date = $d['date'] ?? date('Y-m-d'); $cur = $bank->currency ?: Fx::base($ent); $rate = Fx::rate($cur, $date, $ent); $base = round($amt * $rate, 2);
            $wait = Approvals::needed($ent, 'EXPENSE', $base, 250);
            $id = DB::table('fin_expenses')->insertGetId(['fk_id_ent' => $ent, 'd_expense' => $date, 'category_code' => $cat->code, 'fk_id_branch' => $d['branch'] ?? null, 'fk_id_payee' => $d['party'] ?? null, 'vat_amount' => ((float) ($d['vat_amount'] ?? 0)) ?: null, 'amount' => $amt,
                'fk_id_currency' => self::currencyId($cur, $ent), 'exchange_rate' => $rate, 'amount_gbp' => $base, 'vat_amount' => $d['vat_amount'] ?? null, 'fk_id_paid_from' => $bank->id, 'source' => 'MANUAL',
                'note' => $d['note'] ?? null, 'f_active' => $wait ? 0 : 1, 'created_by' => Context::userId(), 'created_at' => now()]);
            Audit::log('fin_expenses', $id, 'INSERT', ['category' => $cat->code, 'amount' => $amt, 'currency' => $cur], null, $ent);
            if ($wait) { $a = Approvals::request($ent, 'EXPENSE', 'fin_expenses', $id, $base, ['category' => $cat->name, 'amount' => $amt, 'currency' => $cur, 'note' => $d['note'] ?? null], "Approve expense: {$cat->name} " . number_format($amt, 2) . " $cur"); return ['id' => $id, 'status' => 'WAITING', 'approval' => $a]; }
            self::postExpense($id);
            return ['id' => $id, 'status' => 'BOOKED'];
        });
    }

    public static function postExpense(int $id): int
    {
        $e = DB::table('fin_expenses')->where('id', $id)->first(); $bank = DB::table('fin_bank_accounts')->where('id', $e->fk_id_paid_from)->first();
        $cat = DB::table('fin_categories')->where('code', $e->category_code)->first(); $acc = self::accountFor($e->category_code); $sub = DB::table('gl_accounts')->where('code', $acc)->value('sub_ledger');
        $ref = $sub === 'SHOP' ? ($e->fk_id_branch ?: throw new \InvalidArgumentException('Choose the shop for this category.')) : ($sub === 'PARTY' ? $e->fk_id_payee : null);
        // VAT-registered company: the VAT inside the expense is not a cost, it is claimed back
        $vat = VatCompany::cost((int) $e->fk_id_ent, (int) $e->fk_id_branch ?: null, (int) $e->fk_id_paid_from, (string) $e->d_expense) ? round((float) $e->vat_amount * ((float) $e->amount > 0 ? (float) $e->amount_gbp / (float) $e->amount : 1), 2) : 0.0; $net = round((float) $e->amount_gbp - $vat, 2);
        $dr = [['account' => $acc, 'debit' => $net, 'ref_id' => $ref]]; if ($vat > 0) $dr[] = ['account' => '1400', 'debit' => $vat, 'memo' => 'VAT to claim back'] + VatCompany::tag((int) $e->fk_id_ent, (int) $e->fk_id_branch ?: null, (int) $e->fk_id_paid_from);
        return Ledger::post((int) $e->fk_id_ent, $e->d_expense, 'EXPENSE', $id, [...$dr, ['account' => '1000', 'credit' => (float) $e->amount_gbp, 'ref_id' => (int) $bank->id, 'amount_cur' => -1 * (float) $e->amount]],
            ['memo' => ($cat->name ?? $e->category_code) . ($e->note ? ' · ' . mb_substr($e->note, 0, 80) : ''), 'currency' => $bank->currency ?: 'GBP', 'fx_rate' => $e->exchange_rate ?: 1, 'allow_no_ref' => $sub === 'PARTY' && ! $ref]);
    }

    /** Take a manual expense back (wrong entry). Not possible once its bank line is matched – undo the match first. */
    public static function cancelExpense(int $ent, int $id, string $reason): void
    {
        DB::transaction(function () use ($ent, $id, $reason) {
            $e = DB::table('fin_expenses')->where('id', $id)->where('fk_id_ent', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Expense not found.');
            if (trim($reason) === '') throw new \InvalidArgumentException('Give the reason.');
            if ($e->fk_id_bank_line) throw new \InvalidArgumentException('This expense is matched to a bank line. Undo the match on the bank screen first.');
            foreach (DB::table('gl_journals')->where('source_type', 'EXPENSE')->where('source_id', $id)->whereNull('reverses_id')->whereNull('reversed_by_id')->pluck('id') as $j) Ledger::reverse((int) $j, null, 'Expense cancelled: ' . $reason);
            DB::table('fin_expenses')->where('id', $id)->update(['f_active' => 0, 'updated_by' => Context::userId(), 'updated_at' => now()]);
            DB::table('sys_approvals')->where('entity_table', 'fin_expenses')->where('entity_id', $id)->where('status', 'PENDING')->update(['status' => 'CANCELLED', 'reason' => $reason]);
            Audit::log('fin_expenses', $id, 'DELETE', [], $reason, $ent);
        });
    }

    public static function currencyId(string $code, int $ent): int
    {
        return (int) (DB::table('cat_currency')->where('currency_code', $code)->orderByRaw('fk_id_ent = ? DESC', [$ent])->value('id')
            ?? DB::table('cat_currency')->insertGetId(['fk_id_ent' => $ent, 'currency_code' => $code, 'currency_name' => $code, 'f_active' => 1, 'created_at' => now()]));
    }

    /** Nightly: a bank account with no new line, or a shop with no new money file, for longer than the settings allow. Only accounts / shops that were loaded at least once. */
    public static function staleTasks(int $ent): array
    {
        $bd = FinanceSettings::int($ent, 'bank_overdue_days') ?: 8; $sd = FinanceSettings::int($ent, 'settlement_overdue_days') ?: 17; $n = ['bank' => 0, 'shop' => 0];
        foreach (DB::table('fin_bank_accounts as b')->join('fin_bank_transactions as t', 't.bank_account_id', '=', 'b.id')->where('b.company_id', $ent)->where('b.is_active', 1)->groupBy('b.id', 'b.account_label')->selectRaw('b.id, b.account_label, MAX(t.txn_date) last')->get() as $b) {
            if ($b->last < date('Y-m-d', strtotime("-$bd day"))) { TaskEngine::open('FIN_BANK_STALE', [$b->id], "No new bank lines for {$b->account_label} since {$b->last} – load the bank file", ['ent' => $ent, 'module' => 'fin_bank_accounts', 'record_id' => $b->id, 'fix_url' => '#/bank']); $n['bank']++; }
            else TaskEngine::close('FIN_BANK_STALE', [$b->id], 'Bank lines are up to date');
        }
        foreach (\App\Services\Perm::mine(DB::table('mo_settlements as m'), 'm.fk_id_branch')->join('t_branches as s', 's.id', '=', 'm.fk_id_branch')->where('m.fk_id_ent', $ent)->where('s.f_active', 1)->groupBy('s.id', 's.shop_name')->selectRaw('s.id, s.shop_name, MAX(m.statement_date) last')->get() as $s) {
            $sdS = (int) (Profiles::ofShop((int) $s->id)->overdue_days ?? 0) ?: $sd;      /* R-A_SALES-87 the shop profile's overdue days, else the finance setting */
            if ($s->last < date('Y-m-d', strtotime("-$sdS day")) && TaskEngine::isOpen('FIN_REPORT_MISSING', [$s->id])) TaskEngine::close('FIN_SETTLEMENT_OVERDUE', [$s->id], 'The shop has its period task FIN_REPORT_MISSING');      // R-FIN-50: one task per shop, not two
            elseif ($s->last < date('Y-m-d', strtotime("-$sdS day"))) { TaskEngine::open('FIN_SETTLEMENT_OVERDUE', [$s->id], "No money file for {$s->shop_name} since {$s->last} – load the marketplace's file", ['ent' => $ent, 'module' => 't_branches', 'record_id' => $s->id, 'fix_url' => '#/settlements']); $n['shop']++; }
            else TaskEngine::close('FIN_SETTLEMENT_OVERDUE', [$s->id], 'Money file is up to date');
        }
        return $n;
    }

    /** Nightly: one task per bank line that stays unmatched longer than BANK_UNMATCHED_DAYS. */
    public static function unmatchedTasks(int $ent): int
    {
        $days = (int) Settings::get('BANK_UNMATCHED_DAYS', $ent, 7); $n = 0;
        foreach (DB::table('fin_bank_transactions as t')->join('fin_bank_accounts as b', 'b.id', '=', 't.bank_account_id')->where('t.company_id', $ent)->where('t.match_status', 'UNMATCHED')->where('t.txn_date', '<', date('Y-m-d', strtotime("-$days day")))->get(['t.id', 't.txn_date', 't.amount', 't.amount_gbp', 't.description', 'b.account_label']) as $l) {
            TaskEngine::open('FIN_BANK_UNMATCHED', [$l->id], "Bank line not matched: {$l->account_label} {$l->txn_date} " . number_format($l->amount, 2) . ' ' . mb_substr((string) $l->description, 0, 60), ['ent' => $ent, 'module' => 'fin_bank_transactions', 'record_id' => $l->id, 'amount' => abs((float) $l->amount_gbp), 'fix_url' => '#/bank']);
            $n++;
        }
        return $n;
    }
}
