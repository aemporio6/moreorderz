<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 1.6 (owner 04-12-2026): Undo – an action that can be taken back safely gets "Undo" right after it,
 * for MINUTES minutes, by the same person only. One place for every kind (sys_undo), one button, one list ("My last actions").
 * Kinds: a record saved through a form (a change → the old values back; a new record → switched off), a file put on a record
 * (Import anything / File a document → back to "to place"), units moved between places (moved back, the same lots).
 * What cannot be taken back says so BEFORE it is done (Undo::never → the form shows it under Save).
 * Bigger jobs (imports, bulk changes, merges, label batches…) keep their own batch undo on their own screens.
 */
class Undo
{
    public const MINUTES = 30;

    /** Tables whose records are the books or the stock ledger itself, or that lock other records – taken back only by their own reversing step. */
    private const NEVER = ['gl_journals', 'gl_journal_lines', 'fin_lots', 'fin_lot_balances', 't_stock_movements', 'fin_periods', 'tax_periods', 'fin_fx_rates', 't_users', 'mo_settlements', 'fin_partner_users'];
    /** A status that started work elsewhere (booked, paid, sent…) – a change TO one of these is not taken back by Undo. */
    private const DONE_STATES = ['POSTED', 'BOOKED', 'LOCKED', 'APPROVED', 'PAID', 'CLOSED', 'RECEIVED', 'SHIPPED', 'DISPATCHED', 'SETTLED', 'CONFIRMED', 'COMPLETED', 'DONE', 'INVOICED', 'CANCELLED', 'VOID'];

    /** Why saving a record of this table cannot be undone (null = it can). Shown under the form's Save before it is pressed. */
    public static function never(string $table, bool $new): ?string
    {
        if (in_array($table, self::NEVER, true) || str_starts_with($table, 'sys_')) return 'Saving this cannot be undone with one press – it is part of the books, the stock ledger or the set-up. Check it before you save; a mistake is put right by its own reversing step.';
        if ($new && ! Registry::hasColumn($table, 'f_active')) return 'A new record of this kind cannot be undone with one press – if it is a mistake, open it and delete it.';
        return null;
    }

    // ---------------- offering an undo (right after the action) ----------------

    public static function offer(string $kind, string $label, array $payload, ?object $u = null): ?array
    {
        $uid = (int) ($u->id ?? Context::userId() ?? 0); if (! $uid) return null;
        $id = (int) DB::table('sys_undo')->insertGetId(['fk_id_ent' => (int) (Context::ent() ?: 0), 'user_id' => $uid, 'kind' => $kind, 'label' => mb_substr($label, 0, 255), 'payload_json' => json_encode($payload),
            'created_at' => now(), 'expires_at' => now()->addMinutes(self::MINUTES)]);
        if (random_int(1, 50) === 1) DB::table('sys_undo')->where('created_at', '<', now()->subDays(30))->delete();      // a month of history is enough
        return ['id' => $id, 'label' => $label, 'minutes' => self::MINUTES];
    }

    /** After a form save (RecordService::save): the audit line of that save becomes the undo, when it can be taken back. */
    public static function offerRecord(string $formKey, string $table, int $id, int $auditId, bool $created): ?array
    {
        if ($auditId <= 0 || self::never($table, $created)) return null;
        $a = DB::table('sys_audit_log')->where('id', $auditId)->first(); if (! $a) return null;
        if (! $created && self::doneState(json_decode((string) $a->changes_json, true) ?: [])) return null;
        $what = RecordService::refText($table, $id);
        return self::offer('record', ($created ? 'New: ' : 'Change of ') . $what, ['form' => $formKey, 'table' => $table, 'id' => $id, 'audit' => $auditId, 'created' => $created]);
    }

    private static function doneState(array $changes): ?string
    {
        foreach ($changes as $k => $v) if (is_array($v) && preg_match('/status|state/i', (string) $k) && in_array(strtoupper((string) ($v[1] ?? '')), self::DONE_STATES, true)) return (string) $v[1];
        return null;
    }

    // ---------------- the list and the press ----------------

    /** "My last actions": what this person did lately – Undo while it can still be taken back. */
    public static function mine(object $u): array
    {
        $rows = DB::table('sys_undo')->where('user_id', $u->id)->where('created_at', '>=', now()->subDays(2))->orderByDesc('id')->limit(60)->get();
        return ['minutes' => self::MINUTES, 'rows' => $rows->map(fn ($r) => ['id' => (int) $r->id, 'kind' => $r->kind, 'label' => $r->label, 'at' => (string) $r->created_at,
            'state' => $r->undone_at ? 'undone' : ($r->expires_at < now() ? 'expired' : 'open'), 'undone_at' => $r->undone_at, 'result' => $r->result, 'until' => (string) $r->expires_at])->all()];
    }

    public static function run(object $u, int $id): array
    {
        return DB::transaction(function () use ($u, $id) {
            $r = DB::table('sys_undo')->where('id', $id)->lockForUpdate()->first();
            if (! $r || (int) $r->user_id !== (int) $u->id) throw new \InvalidArgumentException('Only the person who did it can undo it.');
            if ($r->undone_at) throw new \InvalidArgumentException('This was already undone.');
            if ($r->expires_at < now()) throw new \InvalidArgumentException('Too late to undo (' . self::MINUTES . ' minutes have passed) – change it by hand on the record.');
            $p = json_decode((string) $r->payload_json, true) ?: [];
            $msg = match ($r->kind) { 'record' => self::record($p, $u), 'attach' => self::attach($p), 'stock_move' => self::stockMove($p), 'paper' => PaperSave::undo($p, $u), default => throw new \InvalidArgumentException('This cannot be undone.') };
            DB::table('sys_undo')->where('id', $id)->update(['undone_at' => now(), 'result' => mb_substr($msg, 0, 255)]);
            return ['message' => $msg, 'label' => $r->label];
        });
    }

    // ---------------- the kinds ----------------

    private static function record(array $p, object $u): string
    {
        $table = (string) $p['table']; $id = (int) $p['id']; $pk = Registry::pk($table);
        $a = DB::table('sys_audit_log')->where('id', (int) $p['audit'])->first() ?? throw new \InvalidArgumentException('The change is not found any more.');
        $row = (array) (DB::table($table)->where($pk, $id)->first() ?? throw new \InvalidArgumentException('The record is not there any more.'));
        // was something booked or moved from it after the save? then the record started work elsewhere – it is not taken back silently
        $since = (string) $a->created_at;
        if (DB::table('gl_journals')->where('source_id', $id)->where('created_at', '>=', $since)->exists() || DB::table('t_stock_movements')->where('source_id', $id)->where('created_at', '>=', $since)->exists())
            throw new \InvalidArgumentException('It cannot be undone any more – the books or the stock ledger already used it. Put it right on the record (its reversing step).');
        $later = DB::table('sys_audit_log')->where('table_name', $table)->where('record_id', $id)->where('id', '>', $a->id)->whereIn('action', ['UPDATE', 'DELETE'])->first();
        if ($later) throw new \InvalidArgumentException('It was changed again after that' . ((int) $later->user_id !== (int) $u->id ? ' by somebody else' : '') . ' – open the record and change it by hand.');
        $ch = json_decode((string) $a->changes_json, true) ?: [];
        $what = RecordService::refText($table, $id);
        if (! empty($p['created'])) {
            if (! Registry::hasColumn($table, 'f_active')) throw new \InvalidArgumentException('A new record of this kind cannot be undone – open it and delete it.');
            DB::table($table)->where($pk, $id)->update(['f_active' => 0] + (Registry::hasColumn($table, 'updated_at') ? ['updated_at' => now()] : []));
            Audit::log($table, $id, 'UPDATE', ['f_active' => [1, 0]], 'Undo of a new record', (int) $a->fk_id_ent);
            self::after($table, $id);
            return "Undone – $what is switched off (it no longer shows in the lists or dropdowns; Switched off view shows it).";
        }
        $back = []; $moved = [];
        foreach ($ch as $col => $v) {
            if (! is_array($v) || ! array_key_exists($col, $row) || $v === '***') continue;
            if ((string) ($row[$col] ?? '') !== (string) ($v[1] ?? '')) $moved[] = $col;
            $back[$col] = $v[0];
        }
        if ($moved) throw new \InvalidArgumentException('It was changed again after that (' . implode(', ', $moved) . ') – open the record and change it by hand.');
        if (! $back) throw new \InvalidArgumentException('Nothing to take back.');
        DB::table($table)->where($pk, $id)->update($back + (Registry::hasColumn($table, 'updated_at') ? ['updated_at' => now()] : []));
        $log = []; foreach ($back as $c => $old) $log[$c] = [$ch[$c][1] ?? null, $old];
        Audit::log($table, $id, 'UPDATE', $log, 'Undo of the change of ' . substr((string) $a->created_at, 11, 5), (int) $a->fk_id_ent);
        self::after($table, $id);
        return "Undone – the values of before are back (" . count($back) . ' box' . (count($back) === 1 ? '' : 'es') . ').';
    }

    /** The same follow-ups a save makes, for the tables whose totals depend on their lines. */
    private static function after(string $table, int $id): void
    {
        try {
            if (($form = RecordService::formOfTable($table))) SearchIndex::put($form, $table, $id, Context::ent());
            if ($table === 't_src_po_lines') PoLines::sync($id);
        } catch (\Throwable $e) { report($e); }
    }

    private static function attach(array $p): string
    {
        $n = DB::table('sys_document_links')->where(['fk_id_document' => (int) $p['doc'], 'entity' => (string) $p['entity'], 'entity_id' => (int) $p['entity_id']])->delete();
        if (! empty($p['intake'])) DB::table('mo_intake')->where('id', (int) $p['intake'])->update(['status' => 'NEW', 'updated_at' => now()]);
        Audit::log('sys_documents', (int) $p['doc'], 'UPDATE', ['linked' => [$p['entity'] . ' #' . $p['entity_id'], null]], 'Undo of putting it on a record');
        return $n ? 'Undone – the file is taken off the record and waits again under "To place".' : 'It was already taken off – the file waits under "To place".';
    }

    private static function stockMove(array $p): string
    {
        $ent = (int) $p['ent']; $n = 0;
        foreach ((array) $p['rows'] as $row) {
            try { StockService::transfer($ent, (int) $p['product'], (int) $row['qty'], (int) $p['to'], (int) $p['from'], 'Undo of a move', ['source_type' => 'INVENTORY', 'lot' => (int) $row['lot']]); $n += (int) $row['qty']; }
            catch (\InvalidArgumentException $e) { throw new \InvalidArgumentException('It cannot be undone – those units are not all in the new place any more (' . $e->getMessage() . ')'); }
        }
        return "Undone – $n unit" . ($n === 1 ? '' : 's') . ' moved back (the ledger has the lines both ways).';
    }
}
