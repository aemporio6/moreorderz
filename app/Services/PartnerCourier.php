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

    /** Whose parcels: postcode → our order of about that day → its marketplace. */
    private static function split(int $ent, array $codes, string $day): array
    {
        $o = []; if (! array_filter($codes)) return $codes ? [self::OTHER => count($codes)] : [];
        $s = DB::table('t_sales as s')->leftJoin('t_branches as b', 'b.id', '=', 's.fk_id_branch')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('s.fk_id_ent', $ent)
            ->whereBetween('s.d_order', [date('Y-m-d', strtotime("$day -21 day")), date('Y-m-d', strtotime("$day +1 day"))])->whereIn(DB::raw("UPPER(REPLACE(s.ship_to_postcode,' ',''))"), array_values(array_unique(array_filter($codes))))
            ->selectRaw("UPPER(REPLACE(s.ship_to_postcode,' ','')) p, m.marketplace_short m, m.marketplace_descr d")->get()->keyBy('p');
        $mine = DB::table('pc_account_months')->where('fk_id_ent', $ent)->distinct()->pluck('account')->all();      // the account's own name on Partner capital, when it is the same marketplace
        $name = function ($r) use ($mine) { if (! $r) return null; foreach ($mine as $a) if (stripos($r->m . ' ' . $r->d, $a) !== false) return $a; return $r->m ?: $r->d; };
        foreach ($codes as $c) { $k = $name($c ? $s[$c] ?? null : null) ?: self::OTHER; $o[$k] = ($o[$k] ?? 0) + 1; }
        return $o;
    }

    public static function keep(int $ent, string $pid, string $domain, string $subject, string $text, string $at): bool
    {
        if (! ($x = self::parse($domain, $subject, $text)) || DB::table('pc_courier_mails')->where('fk_id_ent', $ent)->where('provider_id', $pid)->exists()) return false;
        DB::table('pc_courier_mails')->insert(['fk_id_ent' => $ent, 'provider_id' => $pid, 'courier' => $x['courier'], 'kind' => $x['kind'], 'mail_at' => $at, 'ref' => $x['ref'], 'parcels' => $x['parcels'], 'listed' => $x['listed'], 'amount_p' => $x['amount_p'],
            'split_json' => json_encode(self::split($ent, $x['codes'], substr($at, 0, 10)), JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
        return true;
    }

    /** By itself once a day: the courier e-mails the tool has already read (no call to Google). */
    public static function fromStored(int $ent): int
    {
        $n = 0; $q = DB::table('mail_messages')->where('fk_id_ent', $ent)->whereNotNull('body_text')->where(function ($w) { foreach (array_keys(self::COURIERS) as $d) $w->orWhere('from_domain', $d)->orWhere('from_domain', 'like', '%.' . $d); });
        foreach ($q->orderBy('id')->get(['provider_id', 'from_domain', 'subject', 'body_text', 'received_at']) as $m) $n += (int) self::keep($ent, (string) $m->provider_id, (string) $m->from_domain, (string) $m->subject, (string) $m->body_text, (string) $m->received_at);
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
                if (self::keep($ent, $id, strtolower(substr(strrchr($addr, '@') ?: '@', 1)), (string) ($m['headers']['subject'] ?? ''), (string) $m['text'], (string) $m['date'])) $new++; else self::mark($ent, $id, 'SKIP', (string) $m['date']);      // looked at, not a money or order e-mail: not read again
                if ($b) usleep(350000); }
            if ($b) Connections::keepRenewed($b, $ad);
        }
        if (! $left) { $old = self::read($ent); self::mark($ent, 'read', 'READ', $old && $old->mail_at < $from ? $old->mail_at : $from); }
        return ['new' => $new, 'left' => $left, 'message' => $left ? "$new kept, $left more to read – going on…" : "$new new. The mailbox is read from $from to now."];
    }

    /** One account for the ticked lines (every parcel of them). A line set by hand stays as set. */
    public static function setAccount(object $u, int $ent, array $ids, string $account): array
    {
        PartnerCapital::canEdit($u); $ids = array_map('intval', $ids); if (! $ids) throw new \InvalidArgumentException('Tick the lines first.'); $a = mb_substr(trim($account), 0, 80); if ($a === '') throw new \InvalidArgumentException('Choose the account.');
        $rows = DB::table('pc_courier_mails')->where('fk_id_ent', $ent)->whereIn('id', $ids)->get(['id', 'parcels']); foreach ($rows as $r) DB::table('pc_courier_mails')->where('id', $r->id)->update(['split_json' => json_encode([$a => (int) $r->parcels], JSON_UNESCAPED_UNICODE), 'split_by' => 'HAND', 'updated_at' => now()]);
        Audit::log('pc_courier_mails', (int) ($ids[0] ?? 0), 'UPDATE', ['account' => $a, 'lines' => $rows->pluck('id')->all()]); return ['message' => count($rows) . ' line(s) set to ' . $a . '.'];
    }

    private static function mark(int $ent, string $pid, string $kind, string $at): void { DB::table('pc_courier_mails')->updateOrInsert(['fk_id_ent' => $ent, 'provider_id' => $pid], ['courier' => '–', 'kind' => $kind, 'mail_at' => $at, 'updated_at' => now()]); }
    private static function read(int $ent): ?object { return DB::table('pc_courier_mails')->where('fk_id_ent', $ent)->where('provider_id', 'read')->first(); }

    public static function show(object $u, int $ent): array
    {
        PartnerCapital::canEdit($u);
        $m = DB::table('pc_courier_mails')->where('fk_id_ent', $ent)->whereIn('kind', array_keys(self::KINDS))->orderByDesc('mail_at')->get()->map(fn ($r) => ['id' => (int) $r->id, 'at' => substr((string) $r->mail_at, 0, 10), 'month' => substr((string) $r->mail_at, 0, 7), 'courier' => $r->courier, 'kind' => $r->kind, 'ref' => $r->ref,
            'parcels' => (int) $r->parcels, 'listed' => (int) $r->listed, 'amount' => $r->amount_p !== null ? (int) $r->amount_p : null, 'split' => json_decode((string) $r->split_json, true) ?: (object) [], 'by' => $r->split_by])->values();
        $need = DB::table('pc_costs')->where('fk_id_ent', $ent)->whereNull('out_at')->whereNotNull('units')->orderBy('from_month')->get(['id', 'from_month', 'to_month', 'account', 'courier', 'item', 'units', 'amount_p', 'state', 'source', 'note', 'paid_by', 'customer_p']);
        $ord = $m->where('kind', 'ORDER'); $out = [];
        foreach ($need->groupBy(fn ($n) => $n->from_month . '|' . ($n->account ?: '(no account)')) as $k => $ns) { [$mo, $acc] = explode('|', $k, 2);
            $of = $ord->where('month', $mo); $seen = $of->sum(fn ($r) => (int) (((array) $r['split'])[$acc] ?? 0)); $unk = $seen ? $of->sum(fn ($r) => max(0, $r['parcels'] - array_sum((array) $r['split']))) : 0;
            $by = [];      // labels of one account can come from more than one courier: the reseller's mails (Parcel2Go) carry Evri parcels
            foreach ($ns->sortBy(fn ($n) => $n->courier === 'Royal Mail' ? 1 : 0) as $n) { $u2 = (int) $n->units; $rep = $n->source === 'REPORT'; $can = $n->courier !== 'Royal Mail' || $of->contains('courier', 'Royal Mail'); $can = $can && ! $rep; $f = $can ? min($u2, $seen) : 0; $seen -= $f; if ($rep) $f = $u2; $l = $can ? min($u2 - $f, $unk) : 0; $unk -= $l;
                $by[] = ['id' => (int) $n->id, 'month' => $mo, 'account' => $acc, 'courier' => $n->courier ?: '–', 'item' => $n->item, 'units' => $u2, 'found' => $f, 'likely' => $l, 'missing' => $u2 - $f - $l, 'amount' => (int) $n->amount_p, 'state' => $n->state, 'source' => $n->source, 'note' => $n->note, 'paid_by' => $n->paid_by, 'customer' => (int) $n->customer_p, 'net' => (int) $n->customer_p - (int) $n->amount_p]; }
            $out = array_merge($out, $by);
        }
        return ['mails' => $m, 'need' => $out, 'kinds' => self::KINDS, 'paid_by' => PartnerPay::PAID_BY, 'other' => self::OTHER, 'read_from' => ($rd = self::read($ent)) ? substr((string) $rd->mail_at, 0, 10) : null, 'read_at' => $rd ? substr((string) $rd->updated_at, 0, 16) : null, 'first' => $m->min('at'), 'last' => $m->max('at'),
            'accounts' => collect(DB::table('pc_account_months')->where('fk_id_ent', $ent)->distinct()->pluck('account'))->merge($need->pluck('account'))->merge($m->flatMap(fn ($r) => array_keys((array) $r['split'])))->filter()->unique()->sort()->values(),
            'mailboxes' => MailIntake::conns()->map(fn ($b) => json_decode((string) $b->settings_json, true)['mailbox'] ?? null)->filter()->values()];
    }
}
