<?php

namespace App\Services;

use App\Services\Connect\Connections;
use Illuminate\Support\Facades\DB;

/**
 * Owner 23-12 18:06: the courier account, kept from the mailbox (read only): every order, top-up and refund e-mail of a courier is one line – no buyer's name or address is kept.
 * An order e-mail lists its parcels only up to ten; a longer one gives just the number. A listed parcel whose postcode is an order of ours in those days goes to that marketplace by itself;
 * the person can set the account of any line by hand (then nothing changes it).
 * Against it stand the parcels an account needed (expense lines with a number of parcels). A line whose source is the marketplace's own report (its own label or warehouse, taken off in the payout) is found by that report. Found = on an e-mail's list; likely = the unlisted parcels of a month in which that account was seen on the lists; the rest = missing.
 */
class PartnerCourier
{
    public const COURIERS = ['parcel2go.com' => 'Parcel2Go', 'royalmail.com' => 'Royal Mail', 'evri.com' => 'Evri', 'dpd.co.uk' => 'DPD', 'inpost.co.uk' => 'InPost', 'yodel.co.uk' => 'Yodel'];
    public const KINDS = ['ORDER' => 'Labels bought', 'TOPUP' => 'Money put in', 'REFUND' => 'Money back'];
    private const OTHER = 'Not our orders in the tool';

    /** What one e-mail says; null = not a courier's money or order e-mail. */
    public static function parse(string $domain, string $subject, string $text): ?array
    {
        $c = null; foreach (self::COURIERS as $d => $n) if ($domain === $d || str_ends_with($domain, '.' . $d)) $c = $n; if (! $c) return null;
        $t = preg_replace(['/<https?:[^>]*>/', '/\s+/u'], ['', ' '], $text) ?? '';
        $k = preg_match('/order confirmation|label receipt|postage receipt|your (invoice|receipt)/i', $subject) ? 'ORDER' : (preg_match('/prepay confirmation|top.?up/i', $subject) ? 'TOPUP' : (preg_match('/refund/i', $subject) ? 'REFUND' : null)); if (! $k) return null;
        $money = preg_match('/£\s?([\d,]+\.\d{2})/u', $t, $m) ? (int) round((float) str_replace(',', '', $m[1]) * 100) : null; $n = 0; $codes = []; $listed = 0;
        if ($k === 'ORDER') {
            $parts = preg_split('/\bP2G\d{6,}\b/', $t); $listed = count($parts) - 1; $n = preg_match('/total parcels:?\s*(\d+)/i', $t, $m) ? (int) $m[1] : $listed;
            foreach (array_slice($parts, 1) as $p) $codes[] = preg_match('/\b([A-Z]{1,2}\d[A-Z\d]?) ?(\d[A-Z]{2})\b/i', mb_substr($p, 0, 260), $m) ? strtoupper($m[1] . $m[2]) : null;
            $money = preg_match('/(?:order total|total paid|amount paid|total cost)[^£]{0,20}£\s?([\d,]+\.\d{2})/iu', $t, $m) ? (int) round((float) str_replace(',', '', $m[1]) * 100) : null;      // "protected up to £175" is not a price
        }
        return ['courier' => $c, 'kind' => $k, 'ref' => preg_match('/(?:invoice\s*(?:no\.?|number)?:?\s*#?|order\s+)((?=[A-Z0-9-]*\d{4})[A-Z0-9][A-Z0-9-]{5,40})/i', $subject . ' ' . $t, $m) ? $m[1] : null, 'parcels' => $n, 'listed' => $listed, 'amount_p' => $money, 'codes' => $codes];
    }

    /** Whose parcels: postcode → our order of about that day → its marketplace: [account => parcels], [account => [month of the order => parcels]]. */
    private static function split(int $ent, array $codes, string $day): array
    {
        $o = []; $mon = []; if (! array_filter($codes)) return [$codes ? [self::OTHER => count($codes)] : [], []];
        $s = DB::table('t_sales as s')->leftJoin('t_branches as b', 'b.id', '=', 's.fk_id_branch')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('s.fk_id_ent', $ent)
            ->whereBetween('s.d_order', [date('Y-m-d', strtotime("$day -21 day")), date('Y-m-d', strtotime("$day +1 day"))])->whereIn(DB::raw("UPPER(REPLACE(s.ship_to_postcode,' ',''))"), array_values(array_unique(array_filter($codes))))
            ->orderBy('s.d_order')->selectRaw("UPPER(REPLACE(s.ship_to_postcode,' ','')) p, LEFT(s.d_order, 7) mo, m.marketplace_short m, m.marketplace_descr d")->get()->keyBy('p');
        $mine = DB::table('pc_account_months')->where('fk_id_ent', $ent)->distinct()->pluck('account')->all();      // the account's own name on Partner capital, when it is the same marketplace
        $name = function ($r) use ($mine) { if (! $r) return null; foreach ($mine as $a) if (stripos($r->m . ' ' . $r->d, $a) !== false) return $a; return $r->m ?: $r->d; };
        foreach ($codes as $c) { $r = $c ? $s[$c] ?? null : null; $a = $name($r); $k = $a ?: self::OTHER; $o[$k] = ($o[$k] ?? 0) + 1; if ($a) $mon[$a][$r->mo] = ($mon[$a][$r->mo] ?? 0) + 1; }
        return [$o, $mon];
    }

    public static function keep(int $ent, string $pid, string $domain, string $subject, string $text, string $at, ?string $box = null): bool
    {
        if (! ($x = self::parse($domain, $subject, $text)) || DB::table('pc_courier_mails')->where('fk_id_ent', $ent)->where('provider_id', $pid)->exists()) return false;
        [$sp, $mon] = self::split($ent, $x['codes'], substr($at, 0, 10));
        DB::table('pc_courier_mails')->insert(['fk_id_ent' => $ent, 'provider_id' => $pid, 'courier' => $x['courier'], 'kind' => $x['kind'], 'mail_at' => $at, 'ref' => $x['ref'], 'parcels' => $x['parcels'], 'listed' => $x['listed'], 'amount_p' => $x['amount_p'],
            'split_json' => json_encode($sp, JSON_UNESCAPED_UNICODE), 'months_json' => $mon ? json_encode($mon, JSON_UNESCAPED_UNICODE) : null, 'box' => $box, 'created_at' => now(), 'updated_at' => now()]);
        return true;
    }

    /** By itself once a day: the courier e-mails the tool has already read (no call to Google). */
    public static function fromStored(int $ent): int
    {
        $n = 0; $q = DB::table('mail_messages')->where('fk_id_ent', $ent)->whereNotNull('body_text')->where(function ($w) { foreach (array_keys(self::COURIERS) as $d) $w->orWhere('from_domain', $d)->orWhere('from_domain', 'like', '%.' . $d); });
        foreach ($q->orderBy('id')->get(['provider_id', 'from_domain', 'subject', 'body_text', 'received_at', 'to_addr']) as $m) $n += (int) self::keep($ent, (string) $m->provider_id, (string) $m->from_domain, (string) $m->subject, (string) $m->body_text, (string) $m->received_at, preg_match('/[\w.+-]+@[\w.-]+/', (string) $m->to_addr, $z) ? strtolower($z[0]) : null);
        return $n;
    }

    /** On the person's press: the whole mailbox from a day, some at a time (Google's per-minute limit); pressed again it goes on. */
    public static function pull(object $u, int $ent, string $from, int $max = 40): array
    {
        PartnerCapital::canEdit($u); if (! strtotime($from)) throw new \InvalidArgumentException('Choose the day to read from.'); $from = date('Y-m-d', strtotime($from)); $new = 0; $left = 0;
        $list = MailIntake::$adapter ? [null] : MailIntake::conns()->filter(fn ($b) => (int) ($b->fk_id_ent ?? 1) === $ent && ! empty(Connections::secrets($b)['refresh_token']))->all(); if (! $list) throw new \InvalidArgumentException('No mailbox is connected yet (Home › Mail › Connect email).');
        $q = '{' . implode(' ', array_map(fn ($d) => "from:$d", array_keys(self::COURIERS))) . '} {subject:confirmation subject:refund subject:receipt subject:invoice subject:prepay} after:' . date('Y/m/d', strtotime("$from -1 day"));
        foreach ($list as $b) {
            $ad = $b ? Connections::adapter($b) : MailIntake::$adapter; $have = array_flip(DB::table('pc_courier_mails')->where('fk_id_ent', $ent)->pluck('provider_id')->all());
            foreach ($ad->ids($q, 3000) as $id) { if (isset($have[$id])) continue; if ($max-- <= 0) { $left++; continue; }
                $m = $ad->message($id); $addr = preg_match('/<([^>]+)>/', (string) ($m['headers']['from'] ?? ''), $a) ? $a[1] : (string) ($m['headers']['from'] ?? '');
                if (self::keep($ent, $id, strtolower(substr(strrchr($addr, '@') ?: '@', 1)), (string) ($m['headers']['subject'] ?? ''), (string) $m['text'], (string) $m['date'], preg_match('/[\w.+-]+@[\w.-]+/', (string) ($m['headers']['to'] ?? ''), $z) ? strtolower($z[0]) : null)) $new++; else self::mark($ent, $id, 'SKIP', (string) $m['date']);      // looked at, not a money or order e-mail: not read again
                if ($b) usleep(350000); }
            if ($b) Connections::keepRenewed($b, $ad);
        }
        if (! $left) { $old = self::read($ent); self::mark($ent, 'read', 'READ', $old && $old->mail_at < $from ? $old->mail_at : $from); }
        return ['new' => $new, 'left' => $left, 'message' => $left ? "$new kept, $left more to read – going on…" : "$new new. The mailbox is read from $from to now."];
    }

    /** The courier's own export (Parcel2Go › invoices export, one row a label): one line per invoice with its real price and VAT. An invoice already loaded is left as it is. No buyer's name or address is kept. */
    public static function file(object $u, int $ent, string $path): array
    {
        PartnerCapital::canEdit($u); $fh = fopen($path, 'r'); $h = array_map(fn ($x) => strtolower(preg_replace('/[^A-Za-z]/', '', (string) $x)), fgetcsv($fh, 0, ',', '"', '') ?: []);
        foreach (['invoicenumber', 'date', 'netamount', 'servicename', 'deliverypostcode'] as $n) if (! in_array($n, $h, true)) throw new \InvalidArgumentException('This is not a Parcel2Go export – the column "' . $n . '" is not in it.');
        $inv = []; $rows = 0; $p = fn ($v) => (int) round((float) $v * 100);
        while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if (count($r) !== count($h)) { if (trim(implode('', $r)) === '') continue; throw new \InvalidArgumentException('Row ' . ($rows + 2) . ' has another number of columns – nothing was loaded.'); } $x = array_combine($h, $r); $rows++;
            $d = \DateTime::createFromFormat('!j/n/Y', trim($x['date'])) ?: throw new \InvalidArgumentException('Row ' . ($rows + 1) . ': the date "' . $x['date'] . '" cannot be read – nothing was loaded.');
            $top = stripos($x['servicename'], 'pre payment') !== false; $k = $x['invoicenumber'] . ($top ? ':T' : ''); $i = &$inv[$k]; $i ??= ['kind' => $top ? 'TOPUP' : 'ORDER', 'ref' => $x['invoicenumber'], 'at' => $d->format('Y-m-d'), 'net' => 0, 'vat' => 0, 'n' => 0, 'codes' => [], 'box' => strtolower(trim($x['email'] ?? '')) ?: null];
            if ($d->format('Y-m-d') < $i['at']) $i['at'] = $d->format('Y-m-d'); $i['net'] += $p($x['netamount']); $i['vat'] += $p($x['vatamount'] ?? 0);
            if (! $top && ($n = (int) ($x['parcels'] ?? 1))) { $i['n'] += $n; $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $x['deliverypostcode'])); for (; $n > 0; $n--) $i['codes'][] = $c ?: null; } unset($i);
        } fclose($fh); if (! $inv) throw new \InvalidArgumentException('There is no row in this file.');
        $new = 0; $net = 0; $vat = 0; $lab = 0; $have = array_flip(DB::table('pc_courier_mails')->where('fk_id_ent', $ent)->where('provider_id', 'like', 'file:%')->pluck('provider_id')->all());
        DB::transaction(function () use ($ent, $inv, $have, &$new, &$net, &$vat, &$lab) { foreach ($inv as $k => $i) { $net += $i['kind'] === 'ORDER' ? $i['net'] : 0; $vat += $i['kind'] === 'ORDER' ? $i['vat'] : 0; $lab += $i['n']; if (isset($have['file:' . $k])) continue; [$sp, $mon] = self::split($ent, $i['codes'], $i['at']); $new++;
            DB::table('pc_courier_mails')->insert(['fk_id_ent' => $ent, 'provider_id' => 'file:' . $k, 'courier' => 'Parcel2Go', 'kind' => $i['kind'], 'mail_at' => $i['at'], 'ref' => $i['ref'], 'parcels' => $i['n'], 'listed' => $i['n'], 'amount_p' => $i['net'], 'vat_p' => $i['vat'], 'box' => $i['box'],
                'split_json' => json_encode((object) $sp, JSON_UNESCAPED_UNICODE), 'months_json' => $mon ? json_encode($mon, JSON_UNESCAPED_UNICODE) : null, 'created_at' => now(), 'updated_at' => now()]); } });
        Audit::log('pc_courier_mails', 0, 'INSERT', ['file_rows' => $rows, 'invoices' => $new]); $m = fn ($v) => '£' . number_format($v / 100, 2);
        return ['new' => $new, 'rows' => $rows, 'labels' => $lab, 'net' => $net, 'vat' => $vat, 'message' => "$rows rows read: $lab labels, " . $m($net) . ' + VAT ' . $m($vat) . ". $new new line(s)" . (count($inv) - $new ? ', ' . (count($inv) - $new) . ' were here already.' : '.')];
    }

    /** One account for the ticked lines (every parcel of them). A line set by hand stays as set. */
    public static function setAccount(object $u, int $ent, array $ids, string $account): array
    {
        PartnerCapital::canEdit($u); $ids = array_map('intval', $ids); if (! $ids) throw new \InvalidArgumentException('Tick the lines first.'); $a = mb_substr(trim($account), 0, 80); if ($a === '') throw new \InvalidArgumentException('Choose the account.');
        $rows = DB::table('pc_courier_mails')->where('fk_id_ent', $ent)->whereIn('id', $ids)->get(['id', 'parcels']); foreach ($rows as $r) DB::table('pc_courier_mails')->where('id', $r->id)->update(['split_json' => json_encode([$a => (int) $r->parcels], JSON_UNESCAPED_UNICODE), 'months_json' => null, 'split_by' => 'HAND', 'updated_at' => now()]);
        Audit::log('pc_courier_mails', (int) ($ids[0] ?? 0), 'UPDATE', ['account' => $a, 'lines' => $rows->pluck('id')->all()]); return ['message' => count($rows) . ' line(s) set to ' . $a . '.'];
    }

    /** The price of a parcel for a courier's lines without a price of its own (source "worked out"), from a month on; the lines are worked out again. Real prices, hand-typed prices and closed months stay. */
    public static function setPrice(object $u, int $ent, array $d): array
    {
        PartnerCapital::canEdit($u); $c = mb_substr(trim((string) ($d['courier'] ?? '')), 0, 40); if ($c === '') throw new \InvalidArgumentException('Which courier?'); $p = (int) round((float) ($d['price'] ?? 0) * 100); if ($p <= 0) throw new \InvalidArgumentException('Type the price of one parcel.');
        $from = trim((string) ($d['from'] ?? '')); if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $from)) throw new \InvalidArgumentException('From which month?'); $a = mb_substr(trim((string) ($d['account'] ?? '')), 0, 80) ?: null;
        return DB::transaction(function () use ($u, $ent, $c, $p, $from, $a, $d) {
            DB::table('pc_courier_prices')->where(['fk_id_ent' => $ent, 'courier' => $c, 'from_month' => $from])->where(fn ($q) => $a ? $q->where('account', $a) : $q->whereNull('account'))->whereNull('out_at')->update(['out_at' => now(), 'updated_at' => now()]);
            $id = (int) DB::table('pc_courier_prices')->insertGetId(['fk_id_ent' => $ent, 'courier' => $c, 'account' => $a, 'from_month' => $from, 'price_p' => $p, 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255) ?: null, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
            Audit::log('pc_courier_prices', $id, 'INSERT', ['courier' => $c, 'account' => $a, 'from' => $from, 'price_p' => $p]); [$n, $was, $is] = self::reprice($u, $ent, $c); $m = fn ($v) => '£' . number_format($v / 100, 2);
            return ['id' => $id, 'lines' => $n, 'was' => $was, 'is' => $is, 'message' => $n ? "Saved. $n line(s) worked out again: " . $m($was) . ' → ' . $m($is) . '.' : 'Saved. No line had to change.'];
        });
    }

    private static function reprice(object $u, int $ent, string $courier): array
    {
        $ps = DB::table('pc_courier_prices')->where('fk_id_ent', $ent)->where('courier', $courier)->whereNull('out_at')->orderBy('from_month')->get(); $shut = PartnerPeriods::closed($ent); $n = 0; $was = 0; $is = 0;
        foreach (DB::table('pc_costs')->where('fk_id_ent', $ent)->where('courier', $courier)->where('source', 'CALC')->whereNotNull('units')->whereNull('out_at')->get() as $l) {
            if ($shut && $l->from_month <= $shut) continue; $fit = $ps->filter(fn ($p) => $p->from_month <= $l->from_month && (! $p->account || $p->account === $l->account)); $p = $fit->whereNotNull('account')->last() ?? $fit->last(); if (! $p) continue;
            $a = (int) $l->units * (int) $p->price_p; if ($a === (int) $l->amount_p) continue; self::line($u, $ent, $l, ['amount' => $a / 100, 'source' => 'CALC', 'note' => $l->units . ' x £' . number_format($p->price_p / 100, 2) . ' – the price set for ' . $courier . ($p->note ? ' (' . $p->note . ')' : '')]); $n++; $was += (int) $l->amount_p; $is += $a;
        }
        return [$n, $was, $is];
    }

    /** The ticked lines get one price of a parcel by hand. */
    public static function linePrice(object $u, int $ent, array $ids, $price): array
    {
        PartnerCapital::canEdit($u); $p = (int) round((float) $price * 100); if ($p <= 0) throw new \InvalidArgumentException('Type the price of one parcel.'); $ls = DB::table('pc_costs')->where('fk_id_ent', $ent)->whereIn('id', array_map('intval', $ids))->whereNotNull('units')->whereNull('out_at')->get(); if ($ls->isEmpty()) throw new \InvalidArgumentException('Tick the lines first.');
        DB::transaction(function () use ($ls, $u, $ent, $p) { foreach ($ls as $l) self::line($u, $ent, $l, ['amount' => (int) $l->units * $p / 100, 'source' => 'MANUAL', 'note' => $l->units . ' x £' . number_format($p / 100, 2) . ' – price typed by hand']); });
        return ['message' => $ls->count() . ' line(s) set to £' . number_format($p / 100, 2) . ' a parcel.'];
    }

    private static function line(object $u, int $ent, object $l, array $new): void
    {
        PartnerPay::saveCost($u, $ent, $new + ['venture_id' => $l->venture_id, 'person_id' => $l->person_id, 'account' => $l->account, 'type' => $l->type, 'item' => $l->item, 'from' => $l->from_month, 'to' => $l->to_month ?? 'open', 'units' => $l->units, 'courier' => $l->courier, 'paid_by' => $l->paid_by, 'customer' => $l->customer_p !== null ? $l->customer_p / 100 : null, 'state' => $l->state], (int) $l->id);
    }

    private static function mark(int $ent, string $pid, string $kind, string $at): void { DB::table('pc_courier_mails')->updateOrInsert(['fk_id_ent' => $ent, 'provider_id' => $pid], ['courier' => '–', 'kind' => $kind, 'mail_at' => $at, 'updated_at' => now()]); }
    private static function read(int $ent): ?object { return DB::table('pc_courier_mails')->where('fk_id_ent', $ent)->where('provider_id', 'read')->first(); }

    public static function show(object $u, int $ent): array
    {
        PartnerCapital::canEdit($u);
        $m = DB::table('pc_courier_mails')->where('fk_id_ent', $ent)->whereIn('kind', array_keys(self::KINDS))->orderByDesc('mail_at')->get()->map(fn ($r) => ['id' => (int) $r->id, 'at' => substr((string) $r->mail_at, 0, 10), 'month' => substr((string) $r->mail_at, 0, 7), 'courier' => $r->courier, 'kind' => $r->kind, 'ref' => $r->ref,
            'parcels' => (int) $r->parcels, 'listed' => (int) $r->listed, 'amount' => $r->amount_p !== null ? (int) $r->amount_p : null, 'vat' => $r->vat_p !== null ? (int) $r->vat_p : null, 'box' => $r->box, 'file' => str_starts_with($r->provider_id, 'file:'), 'months' => json_decode((string) $r->months_json, true) ?: null, 'split' => json_decode((string) $r->split_json, true) ?: (object) [], 'by' => $r->split_by])->values();
        $need = DB::table('pc_costs')->where('fk_id_ent', $ent)->whereNull('out_at')->whereNotNull('units')->orderBy('from_month')->get(['id', 'from_month', 'to_month', 'account', 'courier', 'item', 'units', 'amount_p', 'state', 'source', 'note', 'paid_by', 'customer_p']);
        $ord = $m->where('kind', 'ORDER'); $out = [];
        foreach ($need->groupBy(fn ($n) => $n->from_month . '|' . ($n->account ?: '(no account)')) as $k => $ns) { [$mo, $acc] = explode('|', $k, 2);
            $of = $ord->where('month', $mo); $seen = $ord->sum(fn ($r) => isset($r['months'][$acc]) ? (int) ($r['months'][$acc][$mo] ?? 0) : ($r['month'] === $mo ? (int) (((array) $r['split'])[$acc] ?? 0) : 0));      // by the month of the order when it is known
            $unk = $of->groupBy('box')->sum(fn ($g) => $g->sum(fn ($r) => (int) (((array) $r['split'])[$acc] ?? 0)) ? $g->sum(fn ($r) => max(0, $r['parcels'] - array_sum((array) $r['split']))) : 0);      // only in a courier account that posted for it that month
            $by = [];      // labels of one account can come from more than one courier: the reseller's mails (Parcel2Go) carry Evri parcels
            foreach ($ns->sortBy(fn ($n) => ($n->courier === 'Royal Mail' ? 2 : 0) + ($n->source === 'INVOICE' ? 0 : 1)) as $n) { $u2 = (int) $n->units; $rep = $n->source === 'REPORT'; $can = $n->courier !== 'Royal Mail' || $of->contains('courier', 'Royal Mail'); $can = $can && ! $rep; $f = $can ? min($u2, $seen) : 0; $seen -= $f; if ($rep) $f = $u2; $l = $can ? min($u2 - $f, $unk) : 0; $unk -= $l;
                $by[] = ['id' => (int) $n->id, 'month' => $mo, 'account' => $acc, 'courier' => $n->courier ?: '–', 'item' => $n->item, 'units' => $u2, 'found' => $f, 'likely' => $l, 'missing' => $u2 - $f - $l, 'amount' => (int) $n->amount_p, 'state' => $n->state, 'source' => $n->source, 'note' => $n->note, 'paid_by' => $n->paid_by, 'customer' => (int) $n->customer_p, 'net' => (int) $n->customer_p - (int) $n->amount_p]; }
            $out = array_merge($out, $by);
        }
        return ['mails' => $m, 'need' => $out, 'kinds' => self::KINDS, 'paid_by' => PartnerPay::PAID_BY, 'states' => PartnerPay::STATES, 'other' => self::OTHER, 'read_from' => ($rd = self::read($ent)) ? substr((string) $rd->mail_at, 0, 10) : null, 'read_at' => $rd ? substr((string) $rd->updated_at, 0, 16) : null, 'first' => $m->min('at'), 'last' => $m->max('at'),
            'accounts' => collect(DB::table('pc_account_months')->where('fk_id_ent', $ent)->distinct()->pluck('account'))->merge($need->pluck('account'))->merge($m->flatMap(fn ($r) => array_keys((array) $r['split'])))->filter()->unique()->sort()->values(),
            'prices' => DB::table('pc_courier_prices')->where('fk_id_ent', $ent)->whereNull('out_at')->orderBy('courier')->orderBy('from_month')->get(['id', 'courier', 'account', 'from_month', 'price_p', 'note']), 'closed' => PartnerPeriods::closed($ent), 'boxes' => $m->pluck('box')->filter()->unique()->sort()->values(), 'mailboxes' => MailIntake::conns()->map(fn ($b) => json_decode((string) $b->settings_json, true)['mailbox'] ?? null)->filter()->values()];
    }
}
