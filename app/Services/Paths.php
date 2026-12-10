<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 4.1 (owner 04-12-2026): a step-by-step path for each of the 7 jobs of the simple menu. One decision per step, "Next";
 * every step is read from the live state – what is already done is ticked by itself ("nothing left") and the count says what is left;
 * "Open" takes the person to the real screen with the path bar above it (Back · Next · Skip with a reason); the path is kept per person
 * (resumable) and ends with what was done, with its links. Built on the screens that exist – the path only leads through them.
 */
class Paths
{
    /** job → [title, about, the job name in the simple menu] */
    public const JOBS = [
        'buy' => ['Buy', 'From what to order to the goods on their way', 'Buy'],
        'receive' => ['Receive', 'Goods in, on the shelf, counted', 'Receive'],
        'listings' => ['Listings', 'Every product ready and listed', 'Listings'],
        'send' => ['Send orders', 'Every order picked, packed and handed over', 'Send orders'],
        'returns' => ['Returns', 'Parcels back, refunds and buyers answered', 'Returns'],
        'money' => ['Money', 'Bank, marketplace money and payments in order', 'Money'],
        'close' => ['Close month', 'Last month checked and locked', 'Close month'],
    ];

    private static function c(callable $q): ?int { try { return (int) $q(); } catch (\Throwable $e) { report($e); return null; } }

    /** The steps of a job: [key, question, why, screen, left (null = cannot be counted, the person decides)] */
    public static function steps(string $job, int $ent, object $u): array
    {
        $T = fn (string $t) => DB::table($t);
        $shops = Perm::shops($u); $mine = fn ($q, $col) => $shops === null ? $q : $q->whereIn($col, $shops ?: [0]);
        $lastMonth = date('Y-m', strtotime('first day of last month'));
        return match ($job) {
            'buy' => [
                ['order', 'What must be ordered now?', 'The order board (ICC) works it out from sales, stock and lead time – order what is red first.', '#/icc', self::c(fn () => $T('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->whereIn('icc_status', ['RED', 'YELLOW'])->count())],
                ['po', 'Are the new purchase orders sent to the suppliers?', 'A PO still open (not received) is followed up here.', '#/list/t_src_po', self::c(fn () => $T('t_src_po')->where('fk_id_ent', $ent)->where('f_active', 1)->whereNotIn('status', ['RECEIVED', 'CLOSED', 'CANCELLED'])->count())],
                ['pay', 'Which supplier payments are due?', 'Pay what is due – above the limit a second person approves it.', '#/buying', self::c(fn () => $T('t_src_payment_terms')->where('fk_id_ent', $ent)->where('status', 'DUE')->where(fn ($w) => $w->whereNull('due_date')->orWhere('due_date', '<=', date('Y-m-d', strtotime('+7 days'))))->count())],
                ['ship', 'Where are the goods on their way?', 'Shipments not arrived yet – check the dates with the forwarder.', '#/src-transit', self::c(fn () => $T('t_src_shipments')->where('fk_id_ent', $ent)->whereNotIn('status', ['ARRIVED', 'RECEIVED', 'CLOSED', 'CANCELLED'])->count())],
            ],
            'receive' => [
                ['in', 'What arrived and is not received yet?', 'Arrived shipments become stock only when they are received (GRN).', '#/list/t_src_shipments', self::c(fn () => $T('t_src_shipments')->where('fk_id_ent', $ent)->where('status', 'ARRIVED')->count())],
                ['putaway', 'What waits in Receiving to be put on a shelf?', 'Units in Receiving cannot be picked.', '#/putaway', self::c(fn () => (int) DB::table('fin_lot_balances as b')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->where('l.company_id', $ent)->where('c.kind', 'RECEIVING')->where('b.qty', '>', 0)->sum('b.qty'))],
                ['count', 'Which stock counts are open?', 'Finish and approve the counts – the shelf and the books stay equal.', '#/stock/counts', self::c(fn () => $T('t_stock_counts')->where('fk_id_ent', $ent)->whereNotIn('status', ['APPROVED', 'POSTED', 'CANCELLED', 'CLOSED'])->count())],
                ['held', 'What is held (damaged, returned, kept apart)?', 'Decide for each: back on the shelf, or written off.', '#/stock/held', self::c(fn () => (int) DB::table('fin_lot_balances as b')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->where('l.company_id', $ent)->whereIn('c.kind', ['DAMAGED', 'QUARANTINE', 'RETURNS', 'MISSING'])->where('b.qty', '>', 0)->sum('b.qty'))],
            ],
            'listings' => [
                ['ready', 'Which of our own products miss something to be listed?', 'Picture, EAN, price, parcel size and weight, text – fill them right in the line.', '#/listing-ready', null],
                ['notlisted', 'Which products are not listed in a shop yet?', 'Make the listing file of a shop from what the tool knows.', '#/not-listed', null],
                ['notlive', 'Which listings are not live?', 'Suppressed or inactive listings sell nothing.', '#/list/listing', self::c(fn () => $mine($T('t_product_listings')->where('fk_id_ent', $ent)->where('f_active', 1)->where(fn ($w) => $w->whereNull('status')->orWhere('status', '<>', 'ACTIVE')), 'fk_id_branch')->count())],
                ['qty', 'Does each shop show the quantity we really have?', 'A shop showing more than we have sells what we cannot send.', '#/shop-stock-check', null],
            ],
            'send' => [
                ['short', 'Which orders are short of stock?', 'Cover them from the pool or another place – or tell the buyer.', '#/stock/pool', self::c(fn () => $mine($T('t_sales')->where('fk_id_ent', $ent)->where('wh_status', 'SHORT'), 'fk_id_branch')->count())],
                ['pick', 'What is to pick?', 'Pick list by shelf order.', '#/work', self::c(fn () => $mine($T('t_sales')->where('fk_id_ent', $ent)->where('wh_status', 'RESERVED'), 'fk_id_branch')->count())],
                ['pack', 'What is to pack?', 'Pack, weigh, label.', '#/work', self::c(fn () => $mine($T('t_sales')->where('fk_id_ent', $ent)->whereIn('wh_status', ['PICKING', 'PICKED']), 'fk_id_branch')->count())],
                ['handover', 'What is ready for the courier?', 'Scan each parcel at the handover.', '#/work', self::c(fn () => $mine($T('t_sales')->where('fk_id_ent', $ent)->where('wh_status', 'PACKED'), 'fk_id_branch')->count())],
                ['late', 'Is any order late?', 'Past its dispatch-by date – send it first or tell the buyer.', '#/orders', self::c(fn () => $mine($T('t_sales')->where('fk_id_ent', $ent)->whereIn('wh_status', ['RESERVED', 'SHORT', 'PICKING', 'PICKED', 'PACKED'])->whereNotNull('dispatch_by')->where('dispatch_by', '<', now()), 'fk_id_branch')->count())],
            ],
            'returns' => [
                ['inspect', 'Which returned parcels are not looked at yet?', 'Say the condition of each: back on the shelf, damaged or missing.', '#/returns', self::c(fn () => $T('t_sale_returns')->where('fk_id_ent', $ent)->whereNull('condition_code')->count())],
                ['refund', 'Which refunds wait for a decision?', 'Agree, reduce or refuse each refund.', '#/refunds', self::c(fn () => $mine($T('t_sale_refund_proposals')->whereIn('fk_id_branch', DB::table('t_branches')->where('fk_id_ent', $ent)->pluck('id'))->whereIn('status', ['PROPOSED', 'UNKNOWN']), 'fk_id_branch')->count())],
                ['cases', 'Which buyers wait for an answer?', 'Open customer cases of the shops.', '#/list/customer_case', self::c(fn () => DB::table('t_sale_order_reminders as r')->join('t_sales as s', 's.id', '=', 'r.fk_id_t_sale_orders')->where('s.fk_id_ent', $ent)->where('r.e_status', 'PENDING')->when($shops !== null, fn ($q) => $q->whereIn('s.fk_id_branch', $shops ?: [0]))->count())],
            ],
            'money' => [
                ['bankfile', 'Is the latest bank file in?', 'Drop the bank statements of every account (Import anything).', '#/import', self::c(fn () => $T('tasks')->where('rule_code', 'FIN_BANK_STALE')->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->count())],
                ['bank', 'Which bank lines are not sorted out?', 'Match or say what each line is – the sure ones were matched by themselves.', '#/bank', self::c(fn () => $T('fin_bank_transactions')->where('company_id', $ent)->where('match_status', 'UNMATCHED')->count())],
                ['statements', 'Which marketplace money files are not booked?', 'Book the loaded statements.', '#/settlements', self::c(fn () => $T('mo_settlements')->where('fk_id_ent', $ent)->where('status', 'LOADED')->count())],
                ['approvals', 'What waits for an approval?', 'Money above a limit waits for a second person – never your own.', '#/approvals', self::c(fn () => $T('sys_approvals')->where('fk_id_ent', $ent)->where('status', 'PENDING')->where('requested_by', '<>', $u->id)->count())],
                ['captured', 'Is the money brought in by captures booked?', 'Amounts captured on a PO, payment or expense – Booked / Not needed.', '#/captures', self::c(fn () => count(CaptureLog::todayLines($u, $ent)))],
            ],
            'close' => [
                ['sales', "Are the sales of $lastMonth confirmed?", 'Each shop\'s month of sales is confirmed before it is closed.', '#/sales', self::c(fn () => $T('t_sale_imports')->where('fk_id_ent', $ent)->where('status', 'Pending')->where('period_year', (int) substr($lastMonth, 0, 4))->where('period_month', (int) substr($lastMonth, 5, 2))->count())],
                ['money', 'Are the bank lines and the marketplace money of the month in order?', 'Unmatched bank lines and unbooked statements make the month wrong.', '#/bank', self::c(fn () => $T('fin_bank_transactions')->where('company_id', $ent)->where('match_status', 'UNMATCHED')->where('txn_date', '<', date('Y-m-01'))->count() + $T('mo_settlements')->where('fk_id_ent', $ent)->where('status', 'LOADED')->count())],
                ['checks', 'Are the close checks of every shop green?', 'Close month shows each shop\'s checks; fix the red ones or waive them with a reason.', '#/close', self::c(fn () => self::closeLeft($ent, $lastMonth, false))],
                ['lock', "Is $lastMonth locked?", 'A locked month cannot be changed – the partners\' shares are worked out from it.', '#/close', self::c(fn () => self::closeLeft($ent, $lastMonth, true))],
            ],
            default => throw new \InvalidArgumentException('No such job.'),
        };
    }

    /** Close month of last month, per shop with activity: shops with a RED check (checks) or not LOCKED yet (lock). */
    private static function closeLeft(int $ent, string $month, bool $lock): int
    {
        $from = $month . '-01'; $to = date('Y-m-t', strtotime($from)); $n = 0;
        foreach (DB::table('t_branches')->where('fk_id_ent', $ent)->pluck('id') as $b) {
            if (! CloseService::hasActivity($ent, (int) $b, $from, $to)) continue;
            $locked = (CloseService::run($ent, (int) $b, $month)->status ?? 'OPEN') === 'LOCKED';
            if ($lock) { $n += $locked ? 0 : 1; continue; }
            if (! $locked && collect(CloseService::evaluate($ent, (int) $b, $month))->contains(fn ($c) => ($c['status'] ?? '') === 'RED' && empty($c['waived']))) $n++;
        }
        return $n;
    }

    private static function state(object $u, int $ent, string $job): object
    {
        $w = ['user_id' => $u->id, 'fk_id_ent' => $ent, 'job' => $job];
        $s = DB::table('sys_paths')->where($w)->first();
        if (! $s) { DB::table('sys_paths')->insert($w + ['step' => 0, 'started_at' => now(), 'updated_at' => now()]); $s = DB::table('sys_paths')->where($w)->first(); }
        return $s;
    }

    /** The path as it stands: every step with what is left (read now), the current one, what was skipped and why. */
    public static function show(object $u, int $ent, string $job, bool $write = false): array
    {
        if (! isset(self::JOBS[$job])) throw new \InvalidArgumentException('No such job.');
        if (! in_array($job, self::mine($u), true)) throw new \InvalidArgumentException('This job is not in your menu.');
        $steps = self::steps($job, $ent, $u);
        $s = $write ? self::state($u, $ent, $job) : DB::table('sys_paths')->where(['user_id' => $u->id, 'fk_id_ent' => $ent, 'job' => $job])->first();
        $skipped = json_decode((string) ($s->skipped_json ?? ''), true) ?: []; $start = json_decode((string) ($s->start_json ?? ''), true) ?: [];
        $rows = []; foreach ($steps as $i => [$key, $ask, $why, $screen, $left]) $rows[] = ['i' => $i, 'key' => $key, 'ask' => $ask, 'why' => $why, 'screen' => $screen, 'left' => $left,
            'done' => $left === 0, 'skipped' => $skipped[$key] ?? null, 'at_start' => $start[$key] ?? null];
        [$title, $about] = self::JOBS[$job];
        $cur = min((int) ($s->step ?? 0), count($rows));
        return ['job' => $job, 'title' => $title, 'about' => $about, 'steps' => $rows, 'step' => $cur, 'finished' => (bool) ($s->finished_at ?? null) || $cur >= count($rows),
            'left' => count(array_filter($rows, fn ($r) => ! $r['done'] && ! $r['skipped'])), 'started_at' => $s->started_at ?? null];
    }

    /** Back / Next / Skip (with a reason) / Again. */
    public static function move(object $u, int $ent, string $job, string $go, ?string $reason = null): array
    {
        $p = self::show($u, $ent, $job, true); $n = count($p['steps']); $s = self::state($u, $ent, $job); $step = (int) $s->step;
        $skipped = json_decode((string) ($s->skipped_json ?? ''), true) ?: []; $upd = ['updated_at' => now()];
        if ($go === 'again') { $upd += ['step' => 0, 'skipped_json' => null, 'finished_at' => null, 'started_at' => now(), 'start_json' => json_encode(array_column($p['steps'], 'left', 'key'))]; }
        elseif ($go === 'back') $upd['step'] = max(0, $step - 1);
        elseif ($go === 'next' || $go === 'skip') {
            if ($go === 'skip') { if (trim((string) $reason) === '') throw new \InvalidArgumentException('Say why this step is skipped.'); $skipped[$p['steps'][$step]['key'] ?? 'x'] = mb_substr(trim((string) $reason), 0, 200); $upd['skipped_json'] = json_encode($skipped); }
            $upd['step'] = min($n, $step + 1); if ($upd['step'] >= $n) $upd['finished_at'] = now();
        } else throw new \InvalidArgumentException('Back, Next or Skip.');
        if (! $s->start_json && $go !== 'again') $upd['start_json'] = json_encode(array_column($p['steps'], 'left', 'key'));      // what was left when the path started – the end shows what was done
        DB::table('sys_paths')->where('id', $s->id)->update($upd);
        return self::show($u, $ent, $job);
    }

    /** The jobs whose screens the person's menu has (a path only leads through screens he may open). */
    public static function mine(object $u): array
    {
        try { $secs = collect(\App\Http\Controllers\AppController::menu((string) $u->role_code))->filter(fn ($s) => ! empty($s['items']))->pluck('name')->all(); } catch (\Throwable $e) { report($e); return array_keys(self::JOBS); }
        $jobs = collect(config('menu_help.jobs'))->filter(fn ($g) => ! empty($g['path']) && array_intersect($g['sections'], $secs))->pluck('path')->all();
        return $jobs;
    }

    /** The paths for the person (only the jobs his menu has), with what is left in each. */
    public static function all(object $u, int $ent): array
    {
        $out = []; $mine = self::mine($u);
        foreach (self::JOBS as $k => [$title, $about]) { if (! in_array($k, $mine, true)) continue; try { $p = self::show($u, $ent, $k); } catch (\Throwable $e) { report($e); continue; }
            $out[] = ['job' => $k, 'title' => $title, 'about' => $about, 'left' => $p['left'], 'steps' => count($p['steps']), 'step' => $p['step'], 'finished' => $p['finished'], 'started' => (bool) $p['started_at']]; }
        return $out;
    }
}
