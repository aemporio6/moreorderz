<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * One Save for a supplier's paper (owner 24-12): the order, the shipment, the carton figures of the products and the paper itself go in together – and come out together with one Undo.
 * plan() only looks: it says what would go where and why something cannot. save() does what was shown (the sign of the plan must still be the same), all or nothing.
 * Nothing is made from a guess: an order needs a known supplier, every product chosen, and lines that give the paper's total to the penny. No payment is ever made here.
 */
class PaperSave
{
    private const ORDER = ['Proforma invoice (PI)', 'Commercial invoice'];
    private const SHIP = ['Commercial invoice', 'Packing list'];
    private const CARTON = ['units_per_carton', 'carton_l', 'carton_w', 'carton_h', 'carton_gross_weight'];

    // ---------------- looking ----------------

    /** What one Save would do: ['steps' => [...], 'sign' => …]. $opt['other'] = the person says it is another order although number or total are known. */
    public static function plan(int $ent, int $id, object $u, array $opt = []): array
    {
        $d = DocDesk::open($ent, $id); $facts = json_decode((string) DB::table('mo_intake')->where('id', $id)->value('facts_json'), true) ?: []; $paper = $facts['paper'] ?? null;
        $goods = array_values(array_filter($d['lines'], fn ($l) => empty($l['fee']) && (float) $l['qty'] > 0)); $poId = (int) ($d['picks']['po'] ?? 0); $steps = []; $byName = []; foreach ($facts['desk']['extra'] ?? [] as [$k, $v]) $byName[mb_strtolower($k)] = $v;
        $po = $poId ? DB::table('t_src_po')->where('id', $poId)->where('fk_id_ent', $ent)->where('f_active', 1)->first() : null;
        $order = ! $po && in_array($d['kind'], self::ORDER, true) ? self::order($ent, $d, $goods, $paper, $u, ! empty($opt['other']), max(0.0, (float) ($opt['rate'] ?? 0)), $facts) : null; if ($order) $steps[] = $order;
        if ($po) $steps[] = ['key' => 'order', 'title' => 'Order ' . ($po->po_number ?: $po->po_code) . ' is already there', 'say' => ['Nothing is made twice – the paper goes on it.'], 'done' => true, 'can' => false, 'on' => false];
        if (in_array($d['kind'], self::SHIP, true)) { $s = self::ship($ent, $d, $goods, $paper, $po, $order, $u); if (empty($s['done'])) $s['boxes'] = array_map(fn ($b) => $b + ['hint' => $s['do']['fill'][$b['k']] ?? null], self::boxes($ent, 'ship', true, $byName)); $steps[] = $s; }
        if ($goods && ($c = self::cartons($ent, $d['lines'], $paper, $u))) $steps[] = $c;
        $sup = $d['supplier']; $steps[] = ['key' => 'file', 'title' => 'Keep the paper', 'say' => [$po ? 'On order ' . ($po->po_number ?: $po->po_code) . ' as ' . $d['kind'] . '.' : ($order ? 'On the new order as ' . $d['kind'] . ($sup ? ' (without the order: on ' . $sup['name'] . ').' : '.') : ($sup ? 'On ' . $sup['name'] . ' as ' . $d['kind'] . '.' : 'In Documents as ' . $d['kind'] . '.'))], 'can' => true, 'on' => true, 'fixed' => true];
        if ($d['status'] !== 'NEW') foreach ($steps as &$s) { $s['can'] = $s['on'] = false; $s['why'] = 'This paper was already placed.'; } unset($s);
        return ['id' => $id, 'name' => $d['name'], 'kind' => $d['kind'], 'win' => $facts['desk']['win'] ?? null, 'steps' => array_map(fn ($s) => array_diff_key($s, ['do' => 1]), $steps), 'sign' => md5(json_encode([$steps, $poId, $sup['id'] ?? 0])), '_steps' => $steps, '_po' => $po, '_sup' => $sup];
    }

    private static function n(float $x, int $dec = 2): string { return rtrim(rtrim(number_format($x, $dec), '0'), '.'); }

    /** The new order, or why it cannot be made. */
    private static function order(int $ent, array $d, array $goods, ?array $paper, object $u, bool $other, float $typed = 0.0, array $facts = []): array
    {
        $why = []; $f = fn ($k) => $d['fields'][$k]['value'] ?? null; $sup = (int) ($d['supplier']['id'] ?? 0); $cur = (string) $f('currency'); $tot = is_numeric($f('total')) ? round((float) $f('total'), 2) : null; $ref = trim((string) $f('invoice_no'));
        $date = (string) $f('date'); $given = (bool) preg_match('/^\d{4}-\d\d-\d\d$/', $date); if (! $given) $date = date('Y-m-d');
        if (! Perm::has($u, 'buying.BUY')) $why[] = 'Your role cannot make orders.';
        if (! $sup) $why[] = 'Pick the supplier.';
        if ($cur === '') $why[] = 'Pick the currency.';
        if ($date > date('Y-m-d', strtotime('+1 day'))) $why[] = 'The date ' . $date . ' is in the future – check it.';
        if (! $goods) $why[] = 'No goods lines with a quantity.';
        if ($tot === null) $why[] = 'The total is empty – type it from the paper.';
        $np = count(array_filter($goods, fn ($l) => empty($l['product']))); $ns = count(array_filter($goods, fn ($l) => ! empty($l['product']) && ($l['sure'] ?? true) === false));
        if ($np) $why[] = $np . ' line(s) have no product yet.'; if ($ns) $why[] = $ns . ' line(s) have a product that is only a guess – press “Right” on them.';
        $lines = []; $sum = 0.0; $bad = 0; $zero = 0; $off = 0.0;
        foreach ($d['lines'] as $l) { $q = (float) $l['qty']; $p = (float) $l['rate']; $a = round((float) $l['amount'], 2);
            if (! empty($l['fee'])) { if ($a < 0) { $off += $a; continue; } if ($a > 0) { $lines[] = self::fee((string) $l['desc'], $a); $sum += $a; } continue; }
            if ($q <= 0) { if ($a != 0.0) $bad++; continue; }
            $w = PoLines::amount($q, $p); if ($a == 0.0) $a = $w; if ($p < 0 || $a < 0 || abs($w - $a) > max(0.02, $a * 0.001)) { $bad++; continue; } if ($a == 0.0) $zero++;
            $lines[] = ['product' => (int) $l['product'], 'name' => null, 'variation' => mb_substr((string) $l['desc'], 0, 190), 'qty' => $q, 'unit_price' => $p, 'other_charges' => round($a - $w, 2), 'units_per_carton' => self::whole($l) ? (int) $l['per'] : 0]; $sum += $a; }
        $less = null; if ($off < 0) {      // an order holds no minus line: money taken off comes out of the biggest cost line, and its name says so
            $big = null; foreach ($lines as $i => $l) if (empty($l['product']) && isset($l['line_type']) && $l['unit_price'] + $off > 0.004 && ($big === null || $l['unit_price'] > $lines[$big]['unit_price'])) $big = $i;
            if ($big === null) $why[] = 'Money taken off (' . number_format($off, 2) . ') is on the paper and there is no cost line it could come out of. Take it out of a line by hand.';
            else { $lines[$big]['unit_price'] = round($lines[$big]['unit_price'] + $off, 2); $lines[$big]['name'] = mb_substr($lines[$big]['name'], 0, 150) . ' (less ' . number_format(-$off, 2) . ')'; $sum += $off; $less = 'the ' . number_format(-$off, 2) . ' taken off comes out of “' . mb_substr($lines[$big]['name'], 0, 60) . '”'; $off = 0.0; } } if ($bad) $why[] = $bad . ' line(s) where quantity × price is not the amount.'; if ($zero) $why[] = $zero . ' line(s) without a price.';
        $sum = round($sum, 2); $note = $less;
        if ($tot !== null && $lines && ! $bad && $off == 0.0) { $gap = round($tot - $sum, 2); $under = $paper && ($paper['total'] ?? null) !== null && str_contains((string) ($paper['why'] ?? ''), 'plus the fee') ? round($paper['total'] - array_sum(array_map(fn ($l) => round((float) $l['amount'], 2), $paper['lines'])), 2) : 0.0;
            if ($gap > 0.05 && abs($gap - $under) <= 0.05) { $lines[] = self::fee('Service fee written under the goods', $gap); $sum = $tot; $note = 'the fee under the goods, ' . number_format($gap, 2) . ', is its own line'; }
            elseif ($gap != 0.0 && abs($gap) <= 0.05) { $lines[0]['other_charges'] = round(($lines[0]['other_charges'] ?? 0) + $gap, 2); $sum = $tot; $note = 'rounding ' . number_format($gap, 2) . ' on the first line'; }
            elseif ($gap != 0.0) $why[] = 'The lines give ' . number_format($sum, 2) . ', the total says ' . number_format($tot, 2) . '.'; }
        $rate = null; $needRate = false; if ($typed > 0 && $cur !== '' && $cur !== Fx::base($ent)) $rate = $typed; elseif ($cur !== '') { if ($cur === Fx::base($ent)) $rate = 1.0; else { $fx = DB::table('fin_fx_rates')->where('currency', $cur)->where('rate_date', '<=', $date)->orderByDesc('rate_date')->first(['rate_date', 'rate_to_gbp']); if ($fx) $rate = (float) $fx->rate_to_gbp; else { $needRate = true; $why[] = 'No exchange rate for ' . $cur . ' on or before ' . $date . ' – type it.'; } } }
        // the same order twice: its number, or its total, is already on an order of this supplier
        $ask = null; $dup = null; if ($sup) {
            $dup = SrcDuplicate::existing($ent, $sup, $ref); $cid = $dup ? DB::table('t_src_po')->where('fk_id_cycle', $dup->id)->where('fk_id_supplier', $sup)->where('f_active', 1)->pluck('id')->all() : [];
            $same = $tot === null ? [] : DB::table('t_src_po')->where('fk_id_ent', $ent)->where('fk_id_supplier', $sup)->where('f_active', 1)->whereNotIn('status', ['CANCELLED'])->whereBetween('po_total', [$tot - 0.01, $tot + 0.01])->orderByDesc('id')->limit(5)->get(['id', 'po_number', 'po_code', 'po_date'])->all();
            if ($both = array_values(array_filter($same, fn ($p) => in_array($p->id, $cid)))) $why[] = 'This paper is already order ' . ($both[0]->po_number ?: $both[0]->po_code) . ' – choose it in “Our PO”.';
            elseif ($same || $dup) { $ask = $same ? 'Order ' . ($same[0]->po_number ?: $same[0]->po_code) . ' of ' . substr((string) $same[0]->po_date, 0, 10) . ' has the same total. Is this paper another order?' : 'The number ' . $ref . ' is already on ' . $dup->cycle_code . ', with another total. Is this paper another order?'; if (! $other) $why[] = $ask; } }
        $dep = is_numeric($f('deposit')) ? round((float) $f('deposit'), 2) : null; $bal = is_numeric($f('balance')) ? round((float) $f('balance'), 2) : null; $terms = $dep !== null && $tot !== null && $dep > 0 && $dep < $tot && ($bal === null || ($bal > 0 && $dep + $bal <= $tot + 0.05));
        $mid = $terms && $bal !== null && $tot - $dep - $bal > 0.05 ? round($tot - $dep - $bal, 2) : 0.0;      // deposit + balance are less than the total: what is left is the stage in between
        $say = [($d['supplier']['name'] ?? '?') . ' · ' . count($goods) . ' product line(s) · ' . self::n(array_sum(array_column($goods, 'qty'))) . ' pieces', trim($cur . ' ' . number_format($sum, 2)) . ($rate && $cur !== Fx::base($ent) ? ' = £' . number_format($sum * $rate, 2) . ' at the rate ' . self::n($rate, 6) . ($typed > 0 ? ' typed by you' : ' of ' . ($fx->rate_date ?? $date)) : '') . ($note ? ' (' . $note . ')' : ''),
            'Date ' . $date . ($given ? ' as on the paper' : ' (no date on the paper: today)') . ($ref !== '' ? ' · their number ' . $ref : ''), $terms ? 'Payment plan: deposit ' . number_format($dep, 2) . ($mid ? ', second payment ' . number_format($mid, 2) : '') . ', balance ' . number_format($tot - $dep - $mid, 2) . '. Nothing is paid by this.' : ($dep !== null ? 'No payment plan: deposit and balance on the paper do not fit the total.' : 'No payment plan is on the paper; it is added on the order.') . ' Nothing is paid by this.'];
        $stages = $terms ? array_values(array_filter([['name' => 'Deposit', 'amount' => $dep, 'due' => $date], $mid ? ['name' => 'Second payment', 'amount' => $mid, 'due' => null] : null, ['name' => 'Balance', 'amount' => round($tot - $dep - $mid, 2), 'due' => $mid ? null : date('Y-m-d', strtotime($date . ' +30 days'))]])) : [];
        $mine = (int) ($d['picks']['co'] ?? 0); $cw = $mine ? 'the paper is written to it' : null; if (! $mine && ! $f('buyer') && $sup && ($mine = (int) DB::table('t_src_po')->where('fk_id_ent', $ent)->where('fk_id_supplier', $sup)->where('f_active', 1)->whereNotNull('fk_id_company_house')->orderByDesc('id')->value('fk_id_company_house'))) $cw = 'as on the last order of this supplier';
        $company = ['value' => $mine ?: null, 'why' => $cw ?? ($f('buyer') ? 'The paper is written to “' . $f('buyer') . '”, which is not in our list – choose.' : 'The paper names no company of ours – choose.'), 'options' => DocDesk::companies($ent)];
        return ['key' => 'order', 'title' => 'Make the order', 'say' => $say, 'can' => ! $why, 'on' => ! $why, 'why' => implode(' ', $why), 'ask' => $ask, 'company' => $company, 'stages' => $stages, 'total' => $tot, 'rate' => $cur !== '' && $cur !== Fx::base($ent) ? ['cur' => $cur, 'base' => Fx::base($ent), 'value' => $rate, 'need' => $needRate] : null, 'boxes' => self::boxes($ent, 'order'),
            'do' => ['supplier' => $sup, 'currency' => $cur, 'date' => $date, 'order_ref' => $ref ?: null, 'dup_reason' => $ask ? 'Another order: checked on the document desk by ' . ($u->name ?? 'a person') : null, 'lines' => $lines, 'total' => $tot, 'rate' => $typed > 0 ? $typed : null, 'notes' => 'From the paper ' . $d['name'] . ($ref !== '' ? ' – number ' . $ref : '') . DocDesk::extraText($facts)]];
    }

    private static function fee(string $name, float $a): array { return ['line_type' => preg_match('/agent|service|commission|佣金|服务/iu', $name) ? 'FEE' : 'COST', 'name' => mb_substr($name, 0, 190), 'qty' => 0, 'unit_price' => $a]; }

    /** Cartons × pieces = the quantity of the line, in whole pieces. */
    private static function whole(array $l): bool { $c = (float) ($l['ctns'] ?? 0); $p = (float) ($l['per'] ?? 0); return $c > 0 && $p > 0 && $p == floor($p) && abs($c * $p - (float) $l['qty']) < 0.01; }

    /** The shipment of the order (new or chosen): only what is still to ship; a shipment that is there already gets its empty boxes filled. */
    private static function ship(int $ent, array $d, array $goods, ?array $paper, ?object $po, ?array $order, object $u): array
    {
        $s = ['key' => 'ship', 'title' => 'Make the shipment', 'say' => [], 'can' => false, 'on' => false, 'why' => '']; $src = []; foreach ($paper['lines'] ?? [] as $l) $src[$l['row']] = $l;
        $c = array_sum(array_map(fn ($l) => (float) ($l['ctns'] ?? 0), $goods)); $pc = array_sum(array_column($goods, 'qty')); $kg = $cbm = 0.0; $allKg = $allCbm = $c > 0;
        foreach ($goods as $l) { $n = (float) ($l['ctns'] ?? 0); $x = $src[$l['row'] ?? -1] ?? []; if ($n <= 0) continue; if (! empty($x['gwc'])) $kg += $n * $x['gwc']; else $allKg = false; if (! empty($x['box'])) $cbm += $n * array_product($x['box']) / 1e6; else $allCbm = false; }
        $clash = ($paper['pack']['ok'] ?? null) === false; $fill = $clash || $c <= 0 ? [] : array_filter(['planned_cartons' => $c, 'total_gross_weight' => $allKg ? round($kg, 2) : null, 'total_cbm' => $allCbm ? round($cbm, 4) : null], fn ($x) => $x !== null);
        $box = $clash ? 'Cartons stay empty: the lines and the TOTAL row of the paper do not agree.' : ($fill ? self::n($c) . ' cartons' . (isset($fill['total_gross_weight']) ? ' · ' . self::n($fill['total_gross_weight']) . ' kg' : '') . (isset($fill['total_cbm']) ? ' · ' . self::n($fill['total_cbm'], 3) . ' m³' : '') : 'No cartons on the paper.');
        if (! Perm::has($u, 'buying.BUY')) return ['why' => 'Your role cannot make shipments.'] + $s;
        if (! $goods) return ['why' => 'No goods lines with a quantity.'] + $s;
        if (! $po) { if (! $order) return ['why' => 'Choose the order in “Our PO” first.'] + $s;
            return ['say' => ['All ' . self::n($pc) . ' pieces of the new order', $box, 'No sailing date: it is added on the shipment.'], 'can' => $order['can'], 'needs' => 'order', 'why' => $order['can'] ? '' : 'The order has to be made first.', 'do' => ['lines' => null, 'fill' => $fill]] + $s; }
        $left = []; foreach (DB::table('t_src_po_lines')->where('fk_id_po', $po->id)->where('f_active', 1)->where(fn ($q) => $q->whereNull('line_type')->orWhereIn('line_type', ['', 'PRODUCT']))->orderBy('id')->get() as $l) { $r = (float) $l->qty_confirmed - self::shipped((int) $l->id); if ($r > 0.0001) $left[] = ['id' => (int) $l->id, 'product' => (int) $l->fk_id_product, 'left' => $r]; }
        if (! $left) {      // everything is on a shipment: fill what is empty there
            $on = DB::table('t_src_shipments as s')->where('s.f_active', 1)->whereExists(fn ($q) => $q->from('t_src_shipment_po_link as k')->whereColumn('k.fk_id_shipment', 's.id')->where('k.fk_id_po', $po->id)->where('k.f_active', 1))->get(['s.*']);
            if ($on->count() !== 1) return ['why' => 'Everything on this order is already on ' . $on->count() . ' shipments.'] + $s; $on = $on[0]; $set = array_filter($fill, fn ($v, $k) => ! (float) $on->$k, ARRAY_FILTER_USE_BOTH);
            if (DB::table('t_src_shipment_po_link')->where('fk_id_shipment', $on->id)->where('f_active', 1)->sum('planned_qty') != $pc) $set = [];
            return $set ? ['title' => 'Fill the empty boxes of shipment ' . $on->shipment_code, 'say' => [$box], 'can' => true, 'on' => true, 'do' => ['on' => (int) $on->id, 'fill' => $set]] + $s : ['title' => 'Shipment ' . $on->shipment_code . ' is already there', 'done' => true, 'say' => ['Nothing to fill on it from this paper.']] + $s; }
        if (! in_array($po->status, ['CONFIRMED', 'SHIPPED'], true)) return ['why' => 'The order is ' . $po->status . ' – confirm it first.'] + $s;
        $take = []; $known = array_filter($goods, fn ($l) => ! empty($l['product']));
        if (! $known) { $sum = array_sum(array_column($left, 'left')); if (abs($sum - $pc) > 0.01) return ['why' => 'The paper names no products, and its ' . self::n($pc) . ' pieces are not the ' . self::n($sum) . ' still to ship.'] + $s; foreach ($left as $l) $take[] = ['po_line' => $l['id'], 'qty' => $l['left']]; $how = 'All ' . self::n($pc) . ' pieces still to ship (the paper names no products, its pieces are the same)'; }
        else { if (count($known) < count($goods) || array_filter($goods, fn ($l) => ($l['sure'] ?? true) === false)) return ['why' => 'Not every line has a sure product yet.'] + $s; $need = []; foreach ($goods as $l) $need[(int) $l['product']] = ($need[(int) $l['product']] ?? 0) + (float) $l['qty'];
            foreach ($left as $l) { $q = min($l['left'], $need[$l['product']] ?? 0); if ($q > 0) { $take[] = ['po_line' => $l['id'], 'qty' => $q]; $need[$l['product']] -= $q; } }
            if ($over = array_filter($need, fn ($x) => $x > 0.0001)) { $sk = DB::table('t_product_vendors')->where('id', array_key_first($over))->value('SKU_VENDOR'); return ['why' => $sk . ': ' . self::n(reset($over)) . ' more on the paper than is still to ship on this order.'] + $s; }
            $how = self::n($pc) . ' of the ' . self::n(array_sum(array_column($left, 'left'))) . ' pieces still to ship'; }
        return ['say' => [$how, $box, 'No sailing date: it is added on the shipment.'], 'can' => true, 'on' => $d['kind'] === 'Packing list', 'do' => ['lines' => $take, 'fill' => $fill]] + $s;
    }

    private static function shipped(int $line): float { return (float) DB::table('t_src_shipment_po_link as k')->join('t_src_shipments as s', 's.id', '=', 'k.fk_id_shipment')->where('k.fk_id_po_line', $line)->where('k.f_active', 1)->where('s.f_active', 1)->sum('k.actual_qty'); }

    /** The carton figures of each product: an empty box is filled, another figure is only offered (its own tick). */
    private static function cartons(int $ent, array $lines, ?array $paper, object $u): ?array
    {
        $src = []; foreach ($paper['lines'] ?? [] as $l) $src[$l['row']] = $l; $by = []; $skip = [];
        foreach ($lines as $l) { if (! empty($l['fee']) || empty($l['product']) || ($l['sure'] ?? true) === false || (float) ($l['per'] ?? 0) <= 0 || (! (float) $l['qty'] && ! (float) ($l['ctns'] ?? 0))) continue; $p = (int) $l['product'];      // a line with nothing in it on this paper
            if (! self::whole($l)) { $skip[$p] = 'cartons × pieces is not the quantity'; continue; }
            $x = $src[$l['row'] ?? -1] ?? []; $v = ['units_per_carton' => (int) $l['per']]; if ((float) ($x['per'] ?? 0) == (float) $l['per']) { if (! empty($x['box'])) [$v['carton_l'], $v['carton_w'], $v['carton_h']] = $x['box']; if (! empty($x['gwc'])) $v['carton_gross_weight'] = $x['gwc']; }
            if (! isset($by[$p])) { $by[$p] = $v; continue; } if ($by[$p]['units_per_carton'] !== $v['units_per_carton']) { $skip[$p] = 'two different carton fills on the paper'; continue; }
            foreach ($by[$p] as $k => $w) if (($v[$k] ?? null) != $w) unset($by[$p][$k]); }
        $by = array_diff_key($by, $skip); $all = []; foreach ($lines as $l) if (empty($l['fee']) && ! empty($l['product']) && ($l['sure'] ?? true) !== false && ((float) $l['qty'] || (float) ($l['ctns'] ?? 0))) $all[(int) $l['product']] = true;
        if (! $all) return null; $sku = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->whereIn('id', array_keys($all))->pluck('SKU_VENDOR', 'id'); $rows = []; $same = 0;
        foreach (array_slice(array_keys($all), 0, 400) as $p) { if (! isset($sku[$p])) continue; $v = $by[$p] ?? []; [$cur] = Packaging::values($p); $now = []; foreach (self::CARTON as $k) $now[$k] = (float) ($cur[$k] ?? 0) ? (float) $cur[$k] : null; $ch = []; $new = true;
            foreach ($v as $k => $x) if ((float) $now[$k] != (float) $x) { $ch[$k] = ['from' => $now[$k], 'to' => $x]; if ($now[$k]) $new = false; } if ($v && ! $ch) $same++;
            $rows[] = ['product' => $p, 'sku' => $sku[$p], 'changes' => $ch, 'now' => $now, 'v' => $v ?: null, 'on' => $ch && $new, 'text' => implode(', ', array_map(fn ($k, $c) => ['units_per_carton' => 'pieces in a carton', 'carton_l' => 'L', 'carton_w' => 'W', 'carton_h' => 'H', 'carton_gross_weight' => 'kg'][$k] . ' ' . ($c['from'] ? self::n($c['from']) . ' → ' : '') . self::n((float) $c['to']), array_keys($ch), $ch))]; }
        $read = array_filter($rows, fn ($r) => $r['changes']); $may = Perm::has($u, 'form:' . (RecordService::formOfTable('t_product_vendors') ?: 't_product_vendor') . ':EDIT'); $say = []; if ($same) $say[] = $same . ' product(s) already have these figures.'; foreach ($skip as $p => $w) if (isset($sku[$p])) $say[] = $sku[$p] . ': ' . $w . ' – fill it by hand if you know it.';
        if (array_filter($read, fn ($r) => ! $r['on'])) $say[] = 'Where the product already has another figure, you tick it.';
        return ['key' => 'cartons', 'title' => 'Carton figures into the products', 'say' => $say, 'rows' => $rows, 'can' => $rows && $may, 'on' => $may && (bool) array_filter($rows, fn ($r) => $r['on']), 'why' => $may ? '' : 'Your role cannot change products.'];
    }

    // ---------------- doing ----------------

    /** $in: sign (of the plan the person saw), order / ship (ticks), cartons (product ids), other. All or nothing. */
    public static function save(int $ent, int $id, array $in, object $u): array
    {
        $r = DB::transaction(function () use ($ent, $id, $in, $u) {
            $row = DB::table('mo_intake')->where('id', $id)->where('fk_id_ent', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Not found.');
            if ($row->status !== 'NEW') throw new \InvalidArgumentException('This paper was already placed.');
            $plan = self::plan($ent, $id, $u, $in); if (! hash_equals($plan['sign'], (string) ($in['sign'] ?? ''))) throw new \InvalidArgumentException('Something changed since you looked – look at it once more.');
            $st = array_column($plan['_steps'], null, 'key'); $go = function (string $k) use ($in, $st) { if (empty($in[$k])) return false; if (empty($st[$k]['can'])) throw new \InvalidArgumentException(($st[$k]['title'] ?? $k) . ': ' . ($st[$k]['why'] ?? 'not possible.')); return true; };
            $made = ['cycle' => 0, 'po' => 0, 'ship' => 0]; $ch = []; $msg = []; $po = (int) ($plan['_po']->id ?? 0); $learn = [];
            $mark = function (string $t, int $rid, array $before) use (&$ch) { $now = (array) DB::table($t)->where('id', $rid)->first(array_keys($before)); foreach ($before as $k => $v) if ((string) $v !== (string) $now[$k]) $ch[] = [$t, $rid, $k, $v, $now[$k]]; };
            if ($go('order')) { $o = $st['order']['do']; $pids = array_values(array_unique(array_filter(array_column($o['lines'], 'product')))); $was = DB::table('t_product_vendors')->whereIn('id', $pids)->pluck('fk_id_default_supplier', 'id')->all();
                $ox = self::typed($st['order']['boxes'], (array) ($in['orderx'] ?? [])); if (! empty($ox['notes'])) $o['notes'] .= "\n" . $ox['notes']; unset($ox['notes']);
                $x = DirectPo::save($ent, array_intersect_key($o, array_flip(['supplier', 'currency', 'date', 'order_ref', 'dup_reason', 'lines', 'notes', 'rate'])) + $ox); $po = $made['po'] = (int) $x['po']; $made['cycle'] = (int) $x['cycle'];
                if (abs($x['total'] - $o['total']) > 0.001) throw new \RuntimeException('The order would be ' . number_format($x['total'], 2) . ', the paper says ' . number_format($o['total'], 2) . ' – nothing was made.');
                if ($co = (int) ($in['company'] ?? 0)) { $cn = collect(DocDesk::companies($ent))->firstWhere('id', $co) ?? throw new \InvalidArgumentException('That company is not one of ours.'); DB::table('t_src_po')->where('id', $po)->update(['fk_id_company_house' => $co]); Audit::log('t_src_po', $po, 'UPDATE', ['Our company' => [null, $cn->name]], 'From the paper ' . $row->name, $ent); }
                $sg = isset($in['stages']) && is_array($in['stages']) ? self::stagesOf($in['stages'], $o['total']) : $st['order']['stages']; if ($sg) self::terms($ent, $po, $made['cycle'], $sg, $o['total']);
                foreach ($was as $p => $v) $mark('t_product_vendors', (int) $p, ['fk_id_default_supplier' => $v]); $learn = ['supplier' => $o['supplier'], 'products' => array_values(array_filter(array_column($o['lines'], 'product')))];
                $msg[] = 'order ' . DB::table('t_src_po')->where('id', $po)->value('po_number'); }
            if ($go('ship')) { $s = $st['ship']['do']; $sx = self::typed($st['ship']['boxes'], (array) ($in['shipx'] ?? [])); if (! empty($sx['etd']) && ! empty($sx['eta']) && $sx['eta'] < $sx['etd']) throw new \InvalidArgumentException('The arrival (ETA) is before the departure (ETD).'); $s['fill'] = array_merge($s['fill'], $sx); $sid = (int) ($s['on'] ?? 0);
                if (! $sid) { if (! $po) throw new \InvalidArgumentException('The shipment needs the order.'); $old = $made['po'] ? null : ['status' => DB::table('t_src_po')->where('id', $po)->value('status')]; $sid = $made['ship'] = BuyingService::createShipment(['po' => $po] + ($s['lines'] ? ['lines' => $s['lines']] : [])); if ($old) $mark('t_src_po', $po, $old);
                    if ($s['fill']) DB::table('t_src_shipments')->where('id', $sid)->update($s['fill']); SearchIndex::put((string) RecordService::formOfTable('t_src_shipments'), 't_src_shipments', $sid, $ent); Audit::log('t_src_shipments', $sid, 'INSERT', ['from the paper' => $row->name] + $s['fill'], null, $ent); $msg[] = 'shipment ' . DB::table('t_src_shipments')->where('id', $sid)->value('shipment_code'); }
                else { $old = (array) DB::table('t_src_shipments')->where('id', $sid)->first(array_keys($s['fill'])); DB::table('t_src_shipments')->where('id', $sid)->update($s['fill']); $mark('t_src_shipments', $sid, $old); Audit::log('t_src_shipments', $sid, 'UPDATE', array_map(fn ($k) => [$old[$k], $s['fill'][$k]], array_combine(array_keys($s['fill']), array_keys($s['fill']))), 'From the paper ' . $row->name, $ent); $msg[] = 'the shipment\'s cartons'; } }
            $pick = (array) ($in['cartons'] ?? []);
            if ($pick && $go('cartons')) { $rows = self::picked($st['cartons']['rows'], $pick); $cols = array_merge(self::CARTON, ['carton_cbm']); $old = []; foreach ($rows as $x) $old[$x['product']] = (array) DB::table('t_product_vendors')->where('id', $x['product'])->first($cols);
                $n = Packaging::apply($ent, $rows, $u)['updated']; foreach ($old as $p => $v) $mark('t_product_vendors', $p, $v); if ($n) $msg[] = 'cartons of ' . $n . ' product(s)'; }
            // the paper itself, by the one place that files papers
            [$e, $eid] = $po ? [RecordService::formOfTable('t_src_po') ?: 't_src_po', $po] : ($plan['_sup'] ? [RecordService::formOfTable('t_src_suppliers') ?: 'supplier', (int) $plan['_sup']['id']] : [null, 0]);
            $f = Intake::decide($ent, $id, ($e ? ['action' => 'attach', 'entity' => $e, 'entity_id' => $eid] : ['action' => 'keep']) + ['category' => $plan['kind']], $u); if (! empty($f['undo']['id'])) DB::table('sys_undo')->where('id', $f['undo']['id'])->delete();      // one Undo for all of it
            $links = [[$e ?: 'company', $eid ?: $ent]]; if ($made['ship']) { $sf = RecordService::formOfTable('t_src_shipments') ?: 't_src_shipments'; DB::table('sys_document_links')->insert(['fk_id_document' => $f['document'], 'entity' => $sf, 'entity_id' => $made['ship']]); $links[] = [$sf, $made['ship']]; }
            return ['made' => $made, 'ch' => $ch, 'learn' => $learn, 'doc' => (int) $f['document'], 'links' => $links, 'intake' => $id, 'ent' => $ent, 'msg' => $msg, 'name' => $row->name, 'open' => $po];
        });
        $p = array_diff_key($r, ['msg' => 1, 'name' => 1, 'open' => 1]) + ['refs' => self::refs($r['made']), 'audit' => (int) DB::table('sys_audit_log')->max('id')];
        $undo = strlen(json_encode($p)) < 60000 ? Undo::offer('paper', 'All of ' . $r['name'] . ($r['msg'] ? ': ' . implode(', ', $r['msg']) : ''), $p, $u) : null;
        return ['message' => $r['msg'] ? 'Saved: ' . implode(', ', $r['msg']) . ', and the paper on it.' : 'The paper is kept.', 'made' => $r['made'], 'po' => $r['open'], 'document' => $r['doc'], 'undo' => $undo];
    }

    /** The stages as the person left them: each has an amount, and together they are the total to the penny. An empty list = no plan. */
    private static function stagesOf(array $in, float $tot): array
    {
        $o = []; foreach (array_slice($in, 0, 12) as $x) { $x = (array) $x; $a = round((float) ($x['amount'] ?? 0), 2); $n = trim((string) ($x['name'] ?? '')); $due = (string) ($x['due'] ?? ''); if ($a == 0.0 && $n === '') continue;
            if ($a <= 0) throw new \InvalidArgumentException('Payment stage “' . $n . '” has no amount.'); if ($due !== '' && ! preg_match('/^\d{4}-\d\d-\d\d$/', $due)) throw new \InvalidArgumentException('Payment stage “' . $n . '”: the date is not right.'); $o[] = ['name' => $n !== '' ? mb_substr($n, 0, 100) : 'Payment ' . (count($o) + 1), 'amount' => $a, 'due' => $due ?: null]; }
        $sum = round(array_sum(array_column($o, 'amount')), 2); if ($o && abs($sum - $tot) > 0.004) throw new \InvalidArgumentException('The payment stages give ' . number_format($sum, 2) . ', the order is ' . number_format($tot, 2) . '.');
        return $o;
    }

    private static function terms(int $ent, int $po, int $cycle, array $stages, float $tot): void
    {
        DB::table('t_src_payment_terms')->where('fk_id_po', $po)->delete(); $left = 100.0; $n = count($stages);
        foreach ($stages as $i => $s) { $pct = $i === $n - 1 ? round($left, 2) : round($s['amount'] / $tot * 100, 2); $left -= $pct;
            DB::table('t_src_payment_terms')->insert(['fk_id_ent' => $ent, 'fk_id_cycle' => $cycle, 'fk_id_po' => $po, 'term_no' => $i + 1, 'milestone' => $s['name'], 'pct' => $pct, 'planned_amount' => $s['amount'], 'paid_amount' => 0, 'remaining_amount' => $s['amount'], 'completion_pct' => 0, 'status' => 'DUE', 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now(), 'due_date' => $s['due'], 'due_rule' => $i === 0 ? 'ON_CONFIRM' : ($n === 2 ? 'BEFORE_SHIP' : null)]); }
        if ($n > 1) DB::table('t_src_po')->where('id', $po)->update(['deposit_pct' => round($stages[0]['amount'] / $tot * 100, 2), 'deposit_amount' => $stages[0]['amount']]);
    }

    /** What the paper seldom says and a person may add in the same window: the tool's own boxes of the order / the shipment, with their own dropdowns. */
    public static function boxes(int $ent, string $of, bool $opts = true, array $byName = []): array
    {
        $want = $of === 'ship' ? ['etd', 'eta', 'shipping_mode', 'fk_id_forwarder', 'container_number', 'container_type', 'fcl_lcl', 'booking_number', 'fk_id_port_loading', 'fk_id_port_discharge', 'cargo_ready_date', 'fk_id_warehouse', 'planned_cartons', 'total_gross_weight', 'total_cbm', 'tracking_url']
            : ['fk_id_incoterm' => 'incoterm', 'fk_id_payment_term' => 'payment_term', 'expected_production_date' => 'expected_ready', 'required_ship_date' => 'required_delivery', 'notes' => 'notes'];
        $out = []; $by = []; foreach (Registry::fields($of === 'ship' ? 't_src_shipments' : 't_src_po') as $f) $by[$f['column_name']] ??= $f;
        foreach ($want as $c => $k) { if (is_int($c)) $c = $k; if (! ($f = $by[$c] ?? null)) continue; $sel = $f['type'] === 'select'; $o = []; if ($sel && $opts) { try { $o = array_map(fn ($x) => [(string) $x[0], (string) $x[1]], Registry::options($f, $ent, null, 1000)); } catch (\Throwable $e) { continue; } if (! $o) continue; }
            $b = ['k' => $k, 'label' => $f['label'], 'type' => $sel ? 'select' : ($f['type'] === 'date' ? 'date' : (in_array($f['type'], ['number', 'money'], true) ? 'number' : 'text')), 'options' => $o, 'value' => null]; $v = $byName[mb_strtolower((string) $f['label'])] ?? null;
            if ($v !== null && $v !== '') { if ($b['type'] === 'date') $b['value'] = DocDesk::date($v); elseif ($b['type'] === 'number') $b['value'] = DocDesk::num($v); elseif ($sel) { foreach ($o as $x) if (mb_strtolower($x[1]) === mb_strtolower(trim($v))) $b['value'] = $x[0]; } else $b['value'] = $v; }
            $out[] = $b; }
        return $out;
    }

    /** Only the boxes that were offered, each checked by its kind. */
    private static function typed(array $boxes, array $in): array
    {
        $o = []; foreach ($boxes as $b) { $v = $in[$b['k']] ?? null; $v = is_scalar($v) ? trim((string) $v) : ''; if ($v === '') continue; $bad = fn () => throw new \InvalidArgumentException($b['label'] . ': “' . mb_substr($v, 0, 40) . '” is not right.');
            if ($b['type'] === 'select') { in_array($v, array_column($b['options'], 0), true) || $bad(); $o[$b['k']] = $v; } elseif ($b['type'] === 'date') { preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $bad(); $o[$b['k']] = $v; }
            elseif ($b['type'] === 'number') { is_numeric($v) && $v >= 0 && $v < 1e9 || $bad(); $o[$b['k']] = (float) $v; } else { if ($b['k'] === 'tracking_url' && ! preg_match('~^https?://~i', $v)) $bad(); $o[$b['k']] = mb_substr($v, 0, $b['k'] === 'notes' ? 1000 : 250); } }
        return $o;
    }

    /** The carton rows the person ticked: by number as the paper has them, or with the figures as they stand in the window (changed or filled by hand). */
    private static function picked(array $rows, array $pick): array
    {
        $out = []; $by = array_column($rows, null, 'product'); $name = ['units_per_carton' => 'pieces in a carton', 'carton_l' => 'length', 'carton_w' => 'width', 'carton_h' => 'height', 'carton_gross_weight' => 'weight'];
        foreach ($pick as $x) { if (! is_array($x)) { if (($r = $by[(int) $x] ?? null) && $r['changes']) $out[] = $r; continue; } $r = $by[(int) ($x['product'] ?? 0)] ?? null; if (! $r) continue; $ch = [];
            foreach (self::CARTON as $k) { $v = trim((string) ($x[$k] ?? '')); if ($v === '') continue; if (! is_numeric($v) || $v <= 0 || $v > ($k === 'units_per_carton' ? 100000 : ($k === 'carton_gross_weight' ? 1000 : 300)) || ($k === 'units_per_carton' && $v != floor((float) $v))) throw new \InvalidArgumentException($r['sku'] . ': ' . $name[$k] . ' “' . mb_substr($v, 0, 20) . '” is not right.'); if ((float) $v != (float) ($r['now'][$k] ?? 0)) $ch[$k] = ['from' => $r['now'][$k] ?? null, 'to' => (float) $v]; }
            if ($ch) $out[] = ['changes' => $ch] + $r; }
        return $out;
    }

    // ---------------- taking it back ----------------

    /** Every row that hangs on what was made: table → ids. Anything new here later means somebody worked on with it. */
    private static function refs(array $made): array
    {
        static $cols = null; $cols ??= DB::table('information_schema.columns')->where('table_schema', DB::getDatabaseName())->whereIn('column_name', ['fk_id_cycle', 'fk_id_po', 'fk_id_shipment'])->whereNotIn('table_name', ['t_src_audit_log', 'src_po_pdf_versions'])->get(['table_name as t', 'column_name as c'])->all();
        $of = ['fk_id_cycle' => $made['cycle'], 'fk_id_po' => $made['po'], 'fk_id_shipment' => $made['ship']]; $out = [];
        foreach ($cols as $x) if ($v = $of[$x->c]) foreach (DB::table($x->t)->where($x->c, $v)->pluck('id') as $i) $out[$x->t][(int) $i] = (int) $i;
        foreach (['t_src_cycles' => 'cycle', 't_src_po' => 'po', 't_src_shipments' => 'ship'] as $t => $k) if ($made[$k]) $out[$t][(int) $made[$k]] = (int) $made[$k];
        return array_map('array_values', $out);
    }

    /** The one Undo: refused when something was paid, received, shipped or changed on it since. */
    public static function undo(array $p, object $u): string
    {
        $made = $p['made']; $had = $p['refs']; $names = ['t_src_payments' => 'a payment', 't_src_grn' => 'a goods receipt', 't_src_shipments' => 'another shipment', 't_src_po_lines' => 'a new order line', 't_src_landed_cost' => 'the landed cost', 't_src_investments' => 'an investment', 't_src_documents' => 'a document', 't_src_payment_terms' => 'a payment plan'];
        foreach (self::refs($made) as $t => $ids) if (array_diff($ids, $had[$t] ?? [])) throw new \InvalidArgumentException('It cannot be undone any more: ' . ($names[$t] ?? str_replace('_', ' ', preg_replace('/^t_src_/', '', $t))) . ' was added to it after that. Put it right on the order.');
        foreach ($had as $t => $ids) if (DB::table('sys_audit_log')->where('table_name', $t)->whereIn('record_id', $ids)->where('id', '>', (int) $p['audit'])->whereIn('action', ['UPDATE', 'DELETE'])->exists()) throw new \InvalidArgumentException('It cannot be undone any more: it was changed again after that. Put it right on the order.');
        if ($made['po'] && DB::table('t_src_po')->where('id', $made['po'])->whereNotNull('supplier_confirmed_at')->exists()) throw new \InvalidArgumentException('It cannot be undone any more: the supplier already confirmed the order.');
        $stay = [];
        foreach ($had as $t => $ids) if (Registry::hasColumn($t, 'f_active')) DB::table($t)->whereIn('id', $ids)->update(['f_active' => 0] + (Registry::hasColumn($t, 'updated_at') ? ['updated_at' => now()] : []));
        foreach (['po' => 't_src_po', 'cycle' => 't_src_cycles', 'ship' => 't_src_shipments'] as $k => $t) if ($made[$k]) { DB::table($t)->where('id', $made[$k])->update(['status' => 'CANCELLED']); Audit::log($t, (int) $made[$k], 'UPDATE', ['f_active' => [1, 0], 'status' => ['', 'CANCELLED']], 'Undo of a paper saved in one go', (int) $p['ent']);
            DB::table('sys_search_index')->where('entity', $t)->where('entity_id', $made[$k])->delete();
            DB::table('tasks')->whereIn('linked_module', array_filter([$t, RecordService::formOfTable($t)]))->where('linked_record_id', $made[$k])->whereIn('status', ['TODO', 'DOING', 'STUCK', 'REWORK'])->update(['status' => 'CANCELLED', 'cancelled_at' => now(), 'cancelled_by_user_id' => $u->id]); }
        foreach (array_reverse($p['ch']) as [$t, $rid, $k, $old, $new]) { if ((string) DB::table($t)->where('id', $rid)->value($k) !== (string) $new) { $stay[] = RecordService::refText($t, $rid) ?? "$t #$rid"; continue; } DB::table($t)->where('id', $rid)->update([$k => $old]); Audit::log($t, (int) $rid, 'UPDATE', [$k => [$new, $old]], 'Undo of a paper saved in one go', (int) $p['ent']); }
        foreach ($p['learn']['products'] ?? [] as $pid) { $w = DB::table('sys_learned_choices')->where(['fk_id_ent' => $p['ent'], 'context' => 'po.supplier', 'input_key' => mb_strtolower(trim((string) DB::table('t_product_vendors')->where('id', $pid)->value('SKU_VENDOR'))), 'chosen_value' => (string) $p['learn']['supplier']]); (clone $w)->where('times', '>', 0)->update(['times' => DB::raw('times - 1')]); (clone $w)->where('times', '<=', 0)->delete(); }
        foreach ($p['links'] as [$e, $eid]) DB::table('sys_document_links')->where(['fk_id_document' => $p['doc'], 'entity' => $e, 'entity_id' => $eid])->delete();
        DB::table('mo_intake')->where('id', $p['intake'])->update(['status' => 'NEW', 'done_json' => null, 'updated_at' => now()]);
        return 'Undone – everything this paper made is taken back, and the paper waits again.' . ($stay ? ' Not touched, because it was changed since: ' . implode(', ', array_unique($stay)) . '.' : '');
    }
}
