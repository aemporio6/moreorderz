<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Owner 10-12 06:25 – "purani tareekh ka rate wahin lock ho, aage change na ho; har batch mein saaf pata chale us waqt ka rate kya tha".
 * 1. history(): the ECB's whole rate history fills every missing old day (a rate typed by hand or already there is never overwritten).
 * 2. lockPos(): a PO in another currency without its rate takes the rate of its own PO date – once; a locked rate is never changed.
 * 3. lockLots(): every batch (lot) keeps its currency, the rate of its day and the unit cost in that currency, next to its locked GBP cost.
 * Runs by itself (after each receipt, every hour, and once after a deploy); it never changes a rate or a cost that is already set.
 */
class FxLock
{
    public const HIST = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-hist.xml';

    /** Fill missing days from the ECB history (from a date). Returns ['ok', 'days', 'saved']. Never throws. */
    public static function history(?string $from = null, ?string $xml = null): array
    {
        try {
            $from ??= self::earliestNeeded();
            $xml ??= (string) Http::timeout(120)->retry(2, 3000)->get(self::HIST)->throw()->body();
            $base = Fx::base(); $saved = 0; $days = 0;
            $have = DB::table('fin_fx_rates')->where('rate_date', '>=', $from)->get(['rate_date', 'currency'])->map(fn ($r) => $r->rate_date . '|' . $r->currency)->flip()->all();
            if (! preg_match_all("/<Cube\s+time=['\"](\d{4}-\d{2}-\d{2})['\"]\s*>(.*?)<\/Cube>/s", $xml, $days_m, PREG_SET_ORDER)) return ['ok' => false, 'error' => 'No days in the history file'];
            $rows = [];
            foreach ($days_m as $dm) {
                if ($dm[1] < $from) continue; $days++;
                preg_match_all("/currency=['\"]([A-Z]{3})['\"]\s+rate=['\"]([0-9.]+)['\"]/", $dm[2], $m, PREG_SET_ORDER);
                $perEur = ['EUR' => 1.0]; foreach ($m as $x) if ((float) $x[2] > 0) $perEur[$x[1]] = (float) $x[2];
                if (! isset($perEur[$base])) continue;
                foreach ($perEur as $cur => $r) { if ($cur === $base || isset($have[$dm[1] . '|' . $cur])) continue;
                    $rows[] = ['rate_date' => $dm[1], 'currency' => $cur, 'rate_to_gbp' => round($perEur[$base] / $r, 6), 'source' => 'ECB']; $saved++; }
                if (count($rows) >= 500) { DB::table('fin_fx_rates')->insertOrIgnore($rows); $rows = []; }
            }
            if ($rows) DB::table('fin_fx_rates')->insertOrIgnore($rows);
            return ['ok' => true, 'from' => $from, 'days' => $days, 'saved' => $saved];
        } catch (\Throwable $e) { return ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 200)]; }
    }

    /** The oldest day any paper still needs a rate for (POs, payments, lots), so the history is filled only as far back as needed. */
    public static function earliestNeeded(): string
    {
        $d = array_filter([DB::table('t_src_po')->min('po_date'), DB::table('t_src_payments')->min('payment_date'), DB::table('fin_lots')->min('received_date')]);
        return $d ? max('1999-01-04', substr((string) min($d), 0, 10)) : date('Y-m-d', strtotime('-2 years'));
    }

    /** A PO in another currency without its rate takes its own day's rate – once. */
    public static function lockPos(): int
    {
        $n = 0;
        foreach (DB::table('t_src_po')->where(fn ($w) => $w->whereNull('exchange_rate')->orWhere('exchange_rate', 0))->whereNotNull('fk_id_currency')->get(['id', 'fk_id_ent', 'fk_id_currency', 'po_date', 'created_at']) as $p) {
            $cur = Fx::code((int) $p->fk_id_currency, (int) $p->fk_id_ent); if ($cur === Fx::base((int) $p->fk_id_ent)) continue;
            $date = substr((string) ($p->po_date ?: $p->created_at ?: date('Y-m-d')), 0, 10);
            try { $rate = Fx::rate($cur, $date, (int) $p->fk_id_ent); } catch (\RuntimeException $e) { continue; }
            DB::table('t_src_po')->where('id', $p->id)->where(fn ($w) => $w->whereNull('exchange_rate')->orWhere('exchange_rate', 0))->update(['exchange_rate' => $rate, 'rate_locked_at' => now()]);
            Audit::log('t_src_po', (int) $p->id, 'UPDATE', ['exchange_rate' => $rate, 'why' => "rate of $date locked ($cur)"], 'FX lock', (int) $p->fk_id_ent); $n++;
        }
        return $n;
    }

    /** Every lot keeps the currency, rate and unit cost of its own day (from its PO; else the base currency at 1). Never overwrites. */
    public static function lockLots(?int $onlyId = null): int
    {
        $n = 0;
        $q = DB::table('fin_lots as l')->leftJoin('t_src_po as p', 'p.id', '=', 'l.po_id')->whereNull('l.fx_rate');
        if ($onlyId) $q->where('l.id', $onlyId);
        foreach ($q->limit(5000)->get(['l.id', 'l.company_id', 'l.unit_cost_gbp', 'l.received_date', 'l.created_at', 'p.fk_id_currency', 'p.exchange_rate', 'p.po_date']) as $l) {
            $ent = (int) $l->company_id; $cur = $l->fk_id_currency ? Fx::code((int) $l->fk_id_currency, $ent) : Fx::base($ent);
            $date = substr((string) ($l->po_date ?: $l->received_date ?: $l->created_at ?: date('Y-m-d')), 0, 10);
            if ($cur === Fx::base($ent)) $rate = 1.0;
            else { $rate = (float) $l->exchange_rate; if ($rate <= 0) { try { $rate = Fx::rate($cur, $date, $ent); } catch (\RuntimeException $e) { continue; } } }
            DB::table('fin_lots')->where('id', $l->id)->whereNull('fx_rate')->update(['fx_currency' => $cur, 'fx_rate' => $rate, 'fx_date' => $date, 'unit_cost_cur' => $rate > 0 ? round((float) $l->unit_cost_gbp / $rate, 4) : null]); $n++;
        }
        return $n;
    }

    /** All of it, in the right order. */
    public static function run(bool $withHistory = false): array
    {
        $h = $withHistory ? self::history() : null;
        return ['history' => $h, 'pos' => self::lockPos(), 'lots' => self::lockLots()];
    }
}
