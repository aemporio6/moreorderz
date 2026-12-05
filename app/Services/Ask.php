<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 5.1 (owner 04-12-2026): ask in words – "What should I order this week?", "Why did eKatcher's profit fall?", "kya mangwana hai?".
 * The question is understood from its words (English and Roman Urdu), answered with the tool's own figures (ICC, profit views, Today, decisions,
 * cash forecast, alarms, stock, the send path, the Control room) and the buttons to act. It ONLY reads: every button is a link to the screen
 * where the person presses himself. A person sees only what his rights allow (money only with the money right, his own shops).
 * Every question is kept (sys_ask_log) – the ones it could not answer show what to teach it next. A language model can be added later with a
 * key the owner adds himself (Settings › Choices ASK_MODEL); the answers below stay the ground truth either way.
 */
class Ask
{
    /** intent → words that point to it (any one is enough; the most specific intent wins by its score) */
    public const INTENTS = [
        'order' => ['order', 'reorder', 'restock', 'buy', 'purchase', 'run out', 'runs out', 'running out', 'mangwa', 'mangwana', 'mangwani', 'mangwaun', 'mangwayen', 'kharid', 'kharidna', 'khareed', 'khareedna', 'khatam', 'icc', 'stock out', 'what to order'],
        'profit' => ['profit', 'profits', 'margin', 'margins', 'earn', 'earned', 'loss', 'losing', 'munafa', 'nafa', 'nuksan', 'nuqsan', 'kamai', 'kamaya'],
        'sales' => ['sales', 'sold', 'sell', 'selling', 'revenue', 'turnover', 'bikri', 'becha', 'bika', 'biki', 'sale'],
        'cash' => ['cash', 'money in the bank', 'bank balance', 'forecast', 'paisa', 'paise', 'paisay', 'raqam', 'afford'],
        'stock' => ['stock', 'how many', 'in hand', 'on hand', 'kitna', 'kitne', 'kitni', 'maal', 'units'],
        'today' => ['today', 'to do', 'todo', 'what should i do', 'my work', 'pending', 'aaj', 'kya karna', 'kaam', 'baqi'],
        'decide' => ['decision', 'decisions', 'decide', 'suggest', 'advice', 'should i', 'recommend', 'faisla', 'mashwara', 'kya karun'],
        'send' => ['late', 'dispatch', 'send', 'ship', 'pick', 'pack', 'courier', 'bhejna', 'bhejne', 'der', 'orders to send', 'parcels'],
        'alarms' => ['alarm', 'alarms', 'wrong', 'problem', 'duplicate', 'mistake', 'galat', 'ghalat', 'masla', 'gadbad'],
        'supplier' => ['supplier', 'suppliers', 'vendor', 'factory', 'manufacturer', 'owe', 'owed', 'we owe', 'paid ahead', 'advance', 'sapplier', 'best supplier', 'supplier ka', 'supplier ko'],      // 8.1b
        'customer' => ['customer', 'customers', 'buyer', 'buyers', 'client', 'grahak', 'kharidar'],
        'shop' => ['shop health', 'health', 'shop', 'store', 'dukaan', 'dukan', 'account health'],
        'checks' => ['check', 'checks', 'control', 'healthy', 'all right', 'all good', 'sab theek', 'theek hai', 'books balance'],
    ];

    /** 8.1b: what each answer is, for teaching */
    public const LABELS = ['order' => 'What to order', 'profit' => 'Profit (and why it moved)', 'sales' => 'Sales', 'cash' => 'Cash for 13 weeks', 'stock' => 'Stock of a product', 'today' => 'My work today', 'decide' => 'Decisions',
        'send' => 'Orders to send / late', 'alarms' => 'Alarms', 'checks' => 'The checks (Control room)', 'supplier' => 'A supplier', 'customer' => 'A customer', 'shop' => 'A shop and its health'];
    private const STOP = ['the', 'and', 'for', 'what', 'which', 'who', 'how', 'why', 'does', 'did', 'are', 'was', 'were', 'is', 'our', 'my', 'me', 'you', 'can', 'should', 'please', 'tell', 'show', 'give', 'with', 'this', 'that', 'there', 'from', 'about', 'hai', 'hain', 'kya', 'kyun', 'mujhe', 'batao', 'mein', 'ka', 'ki', 'ke', 'ko', 'se', 'aur'];

    /** The words that carry a question (for learning): lower case, no stop words, no numbers alone, each once, sorted. */
    public static function key(string $q): string
    {
        $w = array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q)), fn ($x) => mb_strlen($x) >= 3 && ! in_array($x, self::STOP, true) && ! ctype_digit($x));
        $w = array_values(array_unique($w)); sort($w); return implode(' ', array_slice($w, 0, 12));
    }

    /** A phrase the Owner taught: all its words are in the question → its answer. */
    public static function learned(int $ent, string $q): ?string
    {
        $words = array_flip(explode(' ', self::key($q))); $best = null; $len = 0;
        foreach (DB::table('sys_ask_phrases')->where('fk_id_ent', $ent)->get(['phrase', 'intent']) as $p) { $pw = array_filter(explode(' ', $p->phrase)); if (! $pw) continue;
            if (count(array_filter($pw, fn ($x) => isset($words[$x]))) === count($pw) && count($pw) > $len) { $best = $p->intent; $len = count($pw); } }
        return $best;
    }

    public const EXAMPLES = ['What should I order this week?', 'Why did the profit of Demo Shop fall last month?', 'Sales this month', 'How much cash in the next 13 weeks?',
        'Stock of DEMO-BOWL', 'What is late to send?', 'What should I do today?', 'Any alarms?', 'Is everything all right?', 'kya mangwana hai?', 'Who is the best supplier for DEMO-BOWL?', 'Health of Demo Shop'];

    private static function has(string $q, string $w): bool { return (bool) preg_match('/(^|[^\p{L}\p{N}])' . preg_quote($w, '/') . '($|[^\p{L}\p{N}])/u', $q); }      // whole words ("order" is not "orders")

    /** Which intent, by the words (the longest matching word counts more – "how many" beats "how"). */
    public static function intent(string $q): ?string
    {
        $q = mb_strtolower($q); $best = null; $top = 0;
        foreach (self::INTENTS as $k => $words) { $s = 0; foreach ($words as $w) if (self::has($q, $w)) $s += 10 + mb_strlen($w); if ($s > $top) { $top = $s; $best = $k; } }
        if (in_array($best, ['stock', 'decide', 'today'], true) && self::hasAny($q, self::INTENTS['order'])) $best = 'order';      // "what should I order", "what to buy before the stock runs out" are order questions      // "what to buy before the stock runs out" is an order question
        if (in_array($best, ['sales', 'profit'], true) && self::hasAny($q, ['why', 'kyun', 'kyon', 'fall', 'fell', 'drop', 'down', 'gira', 'kam'])) $best = 'profit';
        return $best;
    }

    private static function hasAny(string $q, array $ws): bool { foreach ($ws as $w) if (self::has($q, $w)) return true; return false; }

    /** The period the question names (and the one before it, to compare). */
    public static function period(string $q): array
    {
        $q = mb_strtolower($q); $d = fn ($s) => date('Y-m-d', strtotime($s));
        $p = match (true) {
            self::hasAny($q, ['yesterday', 'kal']) => [$d('-1 day'), $d('-1 day'), 'yesterday'],
            self::hasAny($q, ['today', 'aaj']) => [date('Y-m-d'), date('Y-m-d'), 'today'],
            self::hasAny($q, ['last week', 'pichle hafte', 'pichhle hafte']) => [$d('monday last week'), $d('sunday last week'), 'last week'],
            self::hasAny($q, ['this week', 'is hafte', 'week', 'hafta', 'hafte']) => [$d('monday this week'), date('Y-m-d'), 'this week'],
            self::hasAny($q, ['this month', 'is mahine', 'is month']) => [date('Y-m-01'), date('Y-m-d'), 'this month'],
            self::hasAny($q, ['this year', 'is saal']) => [date('Y-01-01'), date('Y-m-d'), 'this year'],
            default => null,
        };
        if (! $p) foreach (['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'] as $i => $m)
            if (self::has($q, $m) || self::has($q, substr($m, 0, 3) . ' ')) { $y = (int) date('Y') - ($i + 1 > (int) date('n') ? 1 : 0); $f = sprintf('%04d-%02d-01', $y, $i + 1); $p = [$f, date('Y-m-t', strtotime($f)), date('F Y', strtotime($f))]; break; }
        $p ??= [$d('first day of last month'), $d('last day of last month'), 'last month'];
        $days = (int) round((strtotime($p[1]) - strtotime($p[0])) / 86400) + 1;
        $prev = str_ends_with($p[0], '-01') && $p[1] === date('Y-m-t', strtotime($p[0])) ? [date('Y-m-01', strtotime($p[0] . ' -1 month')), date('Y-m-t', strtotime($p[0] . ' -1 month'))]
            : [date('Y-m-d', strtotime($p[0] . " -$days day")), date('Y-m-d', strtotime($p[0] . ' -1 day'))];
        return ['from' => $p[0], 'to' => $p[1], 'label' => $p[2], 'prev_from' => $prev[0], 'prev_to' => $prev[1]];
    }

    /** Shops the question names (by shop name or marketplace), within the person's own shops. */
    public static function shops(string $q, int $ent): array
    {
        $q = mb_strtolower($q); $out = []; $full = [];
        $rows = Perm::mine(DB::table('t_branches as b'), 'b.id')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('b.fk_id_ent', $ent)->get(['b.id', 'b.shop_name', 'b.iso_branch', 'm.marketplace_short as mp']);
        foreach ($rows as $r) {
            $n = mb_strtolower(trim((string) $r->shop_name)); $mp = mb_strtolower(trim((string) $r->mp));
            $hit = $n !== '' && (str_contains($q, $n) || str_contains(preg_replace('/[^\p{L}\p{N}]/u', '', $q), preg_replace('/[^\p{L}\p{N}]/u', '', $n)));
            if (! $hit) foreach (preg_split('/[^\p{L}\p{N}]+/u', $n) as $w) if (mb_strlen($w) >= 4 && ! in_array($w, ['shop', 'store', 'limited', 'ltd'], true) && self::has($q, $w)) { $hit = true; break; }
            if (! $hit && $mp !== '' && mb_strlen($mp) >= 3 && self::has($q, $mp)) $hit = true;
            $code = mb_strtolower(trim((string) $r->iso_branch)); if ($code !== '' && preg_match('/(^|[^\p{L}\p{N}])' . preg_quote($code, '/') . '($|[^\p{L}\p{N}])/u', $q)) { $hit = true; $full[(int) $r->id] = (string) $r->shop_name; }      // recheck 05-12: a shop by its code ("health of D1")
            if ($hit) $out[(int) $r->id] = (string) $r->shop_name;
            $n2 = preg_replace('/[^\p{L}\p{N}]/u', '', $n); if ($n2 !== '' && str_contains(preg_replace('/[^\p{L}\p{N}]/u', '', $q), $n2)) $full[(int) $r->id] = (string) $r->shop_name;
        }
        return ! empty($full) ? $full : $out;      // 8.1b: a shop named in full wins over shops that only share a word
    }

    /** A product the question names (SKU, ASIN, or its name). */
    public static function product(string $q, int $ent): ?object
    {
        $words = array_filter(preg_split('/[\s,?!]+/u', $q), fn ($w) => mb_strlen($w) >= 3);
        foreach ($words as $w) {
            $p = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->where(fn ($x) => $x->where('SKU_VENDOR', $w)->orWhere('SKU_VENDOR', strtoupper($w)))->first(['id', 'SKU_VENDOR as sku', 'product_name_vendor as name']);
            if ($p) return $p;
            $l = DB::table('t_product_listings')->where('fk_id_ent', $ent)->where(fn ($x) => $x->where('asin', $w)->orWhere('marketplace_sku', $w))->value('fk_id_product');
            if ($l) return DB::table('t_product_vendors')->where('id', $l)->first(['id', 'SKU_VENDOR as sku', 'product_name_vendor as name']);
        }
        $long = array_values(array_filter($words, fn ($w) => mb_strlen($w) >= 4 && ! self::hasAny(mb_strtolower($w), ['stock', 'many', 'much', 'have', 'kitna', 'kitne', 'units', 'there', 'left'])));
        if (! $long) return null;
        $q2 = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1); foreach ($long as $w) $q2->where('product_name_vendor', 'like', '%' . str_replace(['%', '_'], '', $w) . '%');
        return $q2->orderBy('id')->first(['id', 'SKU_VENDOR as sku', 'product_name_vendor as name']);
    }

    private static function money(float $v, string $base): string { return number_format($v, 2) . ' ' . $base; }
    private static function out(string $intent, string $title, array $lines = [], array $actions = [], array $figures = [], ?string $note = null): array
    { return ['intent' => $intent, 'title' => $title, 'lines' => $lines, 'actions' => $actions, 'figures' => $figures, 'note' => $note]; }
    private static function noMoney(string $intent): array { return self::out($intent, 'This answer needs the money right', [['text' => 'Money figures are shown only to people with the money right. Ask the Owner if you need it.']], [['label' => 'Ask the Owner', 'url' => '#/me']]); }

    /** Answer a question. Reads only. */
    public static function answer(object $u, int $ent, string $q): array
    {
        $q = trim(mb_substr($q, 0, 300)); if ($q === '') return self::out('help', 'Ask in your own words', [], [], [], null) + ['examples' => self::EXAMPLES];
        $intent = self::learned($ent, $q) ?? self::intent($q); $a = null;      // 8.1b: what the Owner taught comes first
        if (! $intent) $intent = self::supplierNamed($ent, $q) ? 'supplier' : (count(self::shops($q, $ent)) === 1 ? 'shop' : null);      // 8.1b: only a name – a supplier or a shop is enough
        try {
            $a = match ($intent) {
                'order' => self::order($u, $ent, $q), 'profit' => self::profit($u, $ent, $q), 'sales' => self::sales($u, $ent, $q), 'cash' => self::cash($u, $ent),
                'stock' => self::stock($u, $ent, $q), 'today' => self::today($u, $ent), 'decide' => self::decide($u, $ent), 'send' => self::send($u, $ent),
                'alarms' => self::alarms($u, $ent), 'checks' => self::checks($u, $ent), 'supplier' => self::supplier($u, $ent, $q), 'customer' => self::customer($u, $ent, $q), 'shop' => self::shopHealth($u, $ent, $q), default => null,
            };
        } catch (\Throwable $e) { report($e); $a = self::out((string) $intent, 'Could not work this out just now', [['text' => 'Something failed while reading the figures – it is noted for the developer. Try the screen directly.']]); }
        if (! $a) {      // not understood: what the search finds, and how to ask
            $hits = collect(Finder::find($q, $u, 4)['groups'] ?? [])->flatMap(fn ($g) => array_map(fn ($i) => ['text' => $i['title'] ?? '', 'sub' => ($g['name'] ?? '') . (! empty($i['sub']) ? ' · ' . $i['sub'] : ''), 'link' => $i['url'] ?? null], $g['items'] ?? []))->take(8)->values()->all();
            $a = self::out('search', $hits ? 'Not a question I know yet – this is what the search finds' : 'Not a question I know yet', $hits, [], [], 'I answer questions about ordering, profit, sales, cash, stock, suppliers, customers, shops, your work today, decisions, orders to send, alarms and the checks. The Owner can teach me this question on Ask in words.') + ['examples' => self::EXAMPLES];
        }
        try { DB::table('sys_ask_log')->insert(['user_id' => $u->id, 'fk_id_ent' => $ent, 'question' => $q, 'q_key' => self::key($q), 'intent' => $a['intent'], 'answered' => $a['intent'] === 'search' ? 0 : 1, 'created_at' => now()]); } catch (\Throwable $e) { report($e); }
        return $a + ['q' => $q, 'reads_only' => true];
    }

    private static function order(object $u, int $ent, string $q): array
    {
        $b = Icc::board($ent); $m = Mask::money($u); $week = self::hasAny(mb_strtolower($q), ['week', 'hafte', 'hafta']);
        $rows = collect($b['rows'])->filter(fn ($r) => $r->status === 'RED' || ($r->status === 'YELLOW' && (! $week || ! $r->order_by || $r->order_by <= date('Y-m-d', strtotime('+7 days')))))->take(10);
        $lines = $rows->map(fn ($r) => ['text' => "Order {$r->order_qty} × " . trim($r->sku . ' · ' . mb_substr((string) $r->name, 0, 50), ' ·'),
            'sub' => ($r->status === 'RED' ? 'Order now – runs out ' . ($r->stock_out ?: 'soon') . ($r->late_days ? ", {$r->late_days} days late" : '') : 'Order by ' . ($r->order_by ?: 'this week')) . ($m && $r->goods ? ' · goods ' . self::money((float) $r->goods, $b['currency']) : '') . ($r->best_mode ? ' · ship by ' . strtolower((string) $r->best_mode) : ''),
            'link' => '#/direct-po?product=' . $r->id . '&qty=' . (int) $r->order_qty, 'button' => 'Create PO'])->values()->all();
        if (! $lines) foreach (array_slice(array_filter(Forecasts::demand($ent)['rows'], fn ($r) => ! $r['board'] && $r['order_by'] && $r['order_by'] <= date('Y-m-d', strtotime($week ? '+7 days' : '+14 days')) && $r['order_qty'] > 0), 0, 10) as $r)      // THE BIG PLAN 5.2
            $lines[] = ['text' => "Order {$r['order_qty']} × " . trim($r['sku'] . ' · ' . mb_substr((string) $r['name'], 0, 50), ' ·'), 'sub' => 'Order by ' . $r['order_by'] . ' – runs out ' . ($r['stock_out'] ?: 'soon') . ' (demand forecast: ' . $r['monthly'] . ' a month)' . ($m && $r['goods'] ? ' · goods ' . self::money($r['goods'], $b['currency']) : ''), 'link' => '#/direct-po?product=' . $r['id'] . '&qty=' . $r['order_qty'], 'button' => 'Create PO'];
        $c = $b['counts']; $figs = [['label' => 'Order now', 'value' => $c['order_now']], ['label' => 'This week', 'value' => $c['this_week']], ['label' => 'Covered', 'value' => $c['covered']]];
        if ($m) $figs[] = ['label' => 'Cash needed', 'value' => self::money((float) $b['cash_needed'], $b['currency'])];
        return self::out('order', $lines ? count($lines) . ' product' . (count($lines) === 1 ? '' : 's') . ' to order' . ($week ? ' this week' : '') : 'Nothing has to be ordered' . ($week ? ' this week' : ' now'),
            $lines, [['label' => 'Open the order board (ICC)', 'url' => '#/icc'], ['label' => 'Demand forecast', 'url' => '#/forecasts?tab=demand'], ['label' => 'Step by step: Buy', 'url' => '#/path/buy']], $figs,
            'From the order board: sales of the last months, stock on hand and on the way, and each supplier\'s lead time.' . ($c['no_sales'] ? " {$c['no_sales']} product(s) have no sales yet, so they are not counted." : ''));
    }

    private static function profit(object $u, int $ent, string $q): array
    {
        if (! Perm::has($u, 'money.SEE') && ! Mask::money($u)) return self::noMoney('profit');
        $p = self::period($q); $shops = self::shops($q, $ent); $base = Fx::base($ent);
        $one = count($shops) === 1 ? (int) array_key_first($shops) : null;
        $now = ProfitService::view($ent, 'shop', $p['from'], $p['to'], $one); $was = ProfitService::view($ent, 'shop', $p['prev_from'], $p['prev_to'], $one);
        $sum = function (array $v) use ($shops) { if (! $shops) return $v['total']; $t = ['units' => 0, 'sales' => 0.0, 'cost' => 0.0, 'mp_costs' => 0.0, 'expenses' => 0.0, 'profit' => 0.0];
            foreach ($v['rows'] as $r) if (isset($shops[(int) substr((string) $r['key'], 1)])) foreach ($t as $k => $_) $t[$k] += (float) ($r[$k] ?? 0); return $t; };
        $A = $sum($now); $B = $sum($was); $who = $shops ? implode(', ', $shops) : 'the company';
        $d = round((float) $A['profit'] - (float) $B['profit'], 2);
        $parts = ['sales' => [(float) $A['sales'] - (float) $B['sales'], 'Sales'], 'cost' => [-((float) $A['cost'] - (float) $B['cost']), 'Cost of the goods sold'], 'mp_costs' => [-((float) $A['mp_costs'] - (float) $B['mp_costs']), 'Marketplace fees, ads and refunds'], 'expenses' => [-((float) $A['expenses'] - (float) $B['expenses']), 'Expenses']];
        uasort($parts, fn ($x, $y) => $x[0] <=> $y[0]);
        $lines = [];
        foreach ($parts as $k => [$v, $label]) if (abs($v) >= 0.01) $lines[] = ['text' => $label . ': ' . ($v < 0 ? 'took ' : 'added ') . self::money(abs($v), $base), 'sub' => self::money((float) $B[$k], $base) . ' → ' . self::money((float) $A[$k], $base), 'link' => '#/profit?by=shop&from=' . $p['from'] . '&to=' . $p['to'] . ($one ? '&shop=' . $one : '')];
        // the products that moved the most (one shop or all)
        $pn = collect(ProfitService::view($ent, 'product', $p['from'], $p['to'], $one)['rows'])->keyBy('key'); $pw = collect(ProfitService::view($ent, 'product', $p['prev_from'], $p['prev_to'], $one)['rows'])->keyBy('key');
        $moves = $pn->keys()->merge($pw->keys())->unique()->map(fn ($k) => ['k' => $k, 'name' => $pn[$k]['name'] ?? $pw[$k]['name'] ?? $k, 'd' => (float) ($pn[$k]['profit'] ?? 0) - (float) ($pw[$k]['profit'] ?? 0), 'u' => [(int) ($pw[$k]['units'] ?? 0), (int) ($pn[$k]['units'] ?? 0)]])
            ->sortBy(fn ($x) => $d < 0 ? $x['d'] : -$x['d'])->filter(fn ($x) => abs($x['d']) >= 0.01)->take(3);
        foreach ($moves as $x) $lines[] = ['text' => $x['name'] . ': profit ' . ($x['d'] < 0 ? 'down ' : 'up ') . self::money(abs($x['d']), $base), 'sub' => "units {$x['u'][0]} → {$x['u'][1]}", 'link' => str_starts_with($x['k'], 'P') && $x['k'] !== 'P0' ? '#/inventory/' . substr($x['k'], 1) : null];
        $title = 'Profit of ' . $who . ' ' . $p['label'] . ': ' . self::money((float) $A['profit'], $base) . ' – ' . ($d ? ($d < 0 ? 'down ' : 'up ') . self::money(abs($d), $base) . ' on the period before' : 'the same as the period before');
        $why = $d < 0 && $lines ? 'The biggest reason: ' . mb_strtolower($lines[0]['text']) . '.' : null;
        return self::out('profit', $title, $lines, [['label' => 'Open the profit view', 'url' => '#/profit?by=product&from=' . $p['from'] . '&to=' . $p['to'] . ($one ? '&shop=' . $one : '')], ['label' => 'Every figure behind it', 'url' => '#/profit?by=shop&from=' . $p['from'] . '&to=' . $p['to']]],
            [['label' => 'Profit', 'value' => self::money((float) $A['profit'], $base)], ['label' => 'Before (' . $p['prev_from'] . ' – ' . $p['prev_to'] . ')', 'value' => self::money((float) $B['profit'], $base)], ['label' => 'Sales', 'value' => self::money((float) $A['sales'], $base)], ['label' => 'Units', 'value' => (int) $A['units']]],
            trim(($why ? $why . ' ' : '') . 'From confirmed sale lines, the cost of the lots they used, the booked marketplace money and expenses (' . $p['from'] . ' – ' . $p['to'] . ').' . (! $shops && preg_match('/\b(of|for|ka|ki)\b/u', mb_strtolower($q)) ? ' No shop of yours was named, so this is the whole company.' : '')));
    }

    private static function sales(object $u, int $ent, string $q): array
    {
        if (Hide::has($u, 'sales')) return self::out('sales', 'Sales figures are not shown to you', [['text' => 'The Owner has switched sales figures off on your access card. Ask the Owner if you need them.']], []);      // Phase 9.1
        $p = self::period($q); $shops = self::shops($q, $ent); $m = Mask::money($u); $base = Fx::base($ent);
        $one = fn ($from, $to) => Perm::mine(DB::table('t_sales'), 'fk_id_branch')->where('fk_id_ent', $ent)->where('sale_source', '<>', 'unmatched')->whereBetween('d_order', [$from, $to . ' 23:59:59'])->when($shops, fn ($x) => $x->whereIn('fk_id_branch', array_keys($shops)))
            ->selectRaw('COUNT(DISTINCT order_no) o, COALESCE(SUM(qty),0) u, COALESCE(SUM(total_amount_gbp),0) s')->first();
        $A = $one($p['from'], $p['to']); $B = $one($p['prev_from'], $p['prev_to']);
        $top = Perm::mine(DB::table('t_sales as s'), 's.fk_id_branch')->leftJoin('t_product_vendors as p', 'p.id', '=', 's.fk_product_id')->where('s.fk_id_ent', $ent)->whereBetween('s.d_order', [$p['from'], $p['to'] . ' 23:59:59'])->when($shops, fn ($x) => $x->whereIn('s.fk_id_branch', array_keys($shops)))
            ->whereNotNull('s.fk_product_id')->groupBy('s.fk_product_id', 'p.SKU_VENDOR', 'p.product_name_vendor')->orderByRaw('SUM(s.qty) DESC')->limit(5)->selectRaw('s.fk_product_id id, p.SKU_VENDOR sku, p.product_name_vendor name, SUM(s.qty) u, SUM(s.total_amount_gbp) v')->get();
        $lines = $top->map(fn ($r) => ['text' => trim($r->sku . ' · ' . mb_substr((string) $r->name, 0, 50), ' ·'), 'sub' => (int) $r->u . ' units' . ($m ? ' · ' . self::money((float) $r->v, $base) : ''), 'link' => '#/inventory/' . $r->id])->all();
        $figs = [['label' => 'Orders', 'value' => (int) $A->o], ['label' => 'Units', 'value' => (int) $A->u . ' (before ' . (int) $B->u . ')']];
        if ($m) $figs[] = ['label' => 'Sales', 'value' => self::money((float) $A->s, $base) . ' (before ' . self::money((float) $B->s, $base) . ')'];
        return self::out('sales', 'Sales ' . ($shops ? 'of ' . implode(', ', $shops) . ' ' : '') . $p['label'] . ': ' . (int) $A->o . ' orders, ' . (int) $A->u . ' units', $lines,
            [['label' => 'Open the sales', 'url' => '#/sales'], ['label' => 'Profit of the same days', 'url' => '#/profit?by=product&from=' . $p['from'] . '&to=' . $p['to']]], $figs, 'Sale lines of ' . $p['from'] . ' – ' . $p['to'] . ', compared with ' . $p['prev_from'] . ' – ' . $p['prev_to'] . '. The best sellers are listed.');
    }

    private static function cash(object $u, int $ent): array
    {
        if (! Perm::has($u, 'money.SEE') && ! Mask::money($u)) return self::noMoney('cash');
        $f = Forecasts::cash($ent); $b = $f['base']; $low = $f['lowest']; $lw = $f['lowest_with_orders'];      // THE BIG PLAN 5.2: 13 weeks, as due and with the planned orders
        $lines = collect($f['rows'])->map(fn ($r) => ['text' => $r['label'] . ': ' . self::money((float) $r['balance'], $b) . ($r['planned'] ? ' · with the planned orders ' . self::money((float) $r['with_orders'], $b) : ''), 'sub' => 'in ' . self::money((float) $r['in'], $b) . ' · out ' . self::money((float) $r['out'], $b)])->all();
        $short = $f['no_bank'] ? null : ($f['short'] ?? $f['short_with_orders']);
        if ($f['no_bank']) return self::out('cash', 'No company bank account in the tool yet – the weeks show only the money that moves', $lines, [['label' => 'Add the company bank account', 'url' => '#/bank'], ['label' => 'Open the forecasts', 'url' => '#/forecasts']],
            [['label' => 'Money in, 13 weeks', 'value' => self::money(array_sum(array_column($f['rows'], 'in')), $b)], ['label' => 'Money out, 13 weeks', 'value' => self::money(array_sum(array_column($f['rows'], 'out')), $b)], ['label' => 'Planned orders', 'value' => self::money((float) $f['planned_total'], $b)]],
            'The balance starts from 0 because the tool does not know what is in the bank – once the company bank account (and its statement) is in, the lowest point and the week money runs out are shown.');      // 8.1a
        return self::out('cash', 'Bank now ' . self::money((float) $f['bank_now'], $b) . ' – lowest in 13 weeks ' . self::money((float) $low['balance'], $b) . ' (' . $low['label'] . ')', $lines,
            [['label' => 'Open the forecasts', 'url' => '#/forecasts'], ['label' => 'Cash forecast in detail', 'url' => '#/forecast']],
            [['label' => 'Bank now', 'value' => self::money((float) $f['bank_now'], $b)], ['label' => 'Lowest point', 'value' => self::money((float) $low['balance'], $b)], ['label' => 'With the planned orders', 'value' => self::money((float) $lw['balance'], $b)], ['label' => 'Planned orders', 'value' => self::money((float) $f['planned_total'], $b)]],
            trim(($short ? 'Money runs out: ' . (string) $short['label'] . ($f['short'] ? '.' : ' if the planned orders are placed.') . ' ' : '') . 'Money due in (payouts, invoices) and out (supplier terms, freight, duty, subscriptions, expenses) week by week; the planned orders are the ones the demand forecast says to place in the 13 weeks.' . ($f['missing_rates'] ? ' Some amounts are left out – an exchange rate is missing.' : '')));
    }

    private static function stock(object $u, int $ent, string $q): array
    {
        $p = self::product($q, $ent);
        if (! $p) return self::out('stock', 'Which product?', [['text' => 'Write its SKU, ASIN or a word of its name, e.g. "stock of DEMO-BOWL".']], [['label' => 'Open the inventory', 'url' => '#/inventory']]);
        $rows = DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')->where('l.company_id', $ent)->where('l.fk_id_product', $p->id)->where('b.qty', '<>', 0)->where('c.kind', '<>', 'SHIPPED')
            ->groupBy('c.kind')->selectRaw('c.kind, SUM(b.qty) q')->pluck('q', 'kind');
        $names = ['WAREHOUSE' => 'In the warehouse', 'SHELF' => 'On a shelf', 'BIN' => 'In a bin', 'RECEIVING' => 'In receiving', 'DISPATCH' => 'Packed, at dispatch', 'TRANSIT' => 'On the way', 'DAMAGED' => 'Damaged'];
        $lines = []; foreach ($rows as $k => $n) $lines[] = ['text' => ($names[$k] ?? ucfirst(strtolower((string) $k))) . ': ' . (int) $n];
        $sold = (int) DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_product_id', $p->id)->where('d_order', '>=', date('Y-m-d', strtotime('-30 days')))->sum('qty');
        $all = (int) $rows->sum();
        return self::out('stock', trim($p->sku . ' · ' . mb_substr((string) $p->name, 0, 60), ' ·') . ': ' . $all . ' units', $lines ?: [['text' => 'No units in any place.']],
            [['label' => 'Open the product', 'url' => '#/inventory/' . $p->id], ['label' => 'Its order board line', 'url' => '#/icc/' . $p->id]],
            [['label' => 'All places', 'value' => $all], ['label' => 'Sold in 30 days', 'value' => $sold], ['label' => 'Cover', 'value' => $sold ? round($all / ($sold / 30)) . ' days' : '–']], 'From the stock ledger (lots by place).');
    }

    private static function today(object $u, int $ent): array
    {
        $t = Today::for($u, $ent); $lines = array_map(fn ($l) => ['text' => $l['title'], 'sub' => $l['why'] ?? '', 'link' => $l['url'] ?? null, 'button' => $l['button'] ?? null], array_slice($t['lines'], 0, 8));
        return self::out('today', $t['total'] ? $t['total'] . ' thing' . ($t['total'] === 1 ? '' : 's') . ' need you – the most important first' : 'Nothing waits for you', $lines, [['label' => 'Open Today', 'url' => '#/today'], ['label' => 'Step by step', 'url' => '#/paths']], [], 'Your own tasks, approvals within your limit, decisions, checks and alarms for your role.');
    }

    private static function decide(object $u, int $ent): array
    {
        if (! Mask::money($u) && ! in_array((string) $u->role_code, ['MANAGER'], true)) return self::noMoney('decide');
        $d = Decisions::all($ent); $lines = array_map(fn ($x) => ['text' => $x['label'] . ': ' . $x['title'], 'sub' => trim(($x['why'] ?? '') . ' · ' . ($x['money'] ?? ''), ' ·'), 'link' => $x['go'] ?? null, 'button' => $x['go_label'] ?? null], array_slice($d['items'], 0, 8));
        return self::out('decide', $lines ? count($d['items']) . ' decision' . (count($d['items']) === 1 ? '' : 's') . ' – the biggest money first' : 'No decision waits', $lines, [['label' => 'Open What to do next', 'url' => '#/decisions']], $lines ? [['label' => 'Money at stake', 'value' => self::money((float) $d['total'], $d['base'])]] : [],
            'From the decision rules: order now, ship another way, price, FBA stock, subscriptions, payments to chase, capital.');
    }

    private static function send(object $u, int $ent): array
    {
        if (! in_array('send', Paths::mine($u), true)) return self::out('send', 'Orders to send are not in your work', [['text' => 'Your menu has no dispatch screens.']]);
        $p = Paths::show($u, $ent, 'send');
        $lines = array_map(fn ($s) => ['text' => $s['ask'] . ' ' . ($s['left'] === null ? '' : ($s['done'] ? '– nothing' : '– ' . $s['left'])), 'sub' => $s['why'], 'link' => $s['screen']], $p['steps']);
        $late = collect($p['steps'])->firstWhere('key', 'late')['left'] ?? 0;
        return self::out('send', $late ? "$late order" . ($late === 1 ? ' is' : 's are') . ' late to send' : 'No order is late', $lines, [['label' => 'Step by step: Send orders', 'url' => '#/path/send'], ['label' => 'Open the orders', 'url' => '#/orders']]);
    }

    private static function alarms(object $u, int $ent): array
    {
        if (! in_array((string) $u->role_code, StraightThrough::ROLES, true)) return self::out('alarms', 'Alarms are for the Owner, managers and finance', []);
        $a = Alarms::page($ent); $lines = array_map(fn ($x) => ['text' => $x['title'], 'sub' => $x['detail'] ?? '', 'link' => $x['link'] ?? null, 'button' => 'Fix'], array_slice($a['rows'], 0, 8));
        foreach ($a['watched'] as $w) if ($w['n']) $lines[] = ['text' => $w['title'] . ': ' . $w['n'], 'sub' => $w['where'], 'link' => $w['link']];
        return self::out('alarms', count($a['rows']) ? count($a['rows']) . ' alarm' . (count($a['rows']) === 1 ? '' : 's') : 'No alarm', $lines, [['label' => 'Open Alarms', 'url' => '#/alarms']]);
    }

    private static function checks(object $u, int $ent): array
    {
        if (! in_array((string) $u->role_code, ['OWNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT', 'PARTNER'], true)) return self::out('checks', 'The checks are for the Owner, managers and finance', []);
        $c = ControlRoom::page($ent);
        $lines = array_map(fn ($r) => ['text' => $r['title'] . ': ' . $r['value'], 'sub' => $r['detail'] ?? '', 'link' => $r['fix'] ?? null], array_values(array_filter($c['rows'], fn ($r) => in_array($r['status'], ['bad', 'warn', 'red', 'amber'], true))));
        return self::out('checks', $c['run_at'] ? ($c['reds'] + $c['warns'] ? ($c['reds'] + $c['warns']) . ' check' . ($c['reds'] + $c['warns'] === 1 ? '' : 's') . ' to look at, ' . $c['green'] . ' green' : 'Everything checked is green (' . $c['green'] . ')') : 'The checks have not run yet',
            $lines, [['label' => 'Open the Control room', 'url' => '#/control']], [], $c['run_at'] ? 'Last check ' . substr((string) $c['run_at'], 0, 16) . ' – stock, books, bank, payouts, orders, lots, rates.' : null);
    }

    // ---------------- 8.1b: suppliers, customers, shops ----------------
    private static function supplierNamed(int $ent, string $q): ?object
    {
        $ql = mb_strtolower($q);
        foreach (DB::table('t_src_suppliers')->where('fk_id_ent', $ent)->where('f_active', 1)->get(['id', 'supplier_name', 'supplier_code']) as $s) {
            $n = mb_strtolower(trim((string) $s->supplier_name)); if ($n !== '' && str_contains($ql, $n)) return $s;
            if ($s->supplier_code && self::has($ql, mb_strtolower((string) $s->supplier_code))) return $s;
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $n) as $w) if (mb_strlen($w) >= 5 && ! in_array($w, ['trading', 'limited', 'company', 'industrial', 'technology', 'factory', 'supplier'], true) && self::has($ql, $w)) return $s;
        }
        return null;
    }

    private static function supplier(object $u, int $ent, string $q): array
    {
        $m = Mask::money($u); $base = Fx::base($ent); $s = self::supplierNamed($ent, $q);
        if (! $s) {      // "who is the best supplier for X": who supplied the product, how often, at what price, how late
            $p = self::product($q, $ent);
            if (! $p) return self::out('supplier', 'Which supplier, or for which product?', [['text' => 'Write the supplier\'s name or code, or "best supplier for <SKU>".']], [['label' => 'Open the suppliers', 'url' => '#/src-suppliers']]);
            $rows = DB::table('t_src_po_lines as l')->join('t_src_po as o', 'o.id', '=', 'l.fk_id_po')->join('t_src_suppliers as s', 's.id', '=', 'o.fk_id_supplier')->where('o.fk_id_ent', $ent)->where('l.fk_id_product', $p->id)->where('l.f_active', 1)->where('o.f_active', 1)
                ->whereRaw("UPPER(COALESCE(o.status,'')) NOT IN ('CANCELLED','DRAFT')")->groupBy('s.id', 's.supplier_name')->selectRaw('s.id, s.supplier_name, COUNT(DISTINCT o.id) pos, SUM(COALESCE(NULLIF(l.qty_confirmed,0), l.qty_ordered)) units, SUM(l.line_total) / NULLIF(SUM(COALESCE(NULLIF(l.qty_confirmed,0), l.qty_ordered)),0) avg_price, MAX(o.po_date) last')
                ->orderBy('avg_price')->get();
            $late = fn (int $sid) => (int) DB::table('t_src_shipments')->where('fk_id_ent', $ent)->where('fk_id_supplier', $sid)->whereNotNull('eta')->where(fn ($w) => $w->whereColumn('actual_arrival', '>', 'eta')->orWhere(fn ($x) => $x->whereNull('actual_arrival')->where('eta', '<', date('Y-m-d'))))->count();
            $usual = DB::table('t_product_vendors')->where('id', $p->id)->value('fk_id_default_supplier');
            $lines = $rows->map(fn ($r) => ['text' => $r->supplier_name . ($usual && (int) $usual === (int) $r->id ? ' (usual supplier)' : ''), 'sub' => (int) $r->pos . ' PO · ' . (int) $r->units . ' units' . ($m && $r->avg_price !== null ? ' · ' . number_format((float) $r->avg_price, 2) . ' a unit (PO currency)' : '') . ' · last ' . substr((string) $r->last, 0, 10) . (($l = $late((int) $r->id)) ? " · $l shipment(s) late" : ''), 'link' => '#/rec/supplier/' . $r->id])->all();
            return self::out('supplier', $lines ? 'Suppliers of ' . trim($p->sku . ' · ' . mb_substr((string) $p->name, 0, 40), ' ·') . ' – the cheapest first' : 'No PO of ' . $p->sku . ' yet', $lines,
                [['label' => 'Open the product', 'url' => '#/inventory/' . $p->id], ['label' => 'Ask suppliers for prices (RFQ)', 'url' => '#/list/src_rfq']], [], 'From every purchase order of the product: how many POs, units, the average price a unit and late shipments. "Best" here is the lowest price – look at the late shipments too.');
        }
        $pos = DB::table('t_src_po')->where('fk_id_ent', $ent)->where('fk_id_supplier', $s->id)->where('f_active', 1)->whereRaw("UPPER(COALESCE(status,'')) NOT IN ('RECEIVED','CLOSED','CANCELLED','DRAFT')")->orderByDesc('po_date')->get(['id', 'po_number', 'po_date', 'status', 'po_total']);
        $due = (float) DB::table('t_src_payment_terms as t')->join('t_src_po as o', 'o.id', '=', 't.fk_id_po')->where('o.fk_id_supplier', $s->id)->where('t.fk_id_ent', $ent)->where('t.f_active', 1)->where('t.remaining_amount', '>', 0)->sum('t.remaining_amount');
        $paid = (float) DB::table('t_src_payments')->where('fk_id_ent', $ent)->where('fk_id_supplier', $s->id)->where('f_active', 1)->sum('base_amount');
        $late = DB::table('t_src_shipments')->where('fk_id_ent', $ent)->where('fk_id_supplier', $s->id)->whereNull('actual_arrival')->whereNotNull('eta')->where('eta', '<', date('Y-m-d'))->get(['shipment_code', 'eta']);
        $lines = $pos->map(fn ($o) => ['text' => ($o->po_number ?: 'PO #' . $o->id) . ' · ' . ($o->status ?: 'open'), 'sub' => 'from ' . substr((string) $o->po_date, 0, 10) . ($m && $o->po_total ? ' · ' . number_format((float) $o->po_total, 2) . ' (PO currency)' : ''), 'link' => '#/rec/t_src_po/' . $o->id])->all();
        foreach ($late as $l) $lines[] = ['text' => 'Late shipment ' . $l->shipment_code, 'sub' => 'expected ' . $l->eta, 'link' => '#/src-transit'];
        $figs = [['label' => 'Open POs', 'value' => $pos->count()], ['label' => 'Late shipments', 'value' => $late->count()]];
        if ($m) { $figs[] = ['label' => 'Still to pay on his terms', 'value' => number_format($due, 2) . ' (PO currency)']; $figs[] = ['label' => 'Paid so far', 'value' => self::money($paid, $base)]; }
        return self::out('supplier', $s->supplier_name . ': ' . $pos->count() . ' open PO' . ($pos->count() === 1 ? '' : 's') . ($late->count() ? ', ' . $late->count() . ' late shipment(s)' : ''), $lines,
            [['label' => 'Open the supplier', 'url' => '#/rec/supplier/' . $s->id], ['label' => 'Payment schedule', 'url' => '#/supplier-schedule']], $figs, 'From his purchase orders, payment terms, payments and shipments.');
    }

    private static function customer(object $u, int $ent, string $q): array
    {
        $c = null;
        foreach (array_filter(preg_split('/[\s,?]+/u', $q), fn ($w) => preg_match('/\d{3,}/', $w)) as $w)      // an order number
            if ($cid = Perm::mine(DB::table('t_sales'), 'fk_id_branch')->where('fk_id_ent', $ent)->where('order_no', trim($w, '#'))->value('fk_id_customer')) { $c = (int) $cid; break; }
        if (! $c) { $words = array_filter(preg_split('/[^\p{L}]+/u', mb_strtolower($q)), fn ($w) => mb_strlen($w) >= 3 && ! in_array($w, array_merge(self::STOP, self::INTENTS['customer']), true));
            if ($words) { $x = DB::table('crm_customers')->where('fk_id_ent', $ent); foreach ($words as $w) $x->where('display_name', 'like', '%' . $w . '%'); $c = ($id = $x->orderByDesc('id')->value('id')) ? (int) $id : null; } }
        if (! $c) return self::out('customer', 'Which customer?', [['text' => 'Write his name or one of his order numbers.']], [['label' => 'Open the customers', 'url' => '#/customers']]);
        $d = Customers::page($ent, $c, $u); $st = $d['stats']; $m = Mask::money($u);
        $lines = array_map(fn ($o) => ['text' => $o['order'] . ' · ' . $o['date'] . ' · ' . ($o['sku'] ?? ''), 'sub' => ($o['shop'] ?? '') . ' · ' . $o['qty'] . ' unit(s)' . ($m ? ' · ' . number_format((float) $o['amount'], 2) : '') . ($o['refunded'] ? ' · refunded ' . $o['refunded'] : ''), 'link' => $o['url']], array_slice($d['orders'], 0, 8));
        $figs = [['label' => 'Orders', 'value' => $st['orders']], ['label' => 'Refunds', 'value' => $st['refunds'] . ' (' . $st['refund_rate'] . ' %)']];
        if ($m) $figs[] = ['label' => 'Spent', 'value' => self::money((float) $st['spent'], $d['currency'])];
        return self::out('customer', $d['customer']['name'] . ': ' . $st['orders'] . ' order' . ($st['orders'] === 1 ? '' : 's') . ($d['customer']['flagged'] ? ' · FLAGGED' : ''), $lines,
            [['label' => 'Open the customer', 'url' => '#/customer/' . $c]], $figs, trim(($d['warning']['text'] ?? '') . ' From his sale lines, refunds and cases' . ($d['customer']['notes'] ? ' · note: ' . $d['customer']['notes'] : '') . '.'));
    }

    private static function shopHealth(object $u, int $ent, string $q): array
    {
        $shops = self::shops($q, $ent);
        if (count($shops) !== 1) return self::out('shop', $shops ? 'Which of these shops?' : 'Which shop?', array_map(fn ($id, $n) => ['text' => $n, 'link' => '#/ask?q=' . rawurlencode('health of ' . $n)], array_keys($shops), $shops) ?: [['text' => 'Write the shop\'s name, e.g. "health of Demo Shop".']], [['label' => 'Open shop health', 'url' => '#/shop-health']]);
        $id = (int) array_key_first($shops); $name = $shops[$id]; $from = date('Y-m-d', strtotime('-30 days')); $m = Mask::money($u);
        $s = DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_id_branch', $id)->where('d_order', '>=', $from)->selectRaw('COUNT(DISTINCT order_no) o, COALESCE(SUM(qty),0) u, COALESCE(SUM(total_amount_gbp),0) v, SUM(refunded_at IS NOT NULL) r, SUM(wh_status IN (\'RESERVED\',\'SHORT\',\'PICKING\',\'PICKED\',\'PACKED\') AND dispatch_by < NOW()) late')->first();
        $ret = (int) DB::table('t_sale_returns as r')->join('t_sales as s', 's.id', '=', 'r.fk_id_sale')->where('s.fk_id_branch', $id)->where('r.created_at', '>=', $from)->count();
        $cases = (int) DB::table('t_sale_order_reminders as r')->join('t_sales as s', 's.id', '=', 'r.fk_id_t_sale_orders')->where('s.fk_id_branch', $id)->where('r.e_status', 'PENDING')->count();
        $notLive = (int) DB::table('t_product_listings')->where('fk_id_ent', $ent)->where('fk_id_branch', $id)->where('f_active', 1)->where(fn ($w) => $w->whereNull('status')->orWhere('status', '<>', 'ACTIVE'))->count();
        $h = DB::table('mo_shop_health')->where('fk_id_branch', $id)->orderByDesc('year')->orderByDesc('month')->first();
        $lines = [['text' => 'Late to send now: ' . (int) $s->late, 'link' => '#/orders'], ['text' => 'Open customer cases: ' . $cases, 'link' => '#/list/customer_case'], ['text' => 'Returns in 30 days: ' . $ret, 'link' => '#/returns'], ['text' => 'Listings not live: ' . $notLive, 'link' => '#/list/listing']];
        if ($h) $lines[] = ['text' => 'Health sheet ' . $h->month . '/' . $h->year . ' is filled in', 'sub' => 'the marketplace\'s own scores, typed each month', 'link' => '#/shop-health'];
        $figs = [['label' => 'Orders, 30 days', 'value' => (int) $s->o], ['label' => 'Units', 'value' => (int) $s->u], ['label' => 'Refunded lines', 'value' => (int) $s->r]]; if ($m) $figs[] = ['label' => 'Sales', 'value' => self::money((float) $s->v, Fx::base($ent))];
        $bad = (int) $s->late + $cases + $notLive;
        return self::out('shop', $name . ': ' . ($bad ? "$bad thing" . ($bad === 1 ? '' : 's') . ' to look at' : 'nothing to look at'), $lines, [['label' => 'Open shop health', 'url' => '#/shop-health'], ['label' => 'Profit of this shop', 'url' => '#/profit?by=product&shop=' . $id]], $figs, 'The last 30 days of the shop from its sale lines, returns, cases and listings.');
    }

    // ---------------- 8.1b: learning ----------------
    /** The questions not understood yet, grouped by their words (the Owner / Manager see everybody's). */
    public static function notUnderstood(int $ent): array
    {
        $g = [];
        foreach (DB::table('sys_ask_log')->where('fk_id_ent', $ent)->where('answered', 0)->orderByDesc('id')->limit(1000)->get(['question', 'q_key', 'created_at']) as $r) {
            $k = $r->q_key ?: self::key($r->question); if ($k === '') continue;
            $g[$k] ??= ['key' => $k, 'question' => $r->question, 'n' => 0, 'last' => (string) $r->created_at]; $g[$k]['n']++;
        }
        usort($g, fn ($a, $b) => $b['n'] <=> $a['n'] ?: strcmp($b['last'], $a['last']));
        return array_slice($g, 0, 50);
    }

    /** Teach: these words get that answer from now on (and the questions asked so far count as answered). */
    public static function teach(object $u, int $ent, string $question, string $intent): array
    {
        if (! isset(self::LABELS[$intent])) throw new \InvalidArgumentException('Choose which answer it should give.');
        $k = self::key($question); if ($k === '') throw new \InvalidArgumentException('The question has no words to learn.');
        DB::table('sys_ask_phrases')->updateOrInsert(['fk_id_ent' => $ent, 'phrase' => $k], ['intent' => $intent, 'taught_by' => $u->id, 'updated_at' => now(), 'created_at' => now()]);
        DB::table('sys_ask_log')->where('fk_id_ent', $ent)->where('answered', 0)->where('q_key', $k)->update(['answered' => 1, 'intent' => $intent]);
        return ['message' => 'Learned: "' . $k . '" → ' . self::LABELS[$intent] . '. Asked again, it gets that answer.'];
    }

    public static function forget(int $ent, int $id): array
    {
        if (! DB::table('sys_ask_phrases')->where('fk_id_ent', $ent)->where('id', $id)->delete()) throw new \InvalidArgumentException('Not found.');
        return ['message' => 'Forgotten.'];
    }

    /** For the owner: questions asked lately, and which were not understood (to teach it next). */
    public static function recent(object $u, int $ent): array
    {
        $boss = in_array((string) $u->role_code, ['OWNER', 'MANAGER'], true);
        $q = DB::table('sys_ask_log')->where('fk_id_ent', $ent)->when(! $boss, fn ($x) => $x->where('user_id', $u->id))->orderByDesc('id')->limit(20)->get(['question', 'intent', 'answered', 'created_at']);
        return ['recent' => $q, 'examples' => self::EXAMPLES] + ($boss ? ['not_understood' => self::notUnderstood($ent), 'labels' => self::LABELS,
            'learned' => DB::table('sys_ask_phrases')->where('fk_id_ent', $ent)->orderByDesc('id')->limit(100)->get(['id', 'phrase', 'intent', 'created_at'])] : []);
    }
}
