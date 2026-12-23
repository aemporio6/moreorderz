<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 23-12: "how much goods and how much money of each partner is where, now" – the whole and each partner.
 * What the business holds on a date (goods by place, money by place, owed to us, still to pay) must equal the partners' capital on that date.
 * Each partner's part of a line: a line of a venture inside the pool (e.g. money a marketplace holds for it) goes by the capital in THAT venture;
 * a pool line goes by the rest of each partner's capital. So every partner's column adds up to his own capital, to the penny.
 */
class PartnerHoldings
{
    public const KINDS = ['GOODS' => 'Goods (at cost)', 'MONEY' => 'Money', 'OWED' => 'Owed to us', 'DUE' => 'Still to pay'];
    public const PLACES = ['GOODS' => ['Our warehouse', 'At Amazon (FBA)', 'At another marketplace\'s warehouse', 'On the way', 'With the supplier (paid, not sent yet)'], 'MONEY' => ['In the bank', 'Held by Amazon', 'Held by TikTok', 'Held by eBay', 'Held by OnBuy', 'Held by Temu'],
        'OWED' => ['Owed by other accounts', 'Paid for others'], 'DUE' => ['VAT', 'Owed to a supplier', 'Owed to an owner']];

    private static function live(int $ent)
    {
        return DB::table('pc_holdings')->where('fk_id_ent', $ent)->whereNull('reverses_id')->whereNotIn('id', DB::table('pc_holdings')->where('fk_id_ent', $ent)->whereNotNull('reverses_id')->pluck('reverses_id')->all() ?: [0]);
    }

    public static function dates(int $ent): array { return self::live($ent)->distinct()->orderByDesc('as_of')->pluck('as_of')->map(fn ($d) => substr((string) $d, 0, 10))->all(); }

    /** The whole picture for a date (default: the newest date that has lines). $only = a partner who may see only himself. */
    public static function show(int $ent, ?string $date = null, ?int $only = null): array
    {
        $dates = self::dates($ent); $date = $date && strtotime($date) ? date('Y-m-d', strtotime($date)) : ($dates[0] ?? null);
        $base = ['dates' => $dates, 'date' => $date, 'kinds' => self::KINDS, 'places' => self::PLACES, 'pools' => []];
        if (! $date) return $base;
        $cap = PartnerCapital::compute($ent, 0, $date)['capital'];
        $vs = DB::table('pc_ventures')->where('fk_id_ent', $ent)->orderBy('id')->get()->keyBy('id');
        $root = function (int $v) use ($vs) { $n = 0; while (($vs[$v]->parent_id ?? null) && $n++ < 20) $v = (int) $vs[$v]->parent_id; return $v; };
        $lines = self::live($ent)->where('as_of', $date)->orderByRaw("FIELD(kind,'GOODS','MONEY','OWED','DUE')")->orderBy('place')->orderBy('id')->get()->groupBy(fn ($l) => $root((int) $l->venture_id));
        foreach ($vs as $rid => $r) {
            if ($r->parent_id) continue;
            $ls = $lines[$rid] ?? collect(); if ($ls->isEmpty()) continue;
            $tot = []; foreach ($cap as $v => $ps) if ($root((int) $v) === (int) $rid) foreach ($ps as $p => $x) $tot[$p] = ($tot[$p] ?? 0) + $x;
            $tot = array_filter($tot); arsort($tot); $rest = $tot; $parts = [];
            foreach ($ls->groupBy('venture_id') as $v => $own) {      // first the lines that belong to a venture inside the pool
                if ((int) $v === (int) $rid) continue;
                $w = array_filter($cap[$v] ?? [], fn ($x) => $x > 0) ?: array_filter($tot, fn ($x) => $x > 0);
                foreach (self::share($own, $w) as $id => $sp) { $parts[$id] = $sp; foreach ($sp as $p => $x) $rest[$p] = ($rest[$p] ?? 0) - $x; }
            }
            foreach (self::share($ls->where('venture_id', $rid), array_filter($rest, fn ($x) => $x > 0) ?: array_filter($tot, fn ($x) => $x > 0)) as $id => $sp) $parts[$id] = $sp;
            $rows = []; $sum = 0; $per = array_fill_keys(array_keys($tot), 0); $kinds = [];
            foreach ($ls as $l) {
                $a = self::signed($l); $sum += $a; $kinds[$l->kind]['total'] = ($kinds[$l->kind]['total'] ?? 0) + $a;
                foreach ($parts[$l->id] ?? [] as $p => $x) { $per[$p] = ($per[$p] ?? 0) + $x; $kinds[$l->kind]['parts'][$p] = ($kinds[$l->kind]['parts'][$p] ?? 0) + $x; }
                $rows[] = ['id' => (int) $l->id, 'kind' => $l->kind, 'place' => $l->place, 'item' => $l->item, 'units' => $l->units !== null ? (float) $l->units : null, 'amount' => $a, 'venture_id' => (int) $l->venture_id, 'venture' => $vs[$l->venture_id]->name ?? '', 'source' => $l->source, 'ref' => $l->ref, 'note' => $l->note, 'parts' => self::only($parts[$l->id] ?? [], $only)];
            }
            foreach ($kinds as $k => $x) $kinds[$k]['parts'] = self::only($x['parts'] ?? [], $only);
            $gap = []; foreach ($tot as $p => $x) $gap[$p] = $x - ($per[$p] ?? 0);
            $base['pools'][] = ['id' => (int) $rid, 'name' => $r->name, 'capital' => array_sum($tot), 'held' => $sum, 'gap' => array_sum($tot) - $sum, 'rows' => $rows, 'kinds' => $kinds,
                'partners' => collect($tot)->filter(fn ($x, $p) => ! $only || (int) $p === $only)->map(fn ($x, $p) => ['id' => (int) $p, 'name' => PartnerService::name((int) $p), 'capital' => $x, 'held' => $per[$p] ?? 0, 'gap' => $gap[$p]])->values()->all()];
        }
        return $base;
    }

    private static function signed(object $l): int { return $l->kind === 'DUE' ? -abs((int) $l->amount_p) : (int) $l->amount_p; }
    private static function only(array $parts, ?int $only): array { return $only ? array_intersect_key($parts, [$only => 1]) : $parts; }

    /** Lines shared one after the other on the running total, so each line adds up and each partner's column adds up. line id => [party => pence] */
    private static function share($lines, array $w): array
    {
        $out = []; if (! $w) return $out; $run = 0; $prev = array_fill_keys(array_keys($w), 0);
        foreach ($lines as $l) { $run += self::signed($l); $now = PartnerCapital::split($run, $w); $out[(int) $l->id] = []; foreach ($w as $p => $_) { $out[(int) $l->id][$p] = $now[$p] - $prev[$p]; } $prev = $now; }
        return $out;
    }

    public static function add(object $u, int $ent, array $d): array
    {
        PartnerCapital::canEdit($u);
        $v = (int) ($d['venture_id'] ?? 0); if (! DB::table('pc_ventures')->where('id', $v)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose the pool or venture.');
        if (! isset(self::KINDS[$d['kind'] ?? ''])) throw new \InvalidArgumentException('Choose what it is.');
        if (! strtotime((string) ($d['date'] ?? ''))) throw new \InvalidArgumentException('Choose the date.');
        $place = trim((string) ($d['place'] ?? '')); if ($place === '') throw new \InvalidArgumentException('Where is it?');
        $amt = (int) round(((float) ($d['amount'] ?? 0)) * 100); if ($amt === 0) throw new \InvalidArgumentException('Type the amount.');
        $src = isset(PartnerCapital::SOURCES[$d['source'] ?? '']) ? $d['source'] : 'MANUAL';
        if ($src === 'MANUAL' && trim((string) ($d['note'] ?? '')) === '') throw new \InvalidArgumentException('A figure typed by hand needs its reason.');
        $id = (int) DB::table('pc_holdings')->insertGetId(['fk_id_ent' => $ent, 'venture_id' => $v, 'as_of' => date('Y-m-d', strtotime($d['date'])), 'kind' => $d['kind'], 'place' => mb_substr($place, 0, 80), 'item' => mb_substr(trim((string) ($d['item'] ?? '')), 0, 120) ?: null,
            'units' => is_numeric($d['units'] ?? null) ? $d['units'] : null, 'amount_p' => $amt, 'source' => $src, 'ref' => mb_substr((string) ($d['ref'] ?? ''), 0, 120) ?: null, 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255) ?: null, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        return ['id' => $id, 'message' => 'Saved.'];
    }

    /** Never changed or deleted: a reversal line takes it out. */
    public static function reverse(object $u, int $ent, int $id, string $why): array
    {
        PartnerCapital::canEdit($u); if (trim($why) === '') throw new \InvalidArgumentException('Why is it taken out?');
        $l = (array) (self::live($ent)->where('id', $id)->first() ?? throw new \InvalidArgumentException('Not found, or already taken out.'));
        unset($l['id']); DB::table('pc_holdings')->insert(['reverses_id' => $id, 'note' => 'Taken out: ' . mb_substr($why, 0, 200), 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()] + $l);
        return ['message' => 'Taken out – the figures are worked out again.'];
    }

    /** Today's picture from the tool itself: stock by place at cost (the nightly snapshot's rules) and the pool's cash. Pulled again the same day = the older pull is taken out first. */
    public static function pull(object $u, int $ent, int $venture): array
    {
        PartnerCapital::canEdit($u);
        $v = DB::table('pc_ventures')->where('id', $venture)->where('fk_id_ent', $ent)->whereNull('parent_id')->first() ?? throw new \InvalidArgumentException('Choose the pool.');
        $day = date('Y-m-d'); StockSnapshot::build($ent, $day); $new = [];
        $rows = DB::table('fin_stock_snapshots')->where('company_id', $ent)->where('snapshot_date', $day)->get();
        // one line per product and place, so the screen says how many of each product lie where
        foreach ([['units_on_hand_warehouse', null, 'Our warehouse'], ['units_at_amazon', null, 'At Amazon (FBA)'], ['units_in_transit', 'value_in_transit', 'On the way'], ['units_in_production', 'value_in_production', 'With the supplier (paid, not sent yet)']] as [$q, $val, $place])
            foreach ($rows as $r) { $n = (int) $r->$q; if ($n <= 0) continue; $a = (int) round(($val ? (float) $r->$val : $n * (float) $r->landed_cost_per_unit) * 100);
                $new[] = ['kind' => 'GOODS', 'place' => $place, 'item' => $r->sku, 'units' => $n, 'amount_p' => $a, 'note' => $a ? 'Stock in the tool at cost' : 'No cost in the tool yet – counted as £0']; }
        foreach (PartnerCapital::cash($ent) as $c) if ($c['venture_id'] === $venture && $c['now']) $new[] = ['kind' => 'MONEY', 'place' => 'In the bank', 'item' => null, 'units' => null, 'amount_p' => $c['now'], 'note' => 'Pool cash by its cash lines – compare with the bank balance'];
        if (! $new) throw new \InvalidArgumentException('Nothing to bring: no stock with a cost and no pool cash in the tool yet. Add the lines by hand.');
        DB::transaction(function () use ($u, $ent, $v, $day, $new) {
            foreach (self::live($ent)->where('venture_id', $v->id)->where('as_of', $day)->where('source', 'CALC')->pluck('id') as $old) self::reverse($u, $ent, (int) $old, 'brought again from the tool');
            foreach ($new as $n) DB::table('pc_holdings')->insert($n + ['fk_id_ent' => $ent, 'venture_id' => $v->id, 'as_of' => $day, 'source' => 'CALC', 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        });
        return ['message' => count($new) . ' line(s) brought from the tool for today. Add what it cannot know: money marketplaces hold, owed to us, VAT to pay.', 'date' => $day];
    }

}
