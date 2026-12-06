<?php

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Phase 12 – the shop month file (owner 06-12 22:26 / 22:29 / 22:31): one page per shop × month that an auditor would accept.
 * Built the way marketplace sellers and audit teams do it (three-way match + contribution waterfall + exception report):
 *   1. Evidence  – the month's papers: money (transaction) report, orders report, seller-hub screenshot, payout in the bank, VA statement.
 *   2. Three-way match – orders ↔ marketplace money ↔ stock: every order has money, every money line has an order, every unit that left has a sale.
 *   3. Waterfall – sales → fees → refunds → cost of goods → rent / handling → profit → VA / owner / investor / handler (Month close's own numbers, never typed twice).
 *   4. Ratios against benchmarks – fee %, refund %, gross and net margin, payout vs sales, profit per order.
 *   5. Watch checks ("1 number / 2 number") – each with count, money, the lines and who did it; red ones open one task for the Owner per shop-month.
 * Nothing here changes a figure: it reads what Month close, money files, sales and stock already hold. Rent and handling are booked as real expenses (one tap).
 */
class ShopMonth
{
    public const DOCS = [
        'MONEY_REPORT' => ['Transaction / payments report (the money file)', true, 'Loaded on Payouts & settlements – or upload the marketplace file here.'],
        'ORDERS_REPORT' => ['Orders / sales report', true, 'Imported on Sales import – or upload the marketplace file here.'],
        'STORE_SCREENSHOT' => ['Seller hub screenshot of the month (sales, fees, refunds)', true, 'Upload a picture of the marketplace\'s own monthly summary.'],
        'PAYOUT_PROOF' => ['Payout reached the bank', true, 'Matched on the bank page – or upload the bank statement here.'],
        'VA_STATEMENT' => ['VA statement of the month', false, 'Made on VA statements.'],
        'ADS_INVOICE' => ['Advertising / promoted listings invoice', false, 'Upload when the shop paid for ads outside the money file.'],
        'OTHER' => ['Other paper', false, 'Anything else for this month.'],
    ];
    public const WATCH = [
        'HIDDEN_REFUND' => 'Refund in the money report that is not on the sale (hidden refund)',
        'REFUND_DIFF' => 'Refund amount differs between the money report and the sale',
        'REFUND_OPEN' => 'Refunds not decided yet (proposal open or SKU unknown)',
        'REFUND_NO_RETURN' => 'Refunded, item never came back to stock',
        'STOCK_OUT_NO_SALE' => 'Stock went out without a sale (adjusted, damaged, written off)',
        'SALE_OUT_NOT_SOLD' => 'Stock taken for a sale that is cancelled or gone',
        'CANCELLED_STOCK' => 'Cancelled order, stock not put back',
        'SALE_NO_STOCK' => 'Sold from own stock, nothing taken off the stock',
        'MONEY_NOT_IN_SALES' => 'Order in the money report that is not in the sales (sold outside the books)',
        'SALES_NO_MONEY' => 'Sale with no money from the marketplace',
        'BELOW_COST' => 'Sold below cost',
    ];
    public const BENCH = ['fee_pct' => ['SHOP_BENCH_FEE_PCT', 15.0, 'max'], 'refund_pct' => ['SHOP_BENCH_REFUND_PCT', 5.0, 'max'], 'gross_margin_pct' => ['SHOP_BENCH_GROSS_PCT', 25.0, 'min'], 'net_margin_pct' => ['SHOP_BENCH_NET_PCT', 10.0, 'min']];
    private const NOT_A_LOSS = ['sale_out', 'transfer_out', 'transfer_in', 'ownership_out', 'ownership_in', 'purchase_in', 'return_in'];

    private static function m(string $month): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) throw new \InvalidArgumentException('Choose a month (YYYY-MM).');
        return [$month . '-01', date('Y-m-t', strtotime($month . '-01'))];
    }

    private static function shop(int $ent, int $branchId): object
    {
        return DB::table('t_branches')->where('id', $branchId)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Shop not found.');
    }

    /** Money lines of the shop dated in the month (posted, else deposit, else statement end). */
    private static function moneyLines(int $ent, int $branchId, string $from, string $to)
    {
        return DB::table('fin_settlement_lines')->where('company_id', $ent)->where('branch_id', $branchId)
            ->whereRaw('DATE(COALESCE(posted_date, deposit_date, settlement_end)) BETWEEN ? AND ?', [$from, $to]);
    }

    private static function isRefund($q) { return $q->where(fn ($w) => $w->where('bucket', 'REFUND')->orWhere('transaction_type', 'like', '%refund%')->orWhere('transaction_type', 'like', '%claim%')->orWhere('transaction_type', 'like', '%dispute%')->orWhere('transaction_type', 'like', '%chargeback%')); }

    // ───────────── 1. evidence ─────────────
    public static function docs(int $ent, int $branchId, string $month): array
    {
        [$from, $to] = self::m($month); $mm = (int) substr($from, 5, 2); $yy = (int) substr($from, 0, 4);
        $files = DB::table('shop_month_docs')->where('fk_id_branch', $branchId)->where('period', $month)->where('f_active', 1)->orderBy('id')->get()->groupBy('kind');
        $who = DB::table('t_users')->whereIn('id', $files->flatten()->pluck('uploaded_by')->filter()->unique())->pluck('display_name', 'id');
        $sts = DB::table('mo_settlements')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->whereBetween('statement_date', [$from, $to])->get(['status', 'payable']);
        $lines = self::moneyLines($ent, $branchId, $from, $to)->count();
        $imp = DB::table('t_sale_imports')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->where('period_month', $mm)->where('period_year', $yy)->count();
        $va = DB::table('va_statements')->where('fk_id_branch', $branchId)->where('period_month', $from)->orderByDesc('version_no')->first(['id', 'status', 'va_share_amount']);
        $paid = $sts->filter(fn ($s) => $s->status === 'PAID')->count(); $toPay = $sts->filter(fn ($s) => (float) $s->payable != 0.0)->count();
        $auto = [
            'MONEY_REPORT' => $sts->count() || $lines ? [$sts->count() . ' statement(s), ' . $lines . ' money line(s) in the tool', '#/settlements?shop=' . $branchId] : null,
            'ORDERS_REPORT' => $imp ? ["$imp orders file(s) imported", '#/sales-import'] : null,
            'PAYOUT_PROOF' => $toPay && $paid >= $toPay ? ["All $paid payout(s) matched to the bank", '#/bank'] : ($paid ? ["$paid of $toPay payout(s) matched to the bank", '#/bank'] : null),
            'VA_STATEMENT' => $va ? ['Statement #' . $va->id . ' (' . strtolower((string) $va->status) . ')', '#/list/va-statements'] : null,
        ];
        $req = ['MONEY_REPORT' => Profiles::required($branchId, 'MONEY'), 'ORDERS_REPORT' => Profiles::required($branchId, 'ORDERS')];
        $out = [];
        foreach (self::DOCS as $k => [$title, $needed, $help]) {
            $fs = ($files[$k] ?? collect())->map(fn ($f) => ['id' => (int) $f->id, 'name' => $f->file_name ?: basename($f->file), 'at' => (string) $f->created_at, 'by' => $who[$f->uploaded_by] ?? '', 'note' => $f->note, 'url' => '/api/shop-month/doc/' . $f->id])->values()->all();
            $a = $auto[$k] ?? null; $need = $needed && ($req[$k] ?? null) !== false;
            if ($k === 'PAYOUT_PROOF' && ! $toPay && ! $fs) $need = false;      // nothing to be paid this month
            $state = $a && ($k !== 'PAYOUT_PROOF' || $paid >= $toPay) ? 'AUTO' : ($fs ? 'FILE' : ($a ? 'PART' : ($need ? 'MISSING' : 'OPTIONAL')));
            $out[] = ['kind' => $k, 'title' => $title, 'help' => $help, 'needed' => $need, 'state' => $state, 'auto' => $a ? $a[0] : null, 'link' => $a[1] ?? null, 'files' => $fs];
        }
        return $out;
    }

    public static function upload(int $ent, int $branchId, string $month, string $kind, \Illuminate\Http\UploadedFile $f, ?string $note, int $userId): array
    {
        self::m($month); self::shop($ent, $branchId);
        if (! isset(self::DOCS[$kind])) throw new \InvalidArgumentException('Choose which paper this is.');
        $ext = strtolower($f->getClientOriginalExtension());
        if (! in_array($ext, ['png', 'jpg', 'jpeg', 'pdf', 'csv', 'xlsx', 'xls', 'txt', 'webp'], true)) throw new \InvalidArgumentException('Choose a picture, PDF, CSV or Excel file.');
        if ($f->getSize() > 15 * 1024 * 1024) throw new \InvalidArgumentException('The file is larger than 15 MB.');
        $rel = 'shop-month/' . $branchId . '/' . $month . '/' . strtolower($kind) . '-' . date('His') . '-' . bin2hex(random_bytes(3)) . '.' . $ext;
        Storage::disk('local')->put($rel, (string) file_get_contents($f->getRealPath()));
        $id = (int) DB::table('shop_month_docs')->insertGetId(['fk_id_ent' => $ent, 'fk_id_branch' => $branchId, 'period' => $month, 'kind' => $kind, 'file' => $rel, 'file_name' => mb_substr($f->getClientOriginalName(), 0, 190),
            'bytes' => (int) $f->getSize(), 'note' => $note ? mb_substr($note, 0, 255) : null, 'uploaded_by' => $userId, 'created_at' => now(), 'f_active' => 1]);
        Audit::log('shop_month_docs', $id, 'INSERT', ['kind' => [null, $kind], 'month' => [null, $month]], 'Paper added to the shop month file', $ent);
        return self::docs($ent, $branchId, $month);
    }

    /** Papers are never deleted – taken off the list, kept on disk and in the audit. */
    public static function removeDoc(int $ent, int $id, string $why): array
    {
        $d = DB::table('shop_month_docs')->where('id', $id)->where('fk_id_ent', $ent)->where('f_active', 1)->first() ?? throw new \InvalidArgumentException('Paper not found.');
        if (trim($why) === '') throw new \InvalidArgumentException('Say why it is taken off.');
        DB::table('shop_month_docs')->where('id', $id)->update(['f_active' => 0]);
        Audit::log('shop_month_docs', $id, 'UPDATE', ['f_active' => [1, 0]], 'Taken off the shop month file: ' . mb_substr($why, 0, 200), $ent);
        return self::docs($ent, (int) $d->fk_id_branch, $d->period);
    }

    public static function docFile(int $ent, int $id): array
    {
        $d = DB::table('shop_month_docs')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Paper not found.');
        if (! Storage::disk('local')->exists($d->file)) throw new \InvalidArgumentException('The file is not on the server any more.');
        return [Storage::disk('local')->path($d->file), $d->file_name ?: basename($d->file)];
    }

    // ───────────── 3b. rent and handling ─────────────
    public static function fixed(int $ent, int $branchId, string $month): array
    {
        [$from, $to] = self::m($month); $s = self::shop($ent, $branchId);
        $orders = (int) DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->where('sale_source', 'active')->where('status', 'Confirmed')->whereBetween('d_order', [$from, $to])->distinct()->count('order_no');
        $booked = fn (string $c) => round((float) DB::table('fin_expenses')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->where('category_code', $c)->where('f_active', 1)->whereBetween('d_expense', [$from, $to])->sum('amount_gbp'), 2);
        $rent = round((float) ($s->monthly_rent ?? 0), 2); $hand = round((float) ($s->handling_monthly ?? 0) + (float) ($s->handling_per_order ?? 0) * $orders, 2);
        $row = fn (string $code, string $label, float $set, string $how) => ['code' => $code, 'label' => $label, 'set' => $set, 'how' => $how, 'booked' => $booked($code), 'to_book' => $set > 0 && $booked($code) < 0.005 ? $set : 0.0];
        return ['rent' => $row('SHOP_RENT', 'Shop / account rent', $rent, $rent ? 'set on the shop: ' . number_format($rent, 2) . ' a month' : 'not set on the shop'),
            'handling' => $row('HANDLING', 'Handling', $hand, trim(((float) ($s->handling_monthly ?? 0) ? number_format((float) $s->handling_monthly, 2) . ' a month ' : '') . ((float) ($s->handling_per_order ?? 0) ? '+ ' . number_format((float) $s->handling_per_order, 2) . " × $orders order(s)" : ''), '+ ') ?: 'not set on the shop'),
            'orders' => $orders, 'shop' => ['monthly_rent' => $s->monthly_rent, 'handling_per_order' => $s->handling_per_order, 'handling_monthly' => $s->handling_monthly]];
    }

    public static function setFixed(int $ent, int $branchId, array $d): void
    {
        $s = self::shop($ent, $branchId); $new = [];
        foreach (['monthly_rent', 'handling_per_order', 'handling_monthly'] as $k) if (array_key_exists($k, $d)) { $v = $d[$k] === null || $d[$k] === '' ? null : round((float) $d[$k], 2); if ($v !== null && $v < 0) throw new \InvalidArgumentException('Amounts cannot be below zero.'); $new[$k] = $v; }
        DB::table('t_branches')->where('id', $branchId)->update($new);
        Audit::log('t_branches', $branchId, 'UPDATE', array_map(fn ($k) => [$s->$k ?? null, $new[$k]], array_combine(array_keys($new), array_keys($new))), 'Rent / handling of the shop', $ent);
    }

    /** Book the month's rent or handling as a real expense of the shop (it then flows into Month close, profit views and the ledger). */
    public static function book(int $ent, int $branchId, string $month, string $code, int $bank): array
    {
        [$from, $to] = self::m($month); $f = self::fixed($ent, $branchId, $month); $row = $code === 'SHOP_RENT' ? $f['rent'] : ($code === 'HANDLING' ? $f['handling'] : throw new \InvalidArgumentException('Rent or handling?'));
        if ($row['to_book'] <= 0) throw new \InvalidArgumentException($row['booked'] > 0 ? 'Already booked for this month.' : 'No amount is set on the shop.');
        return MoneyService::addExpense($ent, ['bank' => $bank, 'amount' => $row['to_book'], 'category' => $code, 'branch' => $branchId, 'date' => min($to, date('Y-m-d')), 'note' => $row['label'] . ' ' . date('M Y', strtotime($from)) . ' (' . $row['how'] . ')']);
    }

    // ───────────── 4. ratios ─────────────
    public static function ratios(int $ent, array $F, float $refunds, int $orders): array
    {
        $sales = (float) ($F['sales'] ?? 0); $pct = fn ($v) => $sales > 0 ? round($v / $sales * 100, 1) + 0.0 : null; $out = [];
        $vals = ['fee_pct' => $pct(-(float) ($F['marketplace_net'] ?? 0)), 'refund_pct' => $pct($refunds), 'gross_margin_pct' => $pct((float) ($F['gross'] ?? 0)), 'net_margin_pct' => $pct((float) ($F['profit'] ?? 0))];
        $names = ['fee_pct' => 'Marketplace fees and shipping, % of sales', 'refund_pct' => 'Refunds, % of sales', 'gross_margin_pct' => 'Gross margin (after cost of goods)', 'net_margin_pct' => 'Net margin (profit of the shop)'];
        foreach (self::BENCH as $k => [$set, $def, $dir]) { $b = (float) Settings::get($set, $ent, (string) $def); $v = $vals[$k];
            $out[] = ['key' => $k, 'label' => $names[$k], 'value' => $v, 'bench' => $b, 'dir' => $dir, 'ok' => $v === null ? null : ($dir === 'max' ? $v <= $b : $v >= $b)]; }
        $out[] = ['key' => 'payout_pct', 'label' => 'Payouts, % of sales', 'value' => $pct((float) ($F['payouts'] ?? 0)), 'bench' => null, 'dir' => null, 'ok' => null];
        $out[] = ['key' => 'aov', 'label' => 'Average order', 'value' => $orders ? round($sales / $orders, 2) : null, 'bench' => null, 'dir' => null, 'ok' => null, 'money' => true];
        $out[] = ['key' => 'profit_order', 'label' => 'Profit per order', 'value' => $orders ? round((float) ($F['profit'] ?? 0) / $orders, 2) : null, 'bench' => null, 'dir' => null, 'ok' => null, 'money' => true];
        return $out;
    }

    // ───────────── 5. watch checks ─────────────
    public static function watch(int $ent, int $branchId, string $month): array
    {
        [$from, $to] = self::m($month); $r2 = fn ($v) => round((float) $v, 2); $out = [];
        $users = fn ($ids) => DB::table('t_users')->whereIn('id', collect($ids)->filter()->unique()->all() ?: [0])->pluck('display_name', 'id');
        $set = function (string $code, array $lines, float $amount, string $detail, ?string $fix = null, string $status = '') use (&$out) {
            $out[$code] = ['code' => $code, 'title' => self::WATCH[$code], 'status' => $status ?: ($lines ? 'RED' : 'GREEN'), 'count' => count($lines), 'amount' => round($amount, 2), 'detail' => $detail, 'fix_url' => $fix, 'lines' => array_slice($lines, 0, 60)];
        };
        $sales = DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->where('sale_source', 'active');
        $hasMoney = DB::table('fin_settlement_lines')->where('company_id', $ent)->where('branch_id', $branchId)->exists();

        // 1 + 2: refunds in the money report against the sale
        $mref = self::isRefund(self::moneyLines($ent, $branchId, $from, $to))->whereNotNull('order_id')->groupBy('order_id')->selectRaw('order_id, SUM(amount) v, MIN(transaction_type) t, MIN(DATE(COALESCE(posted_date, deposit_date, settlement_end))) d')->get();
        $refundsMoney = 0.0; $hidden = []; $diff = [];
        if ($mref->isNotEmpty()) {
            $byOrder = (clone $sales)->whereIn('order_no', $mref->pluck('order_id'))->get(['id', 'order_no', 'sku', 'status', 'total_amount_gbp', 'refund_loss_amount', 'refunded_at', 'fk_id_refund_proposal'])->groupBy('order_no');
            $props = DB::table('t_sale_refund_proposals')->where('fk_id_branch', $branchId)->whereIn('order_no', $mref->pluck('order_id'))->whereNotIn('status', ['REJECTED'])->groupBy('order_no')->selectRaw('order_no, SUM(amount) a, COUNT(*) n')->get()->keyBy('order_no');
            foreach ($mref as $m) {
                $money = $r2(-(float) $m->v); if (abs($money) < 0.005) continue; $refundsMoney += $money; $ls = $byOrder[$m->order_id] ?? collect(); $p = $props[$m->order_id] ?? null;
                $onSale = $ls->contains(fn ($s) => $s->refunded_at || (float) $s->refund_loss_amount != 0.0 || $s->fk_id_refund_proposal || in_array($s->status, ['Refunded', 'Cancelled'], true));
                $saleAmt = $r2($ls->sum('total_amount_gbp'));
                if (! $onSale && ! $p) { $hidden[] = ['order' => $m->order_id, 'date' => $m->d, 'type' => $m->t, 'refund' => $money, 'sale' => $saleAmt, 'note' => $ls->isEmpty() ? 'order not in the sales' : ($saleAmt > 0 && $money < $saleAmt - 0.005 ? 'partial refund – the sale still shows as fully sold' : 'the sale still shows as sold')]; continue; }
                $toolAmt = $p ? $r2((float) $p->a) : $r2($ls->sum(fn ($s) => (float) $s->refund_loss_amount));
                if ($toolAmt > 0 && abs($toolAmt - $money) > 0.5) $diff[] = ['order' => $m->order_id, 'date' => $m->d, 'refund' => $money, 'in_tool' => $toolAmt, 'gap' => $r2($money - $toolAmt)];
            }
        }
        $set('HIDDEN_REFUND', $hidden, array_sum(array_column($hidden, 'refund')), $hidden ? count($hidden) . ' refund(s) paid back to buyers in the money report are not shown on their sale – the profit still counts them as sold.' : ($hasMoney ? 'Every refund in the money report is on its sale.' : 'No money report for this shop yet.'), '#/refunds', $hasMoney ? '' : 'NA');
        $set('REFUND_DIFF', $diff, array_sum(array_map(fn ($d) => abs($d['gap']), $diff)), $diff ? count($diff) . ' refund(s) where the marketplace paid back a different amount than the tool has.' : 'Refund amounts agree.', '#/refunds', $hasMoney ? '' : 'NA');

        // 3: open refund proposals
        $open = DB::table('t_sale_refund_proposals')->where('fk_id_branch', $branchId)->whereIn('status', ['PROPOSED', 'TO_CLASSIFY', 'UNKNOWN'])->where(fn ($w) => $w->whereBetween('d_refund', [$from, $to])->orWhere(fn ($x) => $x->whereNull('d_refund')->whereBetween('created_at', [$from, $to . ' 23:59:59'])))
            ->get(['id', 'order_no', 'sku', 'amount', 'status', 'f_sku_unknown', 'd_refund'])->map(fn ($p) => ['order' => $p->order_no, 'sku' => $p->sku, 'refund' => $r2($p->amount), 'date' => $p->d_refund, 'note' => (int) $p->f_sku_unknown ? 'SKU unknown' : strtolower((string) $p->status)])->all();
        $set('REFUND_OPEN', $open, array_sum(array_column($open, 'refund')), $open ? count($open) . ' refund(s) wait for a decision.' : 'No refund waits for a decision.', '#/refunds');

        // 4: refunded own-stock sales – did the item come back?
        $ref = (clone $sales)->where('fulfilment_channel', 'SELF')->where('f_stock_deducted', 1)->where(fn ($w) => $w->whereBetween('refunded_at', [$from, $to . ' 23:59:59'])->orWhere(fn ($x) => $x->where('status', 'Refunded')->whereBetween('d_order', [$from, $to])))
            ->get(['id', 'order_no', 'sku', 'qty', 'cost_gbp', 'qty_returned_unconfirmed', 'refunded_by_name']);
        $noRet = [];
        foreach ($ref as $s) {
            $back = (int) abs(DB::table('fin_lot_consumption')->where('fk_id_sale', $s->id)->where('qty', '<', 0)->sum('qty')) + (int) $s->qty_returned_unconfirmed;
            $wo = DB::table('fin_lot_consumption')->where('fk_id_sale', $s->id)->where('qty', '>', 0)->exists() && DB::table('t_stock_movements')->where('movement_type', 'written_off')->where('source_id', $s->id)->exists();
            if ($back < (int) $s->qty && ! $wo) $noRet[] = ['order' => $s->order_no, 'sku' => $s->sku, 'qty' => (int) $s->qty, 'back' => $back, 'cost' => $r2($s->cost_gbp), 'who' => $s->refunded_by_name];
        }
        $set('REFUND_NO_RETURN', $noRet, array_sum(array_column($noRet, 'cost')), $noRet ? count($noRet) . ' refunded sale(s) from own stock: the item is neither back in stock nor written off. Ask for the return or book the loss.' : 'Every refunded own-stock item is back or written off.', '#/part/3/returns');

        // 5: stock that left without a sale – products this shop sells
        $prods = (clone $sales)->where('d_order', '>=', date('Y-m-d', strtotime($from . ' -6 months')))->whereNotNull('fk_product_id')->distinct()->pluck('fk_product_id');
        $mv = DB::table('t_stock_movements as m')->leftJoin('t_product_vendors as p', 'p.id', '=', 'm.fk_id_product')->where('m.fk_id_ent', $ent)->whereIn('m.fk_id_product', $prods->all() ?: [0])->where('m.qty_change', '<', 0)
            ->whereNotIn('m.movement_type', self::NOT_A_LOSS)->whereBetween('m.created_at', [$from, $to . ' 23:59:59'])->get(['m.id', 'm.movement_type', 'm.qty_change', 'm.unit_cost_gbp', 'm.created_by', 'm.created_at', 'm.notes', 'p.SKU_VENDOR as sku']);
        $who = $users($mv->pluck('created_by'));
        $lost = $mv->map(fn ($m) => ['sku' => $m->sku, 'type' => str_replace('_', ' ', $m->movement_type), 'qty' => (int) $m->qty_change, 'cost' => $r2(abs((int) $m->qty_change) * (float) $m->unit_cost_gbp), 'who' => $who[$m->created_by] ?? ('#' . $m->created_by), 'date' => substr((string) $m->created_at, 0, 10), 'note' => mb_substr((string) $m->notes, 0, 80)])->all();
        $byWho = collect($lost)->groupBy('who')->map(fn ($g) => $g->count())->sortDesc();
        $set('STOCK_OUT_NO_SALE', $lost, array_sum(array_column($lost, 'cost')), $lost ? count($lost) . ' stock move(s) out of this shop\'s products without a sale' . ($byWho->count() ? ' – by ' . $byWho->map(fn ($n, $w) => "$w ($n)")->take(4)->implode(', ') : '') . '. Each must have a reason and a photo.' : 'No unit of this shop\'s products left the stock without a sale.', '#/stock');

        // 6: stock taken for a sale that is cancelled / gone
        $so = DB::table('t_stock_movements as m')->leftJoin('t_sales as s', 's.id', '=', 'm.source_id')->where('m.fk_id_ent', $ent)->where('m.movement_type', 'sale_out')->where('m.source_type', 'SALE')->whereBetween('m.created_at', [$from, $to . ' 23:59:59'])
            ->where(fn ($w) => $w->whereNull('s.id')->orWhere(fn ($x) => $x->where('s.fk_id_branch', $branchId)->whereIn('s.status', ['Cancelled'])))
            ->where(fn ($w) => $w->whereNull('s.id')->orWhere('s.fk_id_branch', $branchId))->get(['m.id', 'm.source_id', 'm.qty_change', 'm.unit_cost_gbp', 's.order_no', 's.sku', 's.status', 'm.created_by']);
        $so = $so->filter(fn ($m) => $m->order_no !== null || ! DB::table('t_sales')->where('id', $m->source_id)->exists())->filter(fn ($m) => ! DB::table('fin_lot_consumption')->where('fk_id_sale', $m->source_id)->where('qty', '<', 0)->exists());
        $w2 = $users($so->pluck('created_by'));
        $x = $so->map(fn ($m) => ['order' => $m->order_no ?: 'sale #' . $m->source_id . ' (deleted)', 'sku' => $m->sku, 'qty' => (int) $m->qty_change, 'cost' => $r2(abs((int) $m->qty_change) * (float) $m->unit_cost_gbp), 'note' => $m->status ?: 'sale gone', 'who' => $w2[$m->created_by] ?? ''])->values()->all();
        $set('SALE_OUT_NOT_SOLD', $x, array_sum(array_column($x, 'cost')), $x ? count($x) . ' unit move(s) taken off for sales that were cancelled or removed – the units are not back.' : 'Every unit taken for a sale belongs to a live sale.', '#/stock');

        // 7: cancelled with stock still deducted
        $c = (clone $sales)->where('status', 'Cancelled')->where('f_stock_deducted', 1)->whereBetween('d_order', [$from, $to])->get(['id', 'order_no', 'sku', 'qty', 'cost_gbp']);
        $c = $c->filter(fn ($s) => ! DB::table('fin_lot_consumption')->where('fk_id_sale', $s->id)->where('qty', '<', 0)->exists())->map(fn ($s) => ['order' => $s->order_no, 'sku' => $s->sku, 'qty' => (int) $s->qty, 'cost' => $r2($s->cost_gbp)])->values()->all();
        $set('CANCELLED_STOCK', $c, array_sum(array_column($c, 'cost')), $c ? count($c) . ' cancelled order line(s) still have their stock taken off.' : 'No cancelled order holds stock.', '#/stock');

        // 8: sold from own stock, nothing taken off
        $ns = (clone $sales)->where('status', 'Confirmed')->where('fulfilment_channel', 'SELF')->where('f_stock_deducted', 0)->whereBetween('d_order', [$from, $to])->get(['order_no', 'sku', 'qty', 'total_amount_gbp'])
            ->map(fn ($s) => ['order' => $s->order_no, 'sku' => $s->sku, 'qty' => (int) $s->qty, 'sale' => $r2($s->total_amount_gbp)])->all();
        $set('SALE_NO_STOCK', $ns, array_sum(array_column($ns, 'sale')), $ns ? count($ns) . ' confirmed own-stock sale line(s) took nothing off the stock – the stock figure is too high.' : 'Every own-stock sale took its units off.', '#/confirm');

        // 9 + 10: three-way match orders ↔ money
        $mo = self::moneyLines($ent, $branchId, $from, $to)->where('transaction_type', 'Order')->whereNotNull('order_id')->groupBy('order_id')->selectRaw('order_id, SUM(amount) v, MIN(DATE(COALESCE(posted_date, deposit_date, settlement_end))) d')->get();
        $known = DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->whereIn('order_no', $mo->pluck('order_id')->all() ?: ['-'])->distinct()->pluck('order_no')->map(fn ($o) => strtolower((string) $o))->flip();
        $out1 = $mo->filter(fn ($m) => ! isset($known[strtolower((string) $m->order_id)]))->map(fn ($m) => ['order' => $m->order_id, 'date' => $m->d, 'money' => $r2($m->v)])->values()->all();
        $set('MONEY_NOT_IN_SALES', $out1, array_sum(array_column($out1, 'money')), $out1 ? count($out1) . ' order(s) the marketplace paid for are not in the sales of the tool – import the orders file, or these were sold outside the books.' : ($hasMoney ? 'Every paid order is in the sales.' : 'No money report for this shop yet.'), '#/sales-import', $hasMoney ? '' : 'NA');
        $grace = date('Y-m-d', strtotime($to . ' +21 days')) < date('Y-m-d');
        if (! $hasMoney || ! $grace) $set('SALES_NO_MONEY', [], 0, ! $hasMoney ? 'No money report for this shop yet.' : 'Checked 21 days after the month ends (payouts come late).', null, 'NA');
        else {
            $paid = DB::table('fin_settlement_lines')->where('company_id', $ent)->where('branch_id', $branchId)->whereNotNull('order_id')->distinct()->pluck('order_id')->map(fn ($o) => strtolower((string) $o))->flip();
            $nm = (clone $sales)->where('status', 'Confirmed')->whereBetween('d_order', [$from, $to])->groupBy('order_no')->selectRaw('order_no, SUM(total_amount_gbp) v, MIN(d_order) d')->get()
                ->filter(fn ($s) => ! isset($paid[strtolower((string) $s->order_no)]))->map(fn ($s) => ['order' => $s->order_no, 'date' => $s->d, 'sale' => $r2($s->v)])->values()->all();
            $set('SALES_NO_MONEY', $nm, array_sum(array_column($nm, 'sale')), $nm ? count($nm) . ' sold order(s) have no money from the marketplace in any money file.' : 'Every sold order has its money.', '#/settlements?shop=' . $branchId);
        }

        // 11: below cost
        $bc = (clone $sales)->where('status', 'Confirmed')->whereBetween('d_order', [$from, $to])->where('cost_gbp', '>', 0)->whereColumn('total_amount_gbp', '<', 'cost_gbp')->get(['order_no', 'sku', 'qty', 'total_amount_gbp', 'cost_gbp', 'created_by'])
            ->map(fn ($s) => ['order' => $s->order_no, 'sku' => $s->sku, 'sale' => $r2($s->total_amount_gbp), 'cost' => $r2($s->cost_gbp), 'gap' => $r2((float) $s->cost_gbp - (float) $s->total_amount_gbp)])->all();
        $set('BELOW_COST', $bc, array_sum(array_column($bc, 'gap')), $bc ? count($bc) . ' sale line(s) sold for less than they cost (before fees).' : 'No line sold below cost.', '#/audit/profit');

        $list = []; foreach (array_keys(self::WATCH) as $k) $list[] = $out[$k];
        return ['checks' => $list, 'red' => count(array_filter($list, fn ($c) => $c['status'] === 'RED')), 'at_risk' => round(array_sum(array_map(fn ($c) => $c['status'] === 'RED' ? $c['amount'] : 0, $list)), 2), 'refunds_money' => round($refundsMoney, 2)];
    }

    // ───────────── the page ─────────────
    public static function page(int $ent, int $branchId, string $month, bool $save = true): array
    {
        self::m($month); $s = self::shop($ent, $branchId);
        $close = CloseService::page($ent, $branchId, $month);
        $docs = self::docs($ent, $branchId, $month); $fixed = self::fixed($ent, $branchId, $month); $w = self::watch($ent, $branchId, $month);
        $F = $close['figures']; $ratios = self::ratios($ent, $F, $w['refunds_money'], $fixed['orders']);
        $missing = count(array_filter($docs, fn ($d) => $d['state'] === 'MISSING'));
        $shares = $close['shares'] ?? null;
        $d = ['shop' => ['id' => (int) $s->id, 'name' => $s->shop_name], 'month' => $month, 'month_name' => $close['month_name'], 'status' => $close['status'], 'ended' => $close['ended'], 'base' => $F['base'] ?? Fx::base($ent),
            'docs' => $docs, 'docs_missing' => $missing, 'figures' => $F, 'fixed' => $fixed, 'shares' => $shares, 'close_red' => $close['red'], 'close_checks' => count($close['checks']),
            'ratios' => $ratios, 'watch' => $w['checks'], 'red' => $w['red'], 'at_risk' => $w['at_risk'], 'refunds_money' => $w['refunds_money'], 'va_share' => $close['va_share'] ?? null,
            'banks' => DB::table('fin_bank_accounts')->where('company_id', $ent)->where('is_active', 1)->orderBy('id')->get(['id', 'bank_name', 'account_label', 'currency'])->map(fn ($b) => ['id' => (int) $b->id, 'label' => trim(($b->account_label ?: $b->bank_name) . ' · ' . $b->currency, ' ·')])->all()];
        if ($save) self::save($ent, $branchId, $month, $d);
        return $d;
    }

    private static function save(int $ent, int $branchId, string $month, array $d): void
    {
        $sum = collect($d['watch'])->where('status', 'RED')->map(fn ($c) => $c['count'] . '× ' . $c['title'])->implode("\n");
        DB::table('shop_month_runs')->updateOrInsert(['fk_id_branch' => $branchId, 'period' => $month], ['fk_id_ent' => $ent, 'sales' => (float) ($d['figures']['sales'] ?? 0), 'profit' => (float) ($d['figures']['profit'] ?? 0),
            'left_for_company' => (float) ($d['shares']['left_for_company'] ?? $d['figures']['profit'] ?? 0), 'docs_missing' => $d['docs_missing'], 'red' => $d['red'], 'at_risk' => $d['at_risk'], 'summary' => $sum ?: null, 'checked_at' => now()]);
        $key = [$branchId, $month];
        if ($d['red']) { $id = TaskEngine::open('SHOP_WATCH', $key, mb_substr("{$d['shop']['name']} {$d['month_name']}: {$d['red']} watch check(s) red, " . number_format($d['at_risk'], 2) . ' at risk', 0, 255),
                ['ent' => $ent, 'module' => 't_branches', 'record_id' => $branchId, 'fix_url' => "#/shop-month/$branchId/$month", 'description' => $sum, 'amount_gbp' => $d['at_risk']]);
            if ($id) DB::table('tasks')->where('id', $id)->update(['title' => mb_substr("{$d['shop']['name']} {$d['month_name']}: {$d['red']} watch check(s) red, " . number_format($d['at_risk'], 2) . ' at risk', 0, 255), 'amount_gbp' => $d['at_risk']]); }
        else TaskEngine::close('SHOP_WATCH', $key, 'No watch check is red any more');
    }

    /** Overview: shops × the last $months months from the saved runs, with Month close's state. */
    public static function overview(int $ent, int $months = 6): array
    {
        $ms = []; for ($i = 0; $i < $months; $i++) $ms[] = date('Y-m', strtotime(date('Y-m-01') . " -$i month"));
        $shops = DB::table('t_branches')->where('fk_id_ent', $ent)->where(fn ($w) => $w->whereNull('f_active')->orWhere('f_active', 1))->orderBy('shop_name')->get(['id', 'shop_name']);
        $runs = DB::table('shop_month_runs')->where('fk_id_ent', $ent)->whereIn('period', $ms)->get()->keyBy(fn ($r) => $r->fk_id_branch . '|' . $r->period);
        $close = DB::table('aud_runs')->where('fk_id_ent', $ent)->whereIn('period_month', $ms)->where('status', '<>', 'SUPERSEDED')->orderBy('version')->get()->keyBy(fn ($r) => $r->fk_id_branch . '|' . $r->period_month);
        return ['months' => array_map(fn ($m) => ['key' => $m, 'name' => date('M Y', strtotime($m . '-01'))], $ms),
            'shops' => $shops->map(fn ($s) => ['id' => (int) $s->id, 'name' => $s->shop_name, 'cells' => array_map(function ($m) use ($s, $runs, $close) { $r = $runs[$s->id . '|' . $m] ?? null;
                return ['month' => $m, 'close' => $close[$s->id . '|' . $m]->status ?? 'OPEN', 'checked' => (bool) $r, 'profit' => $r ? (float) $r->profit : null, 'sales' => $r ? (float) $r->sales : null, 'red' => $r ? (int) $r->red : null, 'at_risk' => $r ? (float) $r->at_risk : null, 'docs_missing' => $r ? (int) $r->docs_missing : null, 'at' => $r->checked_at ?? null]; }, $ms)])->values()->all()];
    }

    /** Every month of one shop that was checked – its own record. */
    public static function history(int $ent, int $branchId): array
    {
        $s = self::shop($ent, $branchId);
        return ['shop' => ['id' => (int) $s->id, 'name' => $s->shop_name], 'rows' => DB::table('shop_month_runs')->where('fk_id_branch', $branchId)->orderByDesc('period')->get()->map(fn ($r) => ['month' => $r->period, 'name' => date('M Y', strtotime($r->period . '-01')),
            'sales' => (float) $r->sales, 'profit' => (float) $r->profit, 'left' => (float) $r->left_for_company, 'red' => (int) $r->red, 'at_risk' => (float) $r->at_risk, 'docs_missing' => (int) $r->docs_missing, 'summary' => $r->summary, 'at' => (string) $r->checked_at,
            'close' => CloseService::run($ent, $branchId, $r->period)->status ?? 'OPEN'])->all()];
    }

    /** Night: this month and last month of every shop with activity. */
    public static function nightly(int $ent): int
    {
        $n = 0;
        foreach (DB::table('t_branches')->where('fk_id_ent', $ent)->pluck('id') as $b)
            foreach ([date('Y-m', strtotime(date('Y-m-01') . ' -1 month')), date('Y-m')] as $m) {
                [$f, $t] = self::m($m); if (! CloseService::hasActivity($ent, (int) $b, $f, $t)) continue;
                try { self::page($ent, (int) $b, $m); $n++; } catch (\Throwable $e) { report($e); }
            }
        return $n;
    }

    // ───────────── the month pack (PDF) ─────────────
    public static function pdf(int $ent, int $branchId, string $month): array
    {
        $d = self::page($ent, $branchId, $month, false); $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); $mo = fn ($v) => ($v < 0 ? '−' : '') . number_format(abs((float) $v), 2); $F = $d['figures'];
        $ref = Brand::ref();
        $h = '<html><head><meta charset="utf-8"><style>body{font-family:"DejaVu Sans";font-size:10px;color:#1d2430}h1{font-size:17px;margin:0 0 2px}h2{font-size:12px;margin:14px 0 5px;border-bottom:1px solid #ccd;padding-bottom:2px}table{width:100%;border-collapse:collapse}td,th{padding:3px 5px;border-bottom:1px solid #e3e6ee;text-align:left;vertical-align:top}.n{text-align:right;white-space:nowrap}.r{color:#b42318;font-weight:bold}.g{color:#16794a}.t td{font-weight:bold;border-top:1px solid #889}.m{color:#667}</style></head><body>'
            . Brand::img($ent, 18) . '<h1>' . $e($d['shop']['name']) . ' · ' . $e($d['month_name']) . '</h1><div class="m">Shop month file · Month close: ' . $e(strtolower($d['status'])) . ' · ' . $e($d['base']) . ' · made ' . date('d-m-Y H:i') . '</div>'
            . '<h2>1. Papers of the month</h2><table>' . implode('', array_map(fn ($x) => '<tr><td>' . $e($x['title']) . '</td><td class="' . ($x['state'] === 'MISSING' ? 'r' : ($x['state'] === 'OPTIONAL' ? 'm' : 'g')) . '">' . ['AUTO' => '✓ in the tool', 'FILE' => '✓ file kept', 'PART' => 'part', 'MISSING' => '✗ missing', 'OPTIONAL' => '–'][$x['state']] . '</td><td class="m">' . $e($x['auto'] ?: implode(', ', array_column($x['files'], 'name'))) . '</td></tr>', $d['docs'])) . '</table>'
            . '<h2>2. Money of the month</h2><table><tr><td>Sales (confirmed, ' . (int) ($F['units'] ?? 0) . ' units, ' . $d['fixed']['orders'] . ' orders)</td><td class="n">' . $mo($F['sales'] ?? 0) . '</td></tr><tr><td>Cost of goods</td><td class="n">' . $mo(-($F['cost_of_goods'] ?? 0)) . '</td></tr><tr class="t"><td>Gross profit</td><td class="n">' . $mo($F['gross'] ?? 0) . '</td></tr>'
            . '<tr><td>Marketplace fees, shipping, refunds and ads (money files)</td><td class="n">' . $mo($F['marketplace_net'] ?? 0) . '</td></tr><tr><td>Shop expenses (incl. rent and handling booked)</td><td class="n">' . $mo(-($F['shop_expenses'] ?? 0)) . '</td></tr><tr class="t"><td>Profit of the shop</td><td class="n">' . $mo($F['profit'] ?? 0) . '</td></tr>'
            . implode('', array_map(fn ($w) => '<tr' . (! empty($w['total']) ? ' class="t"' : '') . '><td>' . $e($w['label']) . '</td><td class="n">' . $mo($w['amount']) . '</td></tr>', $d['shares']['waterfall'] ?? [])) . '</table>'
            . '<h2>3. Ratios</h2><table>' . implode('', array_map(fn ($r) => '<tr><td>' . $e($r['label']) . '</td><td class="n ' . ($r['ok'] === false ? 'r' : ($r['ok'] ? 'g' : '')) . '">' . ($r['value'] === null ? '–' : (! empty($r['money']) ? $mo($r['value']) : $r['value'] . '%')) . '</td><td class="m">' . ($r['bench'] !== null ? ($r['dir'] === 'max' ? 'at most ' : 'at least ') . $r['bench'] . '%' : '') . '</td></tr>', $d['ratios'])) . '</table>'
            . '<h2>4. Watch checks – ' . $d['red'] . ' red, ' . $mo($d['at_risk']) . ' at risk</h2><table>' . implode('', array_map(fn ($c) => '<tr><td>' . $e($c['title']) . '<div class="m">' . $e($c['detail']) . '</div>' . ($c['lines'] && $c['status'] === 'RED' ? '<div class="m">' . $e(implode(' · ', array_map(fn ($l) => implode(' ', array_filter(array_map('strval', $l), fn ($v) => $v !== '')), array_slice($c['lines'], 0, 12)))) . '</div>' : '') . '</td><td class="n ' . ($c['status'] === 'RED' ? 'r' : 'g') . '">' . ($c['status'] === 'RED' ? $c['count'] . ' · ' . $mo($c['amount']) : ($c['status'] === 'NA' ? '–' : '✓')) . '</td></tr>', $d['watch'])) . '</table>'
            . '<div class="m" style="margin-top:12px">' . $e(Brand::line($ref)) . '</div></body></html>';
        $o = new Options(); $o->set('isRemoteEnabled', false); $o->set('defaultFont', 'DejaVu Sans');
        $p = new Dompdf($o); $p->loadHtml(Brand::stamp($h, 210, 297, $ent), 'UTF-8'); $p->setPaper('A4'); $p->render();
        return [$p->output(), preg_replace('/[^A-Za-z0-9 _.-]/', '', $d['shop']['name']) . ' ' . $month . ' shop month file.pdf'];
    }
}
