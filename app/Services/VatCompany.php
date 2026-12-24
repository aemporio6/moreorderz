<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 24-12 18:17: "a separate VAT switch for every company, not one for the whole system". The switch of a company is "VAT registered" in the
 * Accountancy Hub (Tax & filings › Companies, or the company itself) with its date, scheme and quarters – the one place it is kept.
 * - As soon as one company is marked there, only the shops of marked companies count: output VAT, VAT to claim back, the return, the VAT card and the VAT
 *   share in Partner capital. Before that the old choice "Is the company registered for VAT?" still speaks for the whole workspace.
 * - Only UK shops: a shop on a marketplace of another country has its own registration there and is not shown. Goods a UK shop sent abroad are 0 %.
 * - A company without VAT is watched against the registration limit (12 months of sales, setting VAT_THRESHOLD, 90,000).
 */
class VatCompany
{
    /** id => row of every company marked as registered. */
    public static function registered(int $ent): array
    {
        return Memo::of("vat_reg:$ent", fn () => DB::table('acc_company_settings as s')->join('cat_company_house as c', 'c.id', '=', 's.fk_id_company')->where('s.fk_id_ent', $ent)->where('s.vat_registered', 1)->orderBy('s.id')
            ->get(['c.id', 'c.company_name', 'c.vat_no', 's.vat_reg_date', 's.vat_scheme', 's.vat_frequency', 's.vat_stagger'])->keyBy('id')->all());
    }

    /** Is anything of this workspace registered? */
    public static function any(int $ent): bool { return self::registered($ent) !== [] || Choices::get('VAT_REGISTERED', $ent) === '1'; }

    public static function on(int $ent, ?int $company, ?string $date = null): bool
    {
        $r = self::registered($ent); if (! $r) return Choices::get('VAT_REGISTERED', $ent) === '1';
        $c = $r[(int) $company] ?? null; if (! $c) return false;
        return ! $c->vat_reg_date || ! $date || substr($date, 0, 10) >= substr((string) $c->vat_reg_date, 0, 10);
    }

    /** Is the VAT of this shop ours to pay and to claim (its company is registered on that day, the marketplace is in the UK)? */
    public static function shop(int $ent, ?int $shop, ?string $date = null): bool
    {
        if (! self::registered($ent)) return Choices::get('VAT_REGISTERED', $ent) === '1';
        if (! $shop) return false; $b = DB::table('t_branches')->where('id', $shop)->first(['fk_id_company', 'fk_id_marketplace']);
        return $b && ! in_array((int) $b->fk_id_marketplace, self::abroad(), true) && self::on($ent, (int) $b->fk_id_company, $date);
    }

    /** A cost: the shop it was for says whose it is; without a shop the bank account's company. Neither known → not claimed (the VAT stays in the cost). */
    public static function cost(int $ent, ?int $shop, ?int $bank, ?string $date = null): bool
    {
        if (! self::registered($ent)) return Choices::get('VAT_REGISTERED', $ent) === '1';
        return $shop ? self::shop($ent, $shop, $date) : self::on($ent, $bank ? (int) DB::table('fin_bank_accounts')->where('id', $bank)->value('fk_id_company') : null, $date);
    }

    /** What a line on account 1400 carries: whose VAT it is (so two registered companies never mix). */
    public static function tag(int $ent, ?int $shop, ?int $bank = null): array
    {
        if (! self::registered($ent)) return [];
        $c = (int) ($shop ? DB::table('t_branches')->where('id', $shop)->value('fk_id_company') : DB::table('fin_bank_accounts')->where('id', (int) $bank)->value('fk_id_company'));
        return $c ? ['ref_type' => 'COMPANY', 'ref_id' => $c] : [];
    }

    /** The shops that count for VAT (of one company, or of every registered one); null = every shop (nothing marked – the old way). */
    public static function shops(int $ent, ?int $company = null): ?array
    {
        $r = array_keys(self::registered($ent)); if (! $r) return null;
        return DB::table('t_branches')->where('fk_id_ent', $ent)->whereIn('fk_id_company', $company ? array_intersect($r, [$company]) ?: [0] : $r)->whereNotIn('fk_id_marketplace', self::abroad() ?: [0])->pluck('id')->map(fn ($x) => (int) $x)->all();
    }

    /** Marketplaces of another country (Amazon.com, Amazon.de …). */
    public static function abroad(): array
    {
        return Memo::of('mp_abroad', fn () => DB::table('cat_marketplaces as m')->join('cat_country as c', 'c.id', '=', 'm.country_id')->whereNotIn(DB::raw('UPPER(c.iso_code)'), ['GB', 'UK', 'GBR', ''])->pluck('m.id')->map(fn ($x) => (int) $x)->all());
    }

    /** Sales of these shops that were sent out of the UK (0 %), per shop. */
    public static function exports(int $ent, string $from, string $to): array
    {
        return DB::table('t_sales')->where('fk_id_ent', $ent)->where('status', 'Confirmed')->whereBetween('d_order', [$from, $to])->whereNotNull('ship_to_country_code')->whereNotIn(DB::raw('UPPER(ship_to_country_code)'), ['', 'GB', 'UK', 'GBR'])
            ->groupBy('fk_id_branch')->selectRaw('fk_id_branch b, SUM(COALESCE(total_amount_gbp, total_amount)) v')->pluck('v', 'b')->map(fn ($x) => (float) $x)->all();
    }

    /** The switch of one company. What is booked already is never changed; a company with a booked return cannot simply be switched off. */
    public static function set(int $ent, int $company, bool $on, array $d, ?object $u): array
    {
        $co = DB::table('cat_company_house')->where('id', $company)->first() ?? throw new \InvalidArgumentException('Company not found.'); $key = ['fk_id_ent' => $ent, 'fk_id_company' => $company];
        if (! $on && DB::table('mo_vat_returns')->where($key)->whereIn('status', ['BOOKED', 'PAID'])->exists()) throw new \InvalidArgumentException("{$co->company_name} has VAT returns in the books – it cannot be set as never registered. Ask the accountant about a deregistration date.");
        $v = ['vat_registered' => $on ? 1 : 0];
        if ($on) { $date = Parse::date(trim((string) ($d['date'] ?? ''))); if (! $date) throw new \InvalidArgumentException('Write the date the company is registered from (it stands on the VAT certificate).');
            $v += ['vat_reg_date' => $date, 'vat_frequency' => in_array($d['frequency'] ?? '', ['Q', 'M', 'A'], true) ? $d['frequency'] : 'Q', 'vat_stagger' => max(1, min(3, (int) ($d['stagger'] ?? 1) ?: 1)), 'vat_scheme' => mb_substr(trim((string) ($d['scheme'] ?? '')) ?: 'Standard', 0, 40)]; }
        $was = DB::table('acc_company_settings')->where($key)->first();
        if ($was) DB::table('acc_company_settings')->where($key)->update($v + ['updated_by' => $u->id ?? 0, 'updated_at' => now()]); else DB::table('acc_company_settings')->insert(RecordService::fillNotNull('acc_company_settings', $key + $v + ['f_tracked' => 1, 'updated_by' => $u->id ?? 0, 'updated_at' => now()]));
        $chg = []; foreach ($v as $k => $x) if ((string) ($was->$k ?? '') !== (string) $x) $chg[$k] = [$was->$k ?? null, $x]; if ($chg) Audit::log('acc_company_settings', $company, 'UPDATE', $chg, 'VAT switch', $ent);
        Memo::forget(); if (CompaniesHouse::on($ent, $company)) AccCompliance::rebuild($ent, $company);
        return ['message' => $on ? "{$co->company_name}: VAT is on from {$v['vat_reg_date']} – only its UK shops count." : "{$co->company_name}: VAT is off."];
    }

    public static function limit(int $ent): float { return (float) (Settings::get('VAT_THRESHOLD', $ent, '90000') ?: 90000); }

    /** Every company with a shop or a mark: registered or not, its sales of the last 12 months and how near the limit is. */
    public static function table(int $ent, ?string $today = null): array
    {
        $today ??= date('Y-m-d'); $from = date('Y-m-d', strtotime("$today -12 months +1 day")); $lim = self::limit($ent); $reg = self::registered($ent); $abroad = self::abroad();
        $sum = DB::table('t_sales as s')->join('t_branches as b', 'b.id', '=', 's.fk_id_branch')->where('s.fk_id_ent', $ent)->whereBetween('s.d_order', [$from, $today])->whereNotIn('s.status', ['Cancelled', 'Refunded'])->when($abroad, fn ($q) => $q->whereNotIn('b.fk_id_marketplace', $abroad))
            ->groupBy('b.fk_id_company')->selectRaw('b.fk_id_company c, SUM(COALESCE(s.total_amount_gbp, s.total_amount)) v')->pluck('v', 'c');
        $shops = DB::table('t_branches as b')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('b.fk_id_ent', $ent)->where('b.f_active', 1)->get(['b.fk_id_company', 'm.marketplace_short', 'b.shop_name', 'b.fk_id_marketplace'])->groupBy('fk_id_company');
        $out = [];
        foreach (DB::table('cat_company_house')->where(fn ($w) => $w->where('fk_id_ent', $ent)->orWhere('fk_id_ent', 0)->orWhereNull('fk_id_ent'))->where('f_active', 1)->orderBy('company_name')->get(['id', 'company_name']) as $c) {
            $on = isset($reg[$c->id]); $v = round((float) ($sum[$c->id] ?? 0), 2); if (! $on && ! isset($shops[$c->id]) && $v == 0.0) continue;
            $out[] = ['id' => (int) $c->id, 'name' => $c->company_name, 'registered' => $on, 'since' => $on ? $reg[$c->id]->vat_reg_date : null, 'sales_12m' => $v, 'pct' => $lim > 0 ? (int) round(100 * $v / $lim) : 0,
                'shops' => ($shops[$c->id] ?? collect())->map(fn ($s) => trim($s->marketplace_short . ' ' . $s->shop_name) . (in_array((int) $s->fk_id_marketplace, $abroad, true) ? ' (abroad)' : ''))->values()->all()];
        }
        usort($out, fn ($a, $b) => [$b['registered'], $b['sales_12m']] <=> [$a['registered'], $a['sales_12m']]);
        $no = ($shops[''] ?? collect())->merge($shops[0] ?? collect())->map(fn ($s) => trim($s->marketplace_short . ' ' . $s->shop_name))->values()->all();
        return ['limit' => $lim, 'rows' => $out, 'no_company' => $no];
    }

    /** Nightly: a company without VAT that reaches 80 % / 100 % of the limit – said once a month to the Owners. */
    public static function watch(int $ent, ?string $today = null): int
    {
        $n = 0; $t = self::table($ent, $today); $m = substr($today ?? date('Y-m-d'), 0, 7);
        foreach ($t['rows'] as $r) {
            if ($r['registered'] || $r['pct'] < 80) continue; $over = $r['pct'] >= 100;
            $text = "{$r['name']}: " . number_format($r['sales_12m'], 0) . ' of sales in 12 months – ' . ($over ? 'OVER the VAT limit of ' : "{$r['pct']} % of the VAT limit of ") . number_format($t['limit'], 0) . ($over ? '. It must register – ask the accountant today.' : '. Speak to the accountant before it is reached.');
            $key = 'VAT_WATCH_' . $r['id']; if (Settings::get($key, $ent, '') === $m . ($over ? 'O' : '')) continue; Settings::set($key, $m . ($over ? 'O' : ''), $ent);
            foreach (DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->where('fk_id_ent', $ent)->pluck('id') as $o) { Notify::push((int) $o, 'FINANCE', $text, '#/vat-return'); $n++; }
        }
        return $n;
    }
}
