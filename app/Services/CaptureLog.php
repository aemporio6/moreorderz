<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 2.4 (owner 04-12-2026): the capture agent's limits and its log.
 * - A capture only ATTACHES (evidence, document, note) – it never changes a record by itself (CaptureController allows attach / vault / keep only).
 * - What it brings that is about MONEY (an amount on a PO, a supplier payment, an expense, an order…) becomes a line in the Today of the people
 *   who book money: "Captured: payment proof 1,250 USD on PO-1042 – book it" – one press opens the record; "Booked" / "Not needed" closes the line.
 * - Every capture is logged: who, when, from where (the tool, phone share, the linked phone, the Chrome extension – with the device's name), what
 *   it was and where it went – one screen, Home › Capture log.
 */
class CaptureLog
{
    public const FROM = ['CAPTURE' => 'Capture screen', 'PHONE' => 'Linked phone', 'PHONE_LIST' => 'WhatsApp papers (phone list)', 'CHROME' => 'Chrome extension', 'SHARE' => 'Phone share', 'SCREENSHOT' => 'Screenshot', 'UPLOAD' => 'Import anything', 'PASTE' => 'Pasted', 'DRIVE' => 'Drive link', 'LINK' => 'Link'];
    /** Records whose captured amount is about money someone has to book. */
    private const MONEY = ['t_src_po', 't_src_payments', 'fin_expenses', 't_sales', 't_src_shipments', 't_src_cycles', 't_src_suppliers', 't_sale_order_reminders'];
    public const BOOKERS = ['OWNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT'];

    private static function sees(object $u): bool { return in_array((string) ($u->role_code ?? ''), ['OWNER', 'MANAGER'], true); }

    public static function list(object $u, int $ent, array $f = []): array
    {
        $q = DB::table('mo_intake as i')->leftJoin('t_users as u', 'u.id', '=', 'i.user_id')->leftJoin('sys_devices as d', 'd.id', '=', 'i.device_id')->where('i.fk_id_ent', $ent)->orderByDesc('i.id');
        if (! self::sees($u)) $q->where('i.user_id', $u->id); elseif (! empty($f['person'])) $q->where('i.user_id', (int) $f['person']);
        if (! empty($f['from'])) $q->where('i.source', strtoupper((string) $f['from']));
        if (! empty($f['day'])) $q->whereDate('i.created_at', (string) $f['day']);
        if (! empty($f['status'])) $q->where('i.status', strtoupper((string) $f['status']));
        $rows = (clone $q)->limit(300)->get(['i.id', 'i.created_at', 'i.name', 'i.kind', 'i.source', 'i.status', 'i.facts_json', 'i.done_json', 'i.fk_id_document', 'u.display_name as person', 'i.user_id', 'd.name as device']);
        $out = $rows->map(function ($r) {
            $facts = json_decode((string) $r->facts_json, true) ?: []; $done = json_decode((string) $r->done_json, true) ?: [];
            $ent = (string) ($done['entity'] ?? ''); $eid = (int) ($done['entity_id'] ?? 0);
            $where = match ($done['action'] ?? null) { 'attach', 'vault' => $ent ? (RecordService::refText($ent, $eid) ?? "$ent #$eid") : '', 'keep' => 'Documents', 'open' => 'handed to ' . ($done['screen'] ?? 'its screen'), 'skip' => 'set aside', default => '' };
            return ['id' => (int) $r->id, 'at' => (string) $r->created_at, 'person' => (string) $r->person, 'from' => self::FROM[$r->source] ?? ucfirst(strtolower((string) $r->source)), 'device' => $r->device,
                'name' => (string) $r->name, 'kind' => (string) ($r->kind ?? ''), 'amount' => $facts['amount'] ?? null, 'currency' => $facts['currency'] ?? '', 'status' => (string) $r->status,
                'where' => $where, 'link' => $ent && $eid && in_array($done['action'] ?? '', ['attach', 'vault'], true) ? "#/rec/$ent/$eid" : null, 'money' => $done['money']['state'] ?? null];
        })->all();
        $people = self::sees($u) ? DB::table('mo_intake as i')->join('t_users as u', 'u.id', '=', 'i.user_id')->where('i.fk_id_ent', $ent)->groupBy('u.id', 'u.display_name')->orderBy('u.display_name')->get(['u.id', 'u.display_name as name']) : collect();
        $from = DB::table('mo_intake')->where('fk_id_ent', $ent)->when(! self::sees($u), fn ($x) => $x->where('user_id', $u->id))->groupBy('source')->selectRaw('source, COUNT(*) n')->pluck('n', 'source');
        return ['rows' => $out, 'all' => self::sees($u), 'people' => $people, 'from' => collect($from)->map(fn ($n, $s) => ['code' => $s, 'label' => self::FROM[$s] ?? $s, 'n' => (int) $n])->values(),
            'rules' => 'A capture only attaches (evidence, document, note) – it never changes a record by itself. Money it brings is booked by a person: it waits on the Today of the people who book money.'];
    }

    /** Today: captured amounts on money records, until somebody says Booked / Not needed. */
    public static function todayLines(object $u, int $ent): array
    {
        if (! in_array((string) ($u->role_code ?? ''), self::BOOKERS, true)) return [];
        $forms = array_filter(array_map(fn ($t) => RecordService::formOfTable($t), self::MONEY)); $out = [];
        $rows = DB::table('mo_intake as i')->leftJoin('t_users as u', 'u.id', '=', 'i.user_id')->where('i.fk_id_ent', $ent)->where('i.status', 'DONE')->where('i.updated_at', '>=', now()->subDays(30))
            ->whereNotNull('i.facts_json')->where('i.facts_json', 'like', '%"amount"%')->orderByDesc('i.id')->limit(200)->get(['i.id', 'i.facts_json', 'i.done_json', 'i.source', 'i.updated_at', 'u.display_name as person']);
        foreach ($rows as $r) {
            $f = json_decode((string) $r->facts_json, true) ?: []; $d = json_decode((string) $r->done_json, true) ?: [];
            if (empty($f['amount']) || ! in_array($d['action'] ?? '', ['attach', 'vault'], true) || ! in_array($d['entity'] ?? '', $forms, true) || ! empty($d['money'])) continue;
            $where = RecordService::refText((string) $d['entity'], (int) $d['entity_id']) ?? '';
            $out[] = Today::line('capture_money', 'check', 'Captured: ' . ($f['kind'] ?? 'amount') . ' ' . number_format((float) $f['amount'], 2) . ' ' . ($f['currency'] ?? '') . ' on ' . $where,
                'Brought in by ' . ($r->person ?: 'someone') . ' (' . (self::FROM[$r->source] ?? strtolower((string) $r->source)) . ', ' . substr((string) $r->updated_at, 0, 16) . '). The capture only attached it – book the money on the record if it is not booked yet.',
                '#/rec/' . $d['entity'] . '/' . $d['entity_id'], 'Open', null, 40, ['capture' => (int) $r->id, 'more' => '#/captures']);
            if (count($out) >= 15) break;
        }
        return $out;
    }

    /** "Booked" / "Not needed" on a captured amount – the line leaves Today, the answer stays in the log. */
    public static function money(object $u, int $ent, int $id, string $state): array
    {
        if (! in_array((string) ($u->role_code ?? ''), self::BOOKERS, true)) throw new \InvalidArgumentException('Only the people who book money answer this.');
        $r = DB::table('mo_intake')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.');
        $state = $state === 'not_needed' ? 'not_needed' : 'booked';
        $d = json_decode((string) $r->done_json, true) ?: []; $d['money'] = ['state' => $state, 'by' => $u->id, 'at' => now()->toDateTimeString()];
        DB::table('mo_intake')->where('id', $id)->update(['done_json' => json_encode($d)]);
        Audit::log('mo_intake', $id, 'UPDATE', ['money' => [null, $state]], 'Captured amount', $ent);
        return ['message' => $state === 'booked' ? 'Marked as booked.' : 'Marked as not needed.'];
    }
}
