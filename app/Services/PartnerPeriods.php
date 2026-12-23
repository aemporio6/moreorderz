<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 23-12: older months go to the history with their balances carried forward. Closing a month keeps every partner's capital of that day in every venture;
 * after that no line, % or expense of a closed month can be added, changed or taken out until the Owner opens it again with a reason. Nothing is deleted.
 * The kept balances are compared with the figures of now every time, so a change behind the closing is seen at once.
 */
class PartnerPeriods
{
    public static function closed(int $ent): ?string { return DB::table('pc_closings')->where('fk_id_ent', $ent)->whereNull('opened_at')->max('to_month'); }

    /** Stops a change in a closed month. $when = a date or a month. */
    public static function guard(int $ent, ?string $when): void
    {
        if (($c = self::closed($ent)) && $when && substr($when, 0, 7) <= $c) throw new \InvalidArgumentException(substr($when, 0, 7) . " is closed (closed up to $c). Use a later month, or the Owner opens it again on the tab Months closed.");
    }

    private static function balances(int $ent, string $month): array
    {
        $c = PartnerCapital::compute($ent, 0, date('Y-m-t', strtotime($month . '-01')))['capital']; $o = [];
        foreach ($c as $v => $ps) foreach ($ps as $p => $x) if ($x) $o[] = ['venture_id' => (int) $v, 'party_id' => (int) $p, 'amount' => (int) $x];
        return $o;
    }

    public static function show(object $u, int $ent): array
    {
        PartnerCapital::canEdit($u); $vs = DB::table('pc_ventures')->where('fk_id_ent', $ent)->pluck('name', 'id'); $names = [];
        $rows = DB::table('pc_closings as c')->leftJoin('t_users as a', 'a.id', '=', 'c.created_by')->leftJoin('t_users as b', 'b.id', '=', 'c.opened_by')->where('c.fk_id_ent', $ent)->orderByDesc('c.id')->get(['c.*', 'a.display_name as by_name', 'b.display_name as open_name'])->map(function ($r) use ($ent, &$names) {
            $was = json_decode($r->balances_json, true) ?: []; $now = []; if (! $r->opened_at) foreach (self::balances($ent, $r->to_month) as $x) $now[$x['venture_id'] . '|' . $x['party_id']] = $x['amount']; $diff = 0;
            foreach ($was as &$x) { $k = $x['venture_id'] . '|' . $x['party_id']; $x['now'] = $r->opened_at ? null : ($now[$k] ?? 0); if (! $r->opened_at && $x['now'] !== $x['amount']) $diff++; unset($now[$k]); $names[$x['party_id']] = PartnerService::name($x['party_id']); } unset($x);
            return ['id' => (int) $r->id, 'to_month' => $r->to_month, 'at' => substr((string) $r->created_at, 0, 16), 'by' => $r->by_name, 'note' => $r->note, 'opened_at' => $r->opened_at ? substr((string) $r->opened_at, 0, 16) : null, 'opened_by' => $r->open_name, 'opened_why' => $r->opened_why, 'balances' => $was, 'same' => $r->opened_at ? null : (! $diff && ! array_filter($now))];
        });
        return ['closed' => self::closed($ent), 'rows' => $rows, 'ventures' => $vs, 'partners' => $names];
    }

    public static function preview(object $u, int $ent, string $month): array
    {
        PartnerCapital::canEdit($u); if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) throw new \InvalidArgumentException('Choose the month.'); if ($month >= date('Y-m')) throw new \InvalidArgumentException('Only a month that is over can be closed.');
        if (($c = self::closed($ent)) && $month <= $c) throw new \InvalidArgumentException("It is closed up to $c already.");
        $b = self::balances($ent, $month); if (! $b) throw new \InvalidArgumentException('There is no capital up to that month yet.'); $wait = count(array_filter(PartnerPay::plan($ent)['do'], fn ($x) => $x['month'] <= $month));
        return ['balances' => array_map(fn ($x) => $x + ['partner' => PartnerService::name($x['party_id']), 'venture' => DB::table('pc_ventures')->where('id', $x['venture_id'])->value('name')], $b), 'total' => array_sum(array_column($b, 'amount')), 'waiting' => $wait];
    }

    public static function close(object $u, int $ent, string $month, string $note = ''): array
    {
        $p = self::preview($u, $ent, $month); if ($p['waiting']) throw new \InvalidArgumentException($p['waiting'] . ' line(s) up to that month still wait to be booked (People & expenses › See and book). Book them, or set them to "Only shown", then close.');
        $id = (int) DB::table('pc_closings')->insertGetId(['fk_id_ent' => $ent, 'to_month' => $month, 'balances_json' => json_encode(self::balances($ent, $month)), 'note' => mb_substr($note, 0, 255) ?: null, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('pc_closings', $id, 'INSERT', ['to_month' => $month, 'total' => $p['total']]); return ['id' => $id, 'message' => "Closed up to $month. The balances are carried forward."];
    }

    /** Only the newest closing, only the Owner, always with a reason. */
    public static function open(object $u, int $ent, int $id, string $why): array
    {
        PartnerCapital::canEdit($u); if (! SecretLock::realOwner($u)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner opens a closed month.'); if (trim($why) === '') throw new \InvalidArgumentException('Why is it opened again?');
        $r = DB::table('pc_closings')->where('fk_id_ent', $ent)->whereNull('opened_at')->orderByDesc('to_month')->first(); if (! $r || (int) $r->id !== $id) throw new \InvalidArgumentException('Open the newest closing first.');
        DB::table('pc_closings')->where('id', $id)->update(['opened_at' => now(), 'opened_by' => $u->id, 'opened_why' => mb_substr($why, 0, 255), 'updated_at' => now()]); Audit::log('pc_closings', $id, 'UPDATE', ['opened' => $why]);
        return ['message' => $r->to_month . ' is open again.'];
    }
}
