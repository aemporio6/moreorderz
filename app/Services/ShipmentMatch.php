<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 10-12 02:23: a shipping / freight invoice sent to the agent must be RECOGNISED – "247 boxes, £9,193 → that is SH-26-001".
 * Reads the shipping facts of a text (cartons, gross weight, CBM, container no., booking / B/L no., amount) and scores every shipment
 * and freight bill of the company against them, the way a matching engine does: a written reference decides by itself, the figures add up.
 *   container / booking / B/L / shipment code written in it  100
 *   cartons equal +30 · weight within 2 % +15 · CBM within 3 % +15 · amount within 0.5 % +30 · supplier / forwarder named +15 · date within 45 days +5
 * Each proposal carries its score and the reasons; the record is shown by its face (RecordFace), never by a bare number.
 * Nothing found and it clearly is a shipping paper → "Looks new" with the shipment form filled from what was read.
 */
class ShipmentMatch
{
    public static function facts(string $text): array
    {
        $t = ' ' . preg_replace('/\s+/u', ' ', $text) . ' '; $num = fn ($s) => (float) str_replace(',', '', $s);
        $f = [];
        if (preg_match('/(\d[\d,]*)\s*(?:ctns?|cartons?|boxes|box|pkgs?|packages|cases)\b/iu', $t, $m) || preg_match('/(?:ctns?|cartons?|boxes|no\.? of (?:packages|cartons)|total packages|pkgs?)\s*[:：]?\s*(\d[\d,]*)/iu', $t, $m)) $f['cartons'] = (int) $num($m[1]);
        if (preg_match('/(?:g\.?\s?w\.?|gross\s*weight|total\s*weight)\s*[:：]?\s*(\d[\d,]*(?:\.\d+)?)\s*(?:kgs?)?/iu', $t, $m) || preg_match('/(\d[\d,]*(?:\.\d+)?)\s*kgs?\b/iu', $t, $m)) $f['weight'] = $num($m[1]);
        if (preg_match('/(\d[\d,]*(?:\.\d+)?)\s*(?:cbm|m3|m³)\b/iu', $t, $m) || preg_match('/(?:cbm|volume|meas(?:urement)?)\s*[:：]?\s*(\d[\d,]*(?:\.\d+)?)/iu', $t, $m)) $f['cbm'] = $num($m[1]);
        if (preg_match('/\b([A-Z]{4}\d{7})\b/u', $t, $m)) $f['container'] = $m[1];
        if (preg_match('/(?:booking|b\/?l|bill of lading|awb|hbl|mbl)\s*(?:no\.?|number|#)?\s*[:：]?\s*([A-Z0-9][A-Z0-9-]{5,24})/iu', $t, $m)) $f['booking'] = strtoupper($m[1]);
        return $f;
    }

    /** @return array{0: array, 1: array} proposals, facts */
    public static function propose(int $ent, string $text, array $money, ?object $supplier, string $category): array
    {
        $f = self::facts($text); $hay = mb_strtoupper($text);
        $amt = $money['amount'] ?? null; $amt = $amt ? (float) $amt : null; $date = $money['date'] ?? null;
        $shippingWords = preg_match('/\b(shipment|shipping|freight|forwarder|container|bill of lading|b\/l|cbm|cartons?|ctns|etd|eta|port of|consignee|logistics)\b/iu', $text);
        if (! $f && ! ($amt && $shippingWords)) return [[], []];
        $props = [];
        $sf = RecordService::formOfTable('t_src_shipments'); $ff = RecordService::formOfTable('t_src_freight');
        $face = fn (string $t, int $id) => RecordFace::of($t, $id) ?? "#$id";
        $near = fn (?float $a, ?float $b, float $pct) => $a && $b && abs($a - $b) <= max(0.01, abs($b) * $pct);
        if ($sf) foreach (DB::table('t_src_shipments')->where('fk_id_ent', $ent)->where(fn ($w) => $w->whereNull('f_active')->orWhere('f_active', 1))->orderByDesc('id')->limit(1500)->get() as $s) {
            $sc = 0; $why = [];
            foreach (['container_number' => 'container', 'booking_number' => 'booking / B/L', 'shipment_code' => 'shipment code'] as $c => $l)
                if (($v = trim((string) ($s->$c ?? ''))) !== '' && mb_strlen($v) >= 5 && str_contains($hay, mb_strtoupper($v))) { $sc = 100; $why[] = "its $l $v is written in it"; }
            $ct = (int) ($s->actual_cartons ?: $s->planned_cartons ?: 0);
            if (isset($f['cartons']) && $ct && $f['cartons'] === $ct) { $sc += 30; $why[] = "$ct cartons"; }
            if (isset($f['weight']) && $near($f['weight'], (float) $s->total_gross_weight, 0.02)) { $sc += 15; $why[] = number_format((float) $s->total_gross_weight) . ' kg'; }
            if (isset($f['cbm']) && $near($f['cbm'], (float) $s->total_cbm, 0.03)) { $sc += 15; $why[] = $s->total_cbm + 0 . ' CBM'; }
            if ($supplier && (int) $s->fk_id_supplier === (int) $supplier->id) { $sc += 15; $why[] = 'the supplier ' . $supplier->supplier_name; }
            if ($date && ($d = $s->etd ?: $s->actual_departure ?: $s->cargo_ready_date) && abs(strtotime((string) $d) - strtotime((string) $date)) <= 45 * 86400) { $sc += 5; $why[] = 'the date is close'; }
            if ($sc >= 35) $props[] = ['action' => 'attach', 'entity' => $sf, 'entity_id' => (int) $s->id, 'category' => $category, 'title' => 'Put it on ' . $face('t_src_shipments', (int) $s->id), 'why' => implode(' · ', $why), 'score' => min(99, $sc)];
        }
        if ($ff && $amt) foreach (DB::table('t_src_freight')->where('fk_id_ent', $ent)->whereBetween('total_cost', [$amt * 0.995, $amt * 1.005])->orderByDesc('id')->limit(5)->get(['id', 'total_cost', 'fk_id_shipment']) as $fr)
            $props[] = ['action' => 'attach', 'entity' => $ff, 'entity_id' => (int) $fr->id, 'category' => $category === 'Other' ? 'Freight invoice' : $category, 'title' => 'Put it on ' . $face('t_src_freight', (int) $fr->id), 'why' => 'the amount ' . number_format($amt, 2) . ' is this freight bill\'s total', 'score' => 88];
        usort($props, fn ($a, $b) => $b['score'] <=> $a['score']); $props = array_slice($props, 0, 4);
        if ((! $props || $props[0]['score'] < 60) && $sf && ($f || $shippingWords)) $props[] = ['action' => 'form', 'form' => $sf, 'title' => 'Looks new – make a new shipment from it', 'why' => 'no shipment of yours has these figures' . ($f ? ' (' . self::say($f) . ')' : ''),
            'preset' => array_filter(['actual_cartons' => $f['cartons'] ?? null, 'total_gross_weight' => $f['weight'] ?? null, 'total_cbm' => $f['cbm'] ?? null, 'container_number' => $f['container'] ?? null, 'booking_number' => $f['booking'] ?? null, 'fk_id_supplier' => $supplier->id ?? null]), 'score' => 55];
        return [$props, $f ? ['shipping' => self::say($f)] : []];
    }

    public static function say(array $f): string
    {
        return implode(', ', array_filter([isset($f['cartons']) ? $f['cartons'] . ' cartons' : null, isset($f['weight']) ? number_format($f['weight']) . ' kg' : null, isset($f['cbm']) ? $f['cbm'] . ' CBM' : null, $f['container'] ?? null, isset($f['booking']) ? 'B/L ' . $f['booking'] : null]));
    }
}
