<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 04-12 17:43 (8.2b): on the Person or company form some boxes could not be typed in – e-mail, mobile, address, ID papers, bank, job,
 * companies, shops, 2FA, IP – because they live in the person's own tables (one e-mail row, one address row…) and the form could not write there,
 * so it showed them read-only. Now the form shows the person's MAIN row of each (the first one still active) and saving writes it back
 * THROUGH THAT TABLE'S OWN FORM (RecordService::save) – so every rule of it still runs (look-alike check, vault for secrets, the supplier-bank
 * hold, the history). A box left empty changes nothing; companies and shops are kept as a list (added / switched off, never deleted).
 * More rows of the same kind (a second e-mail, a second address) stay on the person's page, where they always were.
 */
class PersonChildren
{
    /** one main row per table: field name of the person form → column of that table */
    public const ONE = [
        't_account_emails' => ['email' => 'email'],
        't_account_mobiles' => ['phone' => 'mobile_no'],
        't_account_addresses' => ['country' => 'fk_id_country', 'address1' => 'line1', 'address2' => 'line2', 'city' => 'line3', 'postcode' => 'post_code'],
        't_account_photo_ids' => ['id_type' => 'fk_photo_id', 'id_number' => 'long_digit_number', 'id_expiry' => 'photo_expiry_date', 'id_doc' => 'doc_url'],
        't_account_banks' => ['bank_name' => 'fk_bank_id', 'bank_account' => 'account_no'],
        't_account_job_history' => ['start_date' => 'd_job_start_date', 'salary' => 'salary', 'salary_currency' => 'fk_id_currency', 'commission_pct' => 'share_percentage'],
        't_account_2fa' => ['two_fa' => 'method'],
        't_account_ipburgers' => ['ip' => 'fk_ipburger_id'],
    ];
    /** a list: field name → [table, column] */
    public const MANY = ['companies' => ['t_account_company_houses', 'fk_company_house_id'], 'shops' => ['t_account_branches', 'fk_id_branch']];

    public static function keys(): array { $k = array_keys(self::MANY); foreach (self::ONE as $m) $k = array_merge($k, array_keys($m)); return $k; }
    public static function handles(string $field): bool { return in_array($field, self::keys(), true); }

    private static function mainRow(string $t, int $person): ?object
    {
        $q = DB::table($t)->where('fk_id_account', $person); if (Registry::hasColumn($t, 'f_active')) $q->orderByDesc('f_active');
        if ($t === 't_account_job_history') $q->whereNull('d_end_date');
        return $q->orderBy(Registry::pk($t))->first();
    }

    /** The values the form shows (by field name). Secrets stay masked as their own form would show them. */
    public static function values(int $person): array
    {
        $out = [];
        $me = \Illuminate\Support\Facades\Auth::user();
        foreach (self::ONE as $t => $map) { if (! DB::getSchemaBuilder()->hasTable($t) || Hide::blocksTable($me, $t)) continue; $r = self::mainRow($t, $person); if (! $r) continue;      // Phase 9.1: a closed table gives nothing to the person form
            $r = Vault::maskRow($t, (array) $r); foreach ($map as $f => $c) if (array_key_exists($c, $r)) $out[$f] = $r[$c]; }
        foreach (self::MANY as $f => [$t, $c]) { if (! DB::getSchemaBuilder()->hasTable($t)) continue;
            $q = DB::table($t)->where('fk_id_account', $person); if (Registry::hasColumn($t, 'f_active')) $q->where('f_active', 1); if ($t === 't_account_branches') $q->where(fn ($w) => $w->whereNull('d_to')->orWhere('d_to', '>=', date('Y-m-d')));
            $out[$f] = $q->pluck($c)->map(fn ($x) => (string) $x)->unique()->values()->all(); }
        return $out;
    }

    /** What the person form sent for these boxes (only what was sent). */
    public static function given(array $input): array
    {
        $out = []; foreach (self::keys() as $k) { if (array_key_exists($k, $input)) $out[$k] = $input[$k]; elseif (array_key_exists($k . '[]', $input)) $out[$k] = $input[$k . '[]']; }
        return $out;
    }

    /** Write them: each main row through its own form; lists added / switched off. Returns what changed (for the note). */
    public static function sync(int $person, array $given): array
    {
        $done = [];
        foreach (self::ONE as $t => $map) {
            $vals = array_intersect_key($given, $map); if (! $vals || ! DB::getSchemaBuilder()->hasTable($t) || Hide::blocksTable(\Illuminate\Support\Facades\Auth::user(), $t)) continue;
            $form = RecordService::formOfTable($t); $row = self::mainRow($t, $person); $old = $row ? Vault::maskRow($t, (array) $row) : [];
            $byCol = []; foreach ($vals as $f => $v) { $v = is_array($v) ? implode(',', $v) : $v; $c = $map[$f];
                if ($v === null || $v === '' || Vault::isMasked((string) $v)) continue;      // an empty or masked box changes nothing
                if ($row && (string) ($old[$c] ?? '') === (string) $v) continue; $byCol[$c] = $v; }
            if (! $byCol) continue;
            if ($form) {
                $fields = collect(Registry::fields($form))->filter(fn ($x) => $x['column_name'])->pluck('field_name', 'column_name');
                $in = []; foreach ($byCol as $c => $v) $in[$fields[$c] ?? $c] = $v;
                if (! $row) $in[$fields['fk_id_account'] ?? 'fk_id_account'] = $person;
                try { RecordService::save($form, $in, $row ? (int) $row->{Registry::pk($t)} : null, ['no_undo' => true, 'quick' => true, 'no_lookalike' => true]); }
                catch (\Illuminate\Validation\ValidationException $e) {      // its own form also asks for boxes this form does not have (a mobile's network, SIM…): only "required" ones → written as they are, with history
                    $other = collect($e->errors())->filter(fn ($m, $k) => ! preg_match('/required|^(select|choose) /i', implode(' ', (array) $m)) || array_key_exists($k, $in) || array_key_exists($k, $byCol));
                    if ($other->isNotEmpty()) throw $e;
                    $pk = Registry::pk($t);
                    if ($row) DB::table($t)->where($pk, $row->{$pk})->update($byCol);
                    else $row = (object) [$pk => DB::table($t)->insertGetId(RecordService::fillNotNull($t, $byCol + ['fk_id_account' => $person] + (Registry::hasColumn($t, 'f_active') ? ['f_active' => 1] : [])))];
                    Audit::log($t, (int) $row->{$pk}, 'UPDATE', $byCol, 'From the Person or company form', (int) (Context::ent() ?? 0));
                }
            } else {
                $row ? DB::table($t)->where(Registry::pk($t), $row->{Registry::pk($t)})->update($byCol) : DB::table($t)->insert($byCol + ['fk_id_account' => $person] + (Registry::hasColumn($t, 'f_active') ? ['f_active' => 1] : []));
            }
            $done[] = $t;
        }
        foreach (self::MANY as $f => [$t, $c]) {
            if (! array_key_exists($f, $given) || ! DB::getSchemaBuilder()->hasTable($t)) continue;
            $want = array_values(array_filter(array_map('intval', is_array($given[$f]) ? $given[$f] : explode(',', (string) $given[$f]))));
            $have = array_map('intval', self::values($person)[$f] ?? []);
            foreach (array_diff($want, $have) as $add) {
                $ex = DB::table($t)->where('fk_id_account', $person)->where($c, $add)->first();
                if ($ex) DB::table($t)->where('id', $ex->id)->update(['f_active' => 1] + ($t === 't_account_branches' ? ['d_to' => null] : []));
                else DB::table($t)->insert(RecordService::fillNotNull($t, ['fk_id_account' => $person, $c => $add, 'f_active' => 1] + ($t === 't_account_branches' ? ['d_from' => date('Y-m-d')] : [])));
            }
            foreach (array_diff($have, $want) as $off) DB::table($t)->where('fk_id_account', $person)->where($c, $off)->update(['f_active' => 0] + ($t === 't_account_branches' ? ['d_to' => date('Y-m-d', strtotime('-1 day'))] : []));
            if (array_diff($want, $have) || array_diff($have, $want)) $done[] = $t;
        }
        return $done;
    }
}
