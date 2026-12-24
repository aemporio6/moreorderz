<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Owner 24-12 18:17: the stock goes to the marketplaces by itself. The right quantity is worked out by ListingQty (available − buffer ÷ pack, bundles by their scarcest part);
 * this service decides WHEN it goes, keeps what went (old → new) and stops itself when something looks wrong.
 *   Steps of a shop: OFF → SHOW (it only writes down what it would send) → FEW (at most 5 chosen listings) → ON (the whole shop). Each step is the Owner's press.
 *   Every 2 minutes the shops that are not OFF are looked at once: whatever changed the stock (a sale, goods received, a count, a return, a reservation) shows as a difference. A full check with the marketplace every night.
 *   Brakes: more than 30 % of a shop's listings going to 0 in one run = nothing leaves, a person looks · a listing without a product, or whose product never had stock in the tool, is never touched ·
 *   one STOP for everything · refused 3 times = a task.
 * The connection of a marketplace is a StockSender; none is there yet (the owner wants the connections last), so a real shop cannot go past SHOW. The practice copy has a stand-in.
 */
class StockSend
{
    public const STAGES = ['OFF' => 'Off', 'SHOW' => 'Only show', 'FEW' => 'Five listings', 'ON' => 'Whole shop'];
    public const FEW = 5;
    public const ZERO_PCT = 30;
    public const ZERO_MIN = 5;
    public const TRIES = 3;
    private const LIMIT = 200;      // how many go out in one run of a shop

    /** Tests and, later, the connections put their sender here: shop id => ?StockSender. */
    public static ?\Closure $senders = null;

    public static function sender(int $shop): ?StockSender { if (self::$senders) return (self::$senders)($shop); return Sandbox::site() ? new StockSenderPractice : null; }

    public static function stopped(): bool { return Settings::get('STOCK_SEND_STOP', 0, '0') === '1'; }

    /** This listing already goes out by itself – no file and no task for it. */
    public static function covers(int $shop, int $listing): bool
    {
        if (self::stopped()) return false; $s = DB::table('stock_send_shops')->where('fk_id_branch', $shop)->whereNull('held_at')->whereIn('stage', ['FEW', 'ON'])->first(); if (! $s || ! self::sender($shop)) return false;
        return $s->stage === 'ON' || in_array($listing, array_map('intval', json_decode((string) $s->few_json, true) ?: []), true);
    }

    // ---------- what would go ----------

    /** Every active merchant listing of a shop: what the marketplace shows, what it should show, and why it goes or does not go. */
    public static function plan(int $ent, int $shop): array
    {
        $ls = DB::table('t_product_listings as l')->leftJoin('t_product_vendors as p', 'p.id', '=', 'l.fk_id_product')->where('l.fk_id_ent', $ent)->where('l.fk_id_branch', $shop)->where('l.f_active', 1)->where('l.status', 'ACTIVE')
            ->where(fn ($w) => $w->whereNull('l.fulfilment')->orWhere('l.fulfilment', '<>', 'FBA'))->where(fn ($w) => $w->whereNull('l.fulfilment_channel')->orWhereNotIn('l.fulfilment_channel', ['FBA', 'AFN', 'AMAZON']))
            ->orderBy('l.marketplace_sku')->get(['l.*', 'p.SKU_VENDOR as our_sku', 'p.product_name_vendor as pname']);
        if ($ls->isEmpty()) return [];
        $parts = DB::table('t_listing_components')->whereIn('fk_id_listing', $ls->where('f_bundle', 1)->pluck('id')->all() ?: [0])->where('f_active', 1)->get(['fk_id_listing', 'fk_id_product'])->groupBy('fk_id_listing');
        $pids = $ls->pluck('fk_id_product')->merge($parts->flatten(1)->pluck('fk_id_product'))->filter()->map(fn ($x) => (int) $x)->unique()->values()->all();
        $known = []; foreach (array_chunk($pids, 2000) as $ch) foreach (DB::table('fin_lots')->whereIn('fk_id_product', $ch)->distinct()->pluck('fk_id_product') as $x) $known[(int) $x] = true;      // it had stock in the tool at least once
        $sent = []; foreach (array_chunk($ls->pluck('id')->all(), 2000) as $ch) foreach (DB::table('stock_sends')->whereIn('id', DB::table('stock_sends')->whereIn('fk_id_listing', $ch)->where('status', 'SENT')->groupBy('fk_id_listing')->selectRaw('MAX(id)'))->get(['fk_id_listing', 'qty', 'done_at']) as $s) $sent[(int) $s->fk_id_listing] = $s;
        $p = ListingQty::profile($shop); $out = []; StockService::preloadAvailable($pids);
        try {
            foreach ($ls as $l) {
                $mine = (int) $l->f_bundle ? ($parts[$l->id] ?? collect())->pluck('fk_id_product')->map(fn ($x) => (int) $x)->all() : ($l->fk_id_product ? [(int) $l->fk_id_product] : []);
                $s = $sent[(int) $l->id] ?? null; $has = $s && (! $l->listed_qty_at || (string) $s->done_at >= (string) $l->listed_qty_at) ? (int) $s->qty : ($l->listed_qty !== null ? (int) $l->listed_qty : null);
                $skip = ! $mine ? 'NOT_LINKED' : ($l->fulfilment === 'DROPSHIP' ? 'NOT_OURS' : (array_diff($mine, array_keys($known)) ? 'NO_STOCK' : null));
                $q = $skip ? null : ListingQty::qty($l, $p);
                $out[] = ['id' => (int) $l->id, 'sku' => $l->marketplace_sku, 'item_id' => $l->item_id, 'product' => $l->fk_id_product ? (int) $l->fk_id_product : null, 'our_sku' => $l->our_sku, 'name' => $l->pname ?: $l->listing_title, 'pack' => max(1, (int) $l->pack_qty), 'bundle' => (bool) $l->f_bundle,
                    'has' => $has, 'qty' => $q, 'state' => $skip ?? ($has === $q ? 'SAME' : ($q === 0 ? 'ZERO' : ($has === null ? 'FIRST' : ($q > $has ? 'UP' : 'DOWN'))))];
            }
        } finally { StockService::preloadAvailable(null); }
        return $out;
    }

    // ---------- the run ----------

    /** Every 2 minutes: the shops that are not OFF. */
    public static function runAll(bool $full = false): int
    {
        if (self::stopped()) return 0; $n = 0;
        foreach (DB::table('stock_send_shops as s')->join('t_branches as b', 'b.id', '=', 's.fk_id_branch')->where('s.stage', '<>', 'OFF')->where('b.f_active', 1)->pluck('s.fk_id_branch') as $shop)
            try { $n += self::run((int) $shop, $full)['sent']; } catch (\Throwable $e) { report($e); }
        return $n;
    }

    /** One look at one shop. $full = ask the marketplace first what it shows (every night). */
    public static function run(int $shop, bool $full = false): array
    {
        $none = ['sent' => 0, 'waiting' => 0, 'shown' => 0, 'held' => false]; if (self::stopped()) return $none;
        $lock = Cache::lock("stock-send:$shop", 300); if (! $lock->get()) return $none;
        try {
            $s = DB::table('stock_send_shops')->where('fk_id_branch', $shop)->first(); if (! $s || $s->stage === 'OFF') return $none; if ($s->held_at) return ['held' => true] + $none;
            $ent = (int) $s->fk_id_ent; $send = $s->stage === 'SHOW' ? null : self::sender($shop);
            if ($s->stage !== 'SHOW' && ! $send) { self::shop($shop, ['last_error' => 'The connection of this marketplace is not there.']); return $none; }
            if ($full && $send) self::ask($shop, $send);
            $plan = self::plan($ent, $shop); $few = $s->stage === 'FEW' ? array_map('intval', json_decode((string) $s->few_json, true) ?: []) : null;
            $can = array_filter($plan, fn ($x) => $x['qty'] !== null && ($few === null || in_array($x['id'], $few, true))); $go = array_filter($can, fn ($x) => $x['state'] !== 'SAME');
            self::shop($shop, ['last_run_at' => now()] + ($full ? ['last_full_at' => now()] : []));
            if ($s->stage === 'SHOW') return ['shown' => self::note($ent, $shop, $go)] + $none;
            // the brake: too many going to 0 at once is more often a mistake than a sell-out
            $live = count(array_filter($can, fn ($x) => (int) $x['has'] > 0)); $zero = count(array_filter($go, fn ($x) => $x['qty'] === 0 && (int) $x['has'] > 0));
            if ($zero >= self::ZERO_MIN && $zero * 100 > self::ZERO_PCT * $live && ! (int) $s->once_ok) {
                $why = "$zero of $live listings would go to 0 at once"; self::shop($shop, ['held_at' => now(), 'held_why' => $why]); $name = self::name($shop);
                TaskEngine::open('STOCK_SEND_HELD', [$shop], "$name: $why – nothing was sent, please look", ['ent' => $ent, 'module' => 't_branches', 'record_id' => $shop, 'fix_url' => "#/stock-send?shop=$shop"]);
                Notify::toRight('stock.CHANGE', 'SYSTEM', "Stock to marketplaces stopped itself for $name: $why. Nothing was sent.", "#/stock-send?shop=$shop");
                return ['held' => true] + $none;
            }
            self::queue($ent, $shop, $can); if ((int) $s->once_ok) self::shop($shop, ['once_ok' => 0]);
            return self::dispatch($ent, $shop, $send) + $none;
        } finally { $lock->release(); }
    }

    /** SHOW: each time the wanted quantity changes it is written down once; nothing leaves. */
    private static function note(int $ent, int $shop, array $go): int
    {
        $last = self::lastOf(array_column($go, 'id'), ['SHOWN', 'SENT']); $n = 0;
        foreach ($go as $x) { if (isset($last[$x['id']]) && (int) $last[$x['id']]->qty === $x['qty']) continue; DB::table('stock_sends')->insert(self::line($ent, $shop, $x, 'SHOWN') + ['done_at' => now()]); $n++; }
        return $n;
    }

    /** One waiting line per listing, always with the newest quantity. */
    private static function queue(int $ent, int $shop, array $can): void
    {
        $wait = DB::table('stock_sends')->where('fk_id_branch', $shop)->where('status', 'WAIT')->get()->keyBy('fk_id_listing'); $failed = self::lastOf(array_column($can, 'id'), ['FAILED', 'SENT']); $ids = array_column($can, 'id');
        foreach ($wait as $lid => $w) if (! in_array((int) $lid, $ids, true)) DB::table('stock_sends')->where('id', $w->id)->update(['status' => 'REPLACED', 'done_at' => now()]);      // no longer active, linked or chosen
        foreach ($can as $x) {
            $w = $wait[$x['id']] ?? null;
            if ($x['state'] === 'SAME') { if ($w) DB::table('stock_sends')->where('id', $w->id)->update(['status' => 'REPLACED', 'done_at' => now()]); continue; }
            if ($w) { if ((int) $w->qty !== $x['qty']) DB::table('stock_sends')->where('id', $w->id)->update(['qty' => $x['qty'], 'tries' => 0, 'next_try_at' => null, 'error' => null]); continue; }
            $f = $failed[$x['id']] ?? null; if ($f && $f->status === 'FAILED' && (int) $f->qty === $x['qty'] && (string) $f->done_at > (string) now()->subDay()) continue;      // refused 3 times: once more tomorrow, or when the quantity changes
            DB::table('stock_sends')->insert(self::line($ent, $shop, $x, 'WAIT'));
        }
    }

    private static function dispatch(int $ent, int $shop, StockSender $send): array
    {
        $rows = DB::table('stock_sends as q')->join('t_product_listings as l', 'l.id', '=', 'q.fk_id_listing')->where('q.fk_id_branch', $shop)->where('q.status', 'WAIT')->where(fn ($w) => $w->whereNull('q.next_try_at')->orWhere('q.next_try_at', '<=', now()))
            ->orderBy('q.qty')->orderBy('q.id')->limit(self::LIMIT)->get(['q.*', 'l.marketplace_sku', 'l.item_id']);      // the zeros first: they stop orders that cannot be sent
        $waiting = fn () => DB::table('stock_sends')->where('fk_id_branch', $shop)->where('status', 'WAIT')->count(); if ($rows->isEmpty()) return ['sent' => 0, 'waiting' => $waiting()];
        try { $res = $send->send($shop, $rows->map(fn ($r) => ['id' => (int) $r->id, 'listing' => (int) $r->fk_id_listing, 'sku' => $r->marketplace_sku, 'item_id' => $r->item_id, 'qty' => (int) $r->qty])->all()); }
        catch (\Throwable $e) {      // the marketplace did not answer at all: no line is blamed, the next run tries again; after 3 runs a person is told
            $s = DB::table('stock_send_shops')->where('fk_id_branch', $shop)->first(); $n = (int) $s->errs + 1; self::shop($shop, ['errs' => $n, 'last_error' => mb_substr($e->getMessage(), 0, 250)]);
            if ($n === self::TRIES) TaskEngine::open('STOCK_SEND_FAILED', [$shop, 'DOWN'], self::name($shop) . ': the marketplace does not take the stock – ' . mb_substr($e->getMessage(), 0, 120), ['ent' => $ent, 'module' => 't_branches', 'record_id' => $shop, 'fix_url' => "#/stock-send?shop=$shop"]);
            return ['sent' => 0, 'waiting' => $waiting()];
        }
        if (DB::table('stock_send_shops')->where('fk_id_branch', $shop)->value('errs')) { self::shop($shop, ['errs' => 0]); TaskEngine::close('STOCK_SEND_FAILED', [$shop, 'DOWN'], 'The marketplace answers again'); } self::shop($shop, ['last_error' => null]);
        $ok = 0; $bad = [];
        foreach ($rows as $r) {
            if (! array_key_exists((int) $r->id, $res)) { $err = 'The marketplace gave no answer for this line.'; } else $err = $res[(int) $r->id];
            if ($err === null) {
                DB::table('stock_sends')->where('id', $r->id)->update(['status' => 'SENT', 'done_at' => now(), 'error' => null]); $ok++;
                DB::table('stock_push_queue')->where('fk_id_listing', $r->fk_id_listing)->where('status', 'PENDING')->update(['status' => 'REPLACED', 'done_at' => now()]);      // the file is no longer needed; Inventory sharing reads this table
                DB::table('stock_push_queue')->insert(['fk_id_ent' => $ent, 'fk_id_branch' => $shop, 'fk_id_listing' => $r->fk_id_listing, 'qty' => $r->qty, 'action' => (int) $r->qty === 0 ? 'ZERO' : 'SET', 'via' => 'API', 'status' => 'SENT', 'reason' => 'STOCK_SEND', 'created_at' => now(), 'done_at' => now()]);
                continue;
            }
            $t = (int) $r->tries + 1; $end = $t >= self::TRIES; DB::table('stock_sends')->where('id', $r->id)->update(['tries' => $t, 'error' => mb_substr((string) $err, 0, 250)] + ($end ? ['status' => 'FAILED', 'done_at' => now()] : ['next_try_at' => now()->addMinutes(5 * $t)]));
            if ($end) $bad[] = $r->sku;
        }
        if ($bad) TaskEngine::open('STOCK_SEND_FAILED', [$shop], self::name($shop) . ': ' . count($bad) . ' quantity(ies) refused 3 times – ' . mb_substr(implode(', ', $bad), 0, 120), ['ent' => $ent, 'module' => 't_branches', 'record_id' => $shop, 'fix_url' => "#/stock-send?shop=$shop&show=failed"]);
        elseif ($ok && ! self::refused($shop)) { TaskEngine::close('STOCK_SEND_FAILED', [$shop], 'The quantity went through'); if (! DB::table('stock_push_queue')->where('fk_id_branch', $shop)->where('status', 'PENDING')->exists()) TaskEngine::close('LIST_OOS_PUSH', [$shop], 'Sent by itself'); }
        return ['sent' => $ok, 'waiting' => $waiting()];
    }

    /** What the marketplace shows now goes into the listing (the same place its report is read into). */
    private static function ask(int $shop, StockSender $send): void
    {
        $ls = DB::table('t_product_listings')->where('fk_id_branch', $shop)->where('f_active', 1)->where('status', 'ACTIVE')->get(['id', 'marketplace_sku', 'item_id', 'listed_qty'])->map(fn ($l) => (array) $l)->all();
        try { $got = $send->read($shop, $ls); } catch (\Throwable $e) { self::shop($shop, ['last_error' => mb_substr($e->getMessage(), 0, 250)]); return; }
        foreach ($got ?? [] as $id => $q) if ($q !== null) DB::table('t_product_listings')->where('id', (int) $id)->where('fk_id_branch', $shop)->update(['listed_qty' => max(0, (int) $q), 'listed_qty_at' => now()]);
    }

    // ---------- the screen ----------

    public static function overview(int $ent, object $u): array
    {
        Perm::need($u, 'stock.SEE'); $set = DB::table('stock_send_shops')->where('fk_id_ent', $ent)->get()->keyBy('fk_id_branch'); $today = date('Y-m-d') . ' 00:00:00';
        $n = DB::table('stock_sends')->where('fk_id_ent', $ent)->where(fn ($w) => $w->where('status', 'WAIT')->orWhere(fn ($x) => $x->whereIn('status', ['SENT', 'SHOWN'])->where('created_at', '>=', $today)))->groupBy('fk_id_branch', 'status')->selectRaw('fk_id_branch b, status s, COUNT(*) n')->get()->groupBy('b');
        $live = DB::table('t_product_listings')->where('fk_id_ent', $ent)->where('f_active', 1)->where('status', 'ACTIVE')->groupBy('fk_id_branch')->selectRaw('fk_id_branch b, COUNT(*) n')->pluck('n', 'b'); $rows = [];
        foreach (ShopLabel::list($u, ['active_only' => true]) as $s) { $id = (int) $s['id']; $x = $set[$id] ?? null; if (! ($live[$id] ?? 0) && ! $x) continue; $c = ($n[$id] ?? collect())->pluck('n', 's');
            $rows[] = ['shop' => $id, 'name' => $s['label'], 'listings' => (int) ($live[$id] ?? 0), 'stage' => $x->stage ?? 'OFF', 'connected' => self::sender($id) !== null, 'held' => $x->held_why ?? null, 'error' => $x->last_error ?? null, 'waiting' => (int) ($c['WAIT'] ?? 0), 'sent' => (int) ($c['SENT'] ?? 0), 'shown' => (int) ($c['SHOWN'] ?? 0),
                'failed' => self::refused($id), 'last' => $x && $x->last_run_at ? substr((string) $x->last_run_at, 0, 16) : null, 'since' => $x && $x->shown_since ? substr((string) $x->shown_since, 0, 10) : null]; }
        usort($rows, fn ($a, $b) => [! $a['held'], $a['stage'] === 'OFF', $a['name']] <=> [! $b['held'], $b['stage'] === 'OFF', $b['name']]);
        return ['stop' => self::stopped(), 'practice' => Sandbox::site(), 'rows' => $rows, 'stages' => self::STAGES, 'few' => self::FEW, 'can' => ['change' => Perm::has($u, 'stock.CHANGE'), 'owner' => Owners::is((int) $u->id)]];
    }

    public static function one(int $ent, int $shop, object $u): array
    {
        self::see($ent, $shop, $u); $s = DB::table('stock_send_shops')->where('fk_id_branch', $shop)->first(); $plan = self::plan($ent, $shop); $few = $s ? array_map('intval', json_decode((string) $s->few_json, true) ?: []) : []; $tot = array_count_values(array_column($plan, 'state'));
        $ord = ['ZERO' => 0, 'DOWN' => 1, 'UP' => 2, 'FIRST' => 3, 'NOT_LINKED' => 4, 'NO_STOCK' => 5, 'NOT_OURS' => 6, 'SAME' => 7]; usort($plan, fn ($a, $b) => [$ord[$a['state']], (string) $a['sku']] <=> [$ord[$b['state']], (string) $b['sku']]);
        $log = DB::table('stock_sends')->where('fk_id_branch', $shop)->where('status', '<>', 'REPLACED')->orderByDesc('id')->limit(300)->get(['id', 'fk_id_listing', 'sku', 'old_qty', 'qty', 'status', 'tries', 'next_try_at', 'error', 'created_at', 'done_at']);
        return ['shop' => $shop, 'name' => self::name($shop), 'stage' => $s->stage ?? 'OFF', 'connected' => self::sender($shop) !== null, 'held' => $s->held_why ?? null, 'error' => $s->last_error ?? null, 'few' => $few, 'since' => $s && $s->shown_since ? substr((string) $s->shown_since, 0, 10) : null, 'buffer' => (int) (ListingQty::profile($shop)->stock_buffer_units ?? 0),
            'totals' => $tot, 'rows' => array_slice($plan, 0, 1500), 'count' => count($plan), 'log' => $log, 'stop' => self::stopped(), 'stages' => self::STAGES, 'max_few' => self::FEW, 'can' => ['change' => Perm::has($u, 'stock.CHANGE'), 'owner' => Owners::is((int) $u->id)]];
    }

    /** STAGE (stage, listings) · RELEASE (send them anyway, once) · BACK (to "Only show") · NOW · AGAIN (refused lines once more) */
    public static function act(int $ent, int $shop, string $do, array $d, object $u): array
    {
        self::see($ent, $shop, $u); Perm::need($u, 'stock.CHANGE'); $s = DB::table('stock_send_shops')->where('fk_id_branch', $shop)->first(); $was = $s->stage ?? 'OFF'; $name = self::name($shop);
        $owner = fn () => Owners::is((int) $u->id) ?: throw new \InvalidArgumentException('Only the Owner lets stock go out to a marketplace.');
        if ($do === 'STAGE') {
            $to = (string) ($d['stage'] ?? ''); if (! isset(self::STAGES[$to])) throw new \InvalidArgumentException('Choose a step.'); $v = ['stage' => $to, 'held_at' => null, 'held_why' => null, 'once_ok' => 0];
            if ($to === 'FEW' || $to === 'ON') {
                $owner(); if (! self::sender($shop)) throw new \InvalidArgumentException("The connection of this marketplace is not there yet – until then $name can only show what it would send.");
                if ($was === 'OFF') throw new \InvalidArgumentException('First "Only show": look some days at what it would send.');
            }
            if ($to === 'FEW') { $few = array_values(array_unique(array_map('intval', (array) ($d['listings'] ?? [])))); $ok = array_column(array_filter(self::plan($ent, $shop), fn ($x) => $x['qty'] !== null), 'id');
                if (! $few || count($few) > self::FEW) throw new \InvalidArgumentException('Tick one to ' . self::FEW . ' listings for the first try.'); if (array_diff($few, $ok)) throw new \InvalidArgumentException('One of these listings has no product or no stock in the tool – choose another.'); $v['few_json'] = json_encode($few); }
            if ($to === 'ON' && $was !== 'ON') { if ($was !== 'FEW' || ! DB::table('stock_sends')->where('fk_id_branch', $shop)->where('status', 'SENT')->exists()) throw new \InvalidArgumentException('First try it with five listings. When they arrived, the whole shop can go.'); if (self::refused($shop)) throw new \InvalidArgumentException('Some quantities were refused – put them right first.'); }
            if ($to === 'SHOW' && $was !== 'SHOW') $v['shown_since'] = now();
            if ($to === 'OFF' || $to === 'SHOW') DB::table('stock_sends')->where('fk_id_branch', $shop)->where('status', 'WAIT')->update(['status' => 'REPLACED', 'done_at' => now()]);
            self::shop($shop, $v + ['updated_by' => $u->id, 'updated_at' => now()], $ent); TaskEngine::close('STOCK_SEND_HELD', [$shop], 'Released on the screen');
            Audit::log('stock_send_shops', $shop, 'UPDATE', ['stage' => [$was, $to]], 'Stock to marketplaces', $ent); $r = $to === 'OFF' ? null : self::run($shop);
            return ['message' => "$name: " . ['OFF' => 'off – nothing is worked out or sent.', 'SHOW' => 'it only shows what it would send. Nothing leaves.', 'FEW' => count($few ?? []) . ' listing(s) go out by themselves from now on.', 'ON' => 'the whole shop goes out by itself from now on.'][$to] . ($r && $r['sent'] ? " {$r['sent']} sent now." : '')];
        }
        if (! $s || $was === 'OFF') throw new \InvalidArgumentException('This shop is off.');
        if ($do === 'RELEASE') { $owner(); if (! $s->held_at) throw new \InvalidArgumentException('Nothing is held here.'); self::shop($shop, ['held_at' => null, 'held_why' => null, 'once_ok' => 1]); TaskEngine::close('STOCK_SEND_HELD', [$shop], 'Released on the screen'); Audit::log('stock_send_shops', $shop, 'UPDATE', ['held' => [$s->held_why, 'sent anyway']], 'Stock to marketplaces', $ent); $r = self::run($shop); return ['message' => "$name: {$r['sent']} sent."]; }
        if ($do === 'BACK') return self::act($ent, $shop, 'STAGE', ['stage' => 'SHOW'], $u);
        if ($do === 'NOW') { if (self::stopped()) throw new \InvalidArgumentException('STOP is on – nothing goes out.'); $r = self::run($shop, true); return ['message' => $r['held'] ? "$name is held – look at it first." : ($was === 'SHOW' ? 'Looked at now. ' . $r['shown'] . ' new line(s) written down, nothing sent.' : $r['sent'] . ' sent, ' . $r['waiting'] . ' waiting.')]; }
        if ($do === 'AGAIN') { $ids = DB::table('stock_sends')->whereIn('id', self::refusedIds($shop))->pluck('id')->all(); DB::table('stock_sends')->whereIn('id', $ids)->update(['status' => 'REPLACED']); $r = self::run($shop); return ['message' => count($ids) . ' tried again, ' . $r['sent'] . ' sent.']; }
        throw new \InvalidArgumentException('Unknown action.');
    }

    /** The one big STOP. Everybody who may change stock can press it; only the Owner lets it go on. */
    public static function stop(bool $on, int $ent, object $u): array
    {
        Perm::need($u, 'stock.CHANGE'); if (! $on && ! Owners::is((int) $u->id)) throw new \InvalidArgumentException('Only the Owner lets it go on again.');
        Settings::set('STOCK_SEND_STOP', $on ? '1' : '0', 0, (int) $u->id); Settings::flush(); Audit::log('sys_settings', 0, 'UPDATE', ['STOCK_SEND_STOP' => [$on ? '0' : '1', $on ? '1' : '0']], 'Stock to marketplaces', $ent);
        return ['message' => $on ? 'Stopped. Nothing goes to any marketplace.' : 'It goes on. The next look is within 2 minutes.'];
    }

    // ---------- small things ----------

    private static function see(int $ent, int $shop, object $u): void { Perm::need($u, 'stock.SEE'); if (! DB::table('t_branches')->where('id', $shop)->where('fk_id_ent', $ent)->exists() || ! Perm::shopAllowed($u, $shop)) throw new \InvalidArgumentException('Shop not found.'); }

    private static function name(int $shop): string { return (string) DB::table('t_branches')->where('id', $shop)->value('shop_name'); }

    private static function shop(int $shop, array $v, ?int $ent = null): void
    {
        if (DB::table('stock_send_shops')->where('fk_id_branch', $shop)->update($v) || DB::table('stock_send_shops')->where('fk_id_branch', $shop)->exists()) return;
        DB::table('stock_send_shops')->insert($v + ['fk_id_branch' => $shop, 'fk_id_ent' => $ent ?? (int) DB::table('t_branches')->where('id', $shop)->value('fk_id_ent')]);
    }

    private static function line(int $ent, int $shop, array $x, string $status): array { return ['fk_id_ent' => $ent, 'fk_id_branch' => $shop, 'fk_id_listing' => $x['id'], 'sku' => $x['sku'], 'old_qty' => $x['has'], 'qty' => $x['qty'], 'status' => $status, 'reason' => $x['state'], 'created_at' => now()]; }

    /** The newest line of each listing among these states. */
    private static function lastOf(array $listings, array $states): array
    {
        $o = []; foreach (array_chunk($listings, 2000) as $ch) foreach (DB::table('stock_sends')->whereIn('id', DB::table('stock_sends')->whereIn('fk_id_listing', $ch)->whereIn('status', $states)->groupBy('fk_id_listing')->selectRaw('MAX(id)'))->get() as $r) $o[(int) $r->fk_id_listing] = $r;
        return $o;
    }

    /** Listings whose newest answer is a refusal. */
    private static function refusedIds(int $shop): array { return DB::table('stock_sends')->whereIn('id', DB::table('stock_sends')->where('fk_id_branch', $shop)->whereIn('status', ['FAILED', 'SENT', 'REPLACED'])->groupBy('fk_id_listing')->selectRaw('MAX(id)'))->where('status', 'FAILED')->pluck('id')->all(); }

    private static function refused(int $shop): int { return count(self::refusedIds($shop)); }

    /** What it only showed is kept 60 days, what it sent a year. */
    public static function tidy(): int { return DB::table('stock_sends')->whereIn('status', ['SHOWN', 'REPLACED'])->where('created_at', '<', now()->subDays(60))->delete() + DB::table('stock_sends')->whereIn('status', ['SENT', 'FAILED'])->where('created_at', '<', now()->subYear())->delete(); }
}
